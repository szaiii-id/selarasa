<?php

declare(strict_types=1);

namespace App\Services\Kds;

use App\Exceptions\KdsConflictException;
use App\Models\KdsStation;
use App\Models\KdsStationRoute;
use App\Models\KdsTicket;
use App\Models\Outlet;
use App\Models\OutletPrinter;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * KDS station and routing override configuration (PRD-SR-KDS-001 v1.1).
 */
final class KdsStationService
{
    /**
     * @return Collection<int, KdsStation>
     */
    public function stationsForOutlet(int $outletId, bool $includeInactive = true): Collection
    {
        $query = KdsStation::query()
            ->where('outlet_id', $outletId)
            ->with('linkedPrinter')
            ->withCount([
                'tickets as active_tickets_count' => fn ($tickets) => $tickets
                    ->whereIn('status', KdsTicket::ACTIVE_STATUSES),
            ])
            ->orderBy('role')
            ->orderBy('code')
            ->orderBy('id');

        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createStation(int $outletId, array $data): KdsStation
    {
        $this->assertOutletActive($outletId);

        return DB::transaction(function () use ($outletId, $data): KdsStation {
            $attributes = $this->normalizeStationData($outletId, $data, null);
            $this->assertCodeUnique($outletId, $attributes['code']);
            $this->assertLinkedPrinterUnique(
                $outletId,
                $attributes['linked_printer_id'],
                $attributes['is_active'],
                null,
            );
            $this->clearOtherDefault($outletId, $attributes['role'], $attributes['is_default_for_role'], $attributes['is_active']);

            return KdsStation::query()->create([
                ...$attributes,
                'outlet_id' => $outletId,
                'version' => 1,
            ])->fresh(['linkedPrinter']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateStation(KdsStation $station, array $data): KdsStation
    {
        $this->assertOutletActive((int) $station->outlet_id);

        return DB::transaction(function () use ($station, $data): KdsStation {
            $locked = KdsStation::query()->whereKey($station->id)->lockForUpdate()->firstOrFail();
            $expected = (int) ($data['expected_version'] ?? 0);

            if ($expected !== (int) $locked->version) {
                throw KdsConflictException::versionConflict($expected, (int) $locked->version, 'KDS station');
            }

            $attributes = $this->normalizeStationData((int) $locked->outlet_id, $data, $locked);
            $this->assertCodeUnique((int) $locked->outlet_id, $attributes['code'], (int) $locked->id);
            $this->assertLinkedPrinterUnique(
                (int) $locked->outlet_id,
                $attributes['linked_printer_id'],
                $attributes['is_active'],
                (int) $locked->id,
            );
            $this->clearOtherDefault(
                (int) $locked->outlet_id,
                $attributes['role'],
                $attributes['is_default_for_role'],
                $attributes['is_active'],
                (int) $locked->id,
            );

            $locked->update([
                ...$attributes,
                'version' => (int) $locked->version + 1,
            ]);

            return $locked->fresh(['linkedPrinter']);
        });
    }

    /**
     * Deactivate a station. Active routes referencing it require an explicit
     * `detach_routes` confirmation so routing cannot silently disappear.
     *
     * @param  array<string, mixed>  $data
     */
    public function deleteStation(KdsStation $station, array $data): KdsStation
    {
        $this->assertOutletActive((int) $station->outlet_id);

        return DB::transaction(function () use ($station, $data): KdsStation {
            $locked = KdsStation::query()->whereKey($station->id)->lockForUpdate()->firstOrFail();
            $expected = (int) ($data['expected_version'] ?? 0);

            if ($expected !== (int) $locked->version) {
                throw KdsConflictException::versionConflict($expected, (int) $locked->version, 'KDS station');
            }

            $routeCount = KdsStationRoute::query()->where('station_id', $locked->id)->count();

            if ($routeCount > 0 && ! (bool) ($data['detach_routes'] ?? false)) {
                throw KdsConflictException::stationInUse($routeCount);
            }

            if ($routeCount > 0) {
                KdsStationRoute::query()->where('station_id', $locked->id)->delete();
            }

            $locked->update([
                'is_active' => false,
                'is_default_for_role' => false,
                'linked_printer_id' => null,
                'version' => (int) $locked->version + 1,
            ]);

            return $locked->fresh(['linkedPrinter']);
        });
    }

    /**
     * @return Collection<int, KdsStationRoute>
     */
    public function routesForOutlet(int $outletId): Collection
    {
        return KdsStationRoute::query()
            ->where('outlet_id', $outletId)
            ->with(['station', 'productCategory', 'product'])
            ->orderBy('scope_type')
            ->orderBy('category_id')
            ->orderBy('product_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * Replace all routing overrides for an outlet atomically.
     *
     * @param  list<array<string, mixed>>  $routes
     * @return Collection<int, KdsStationRoute>
     */
    public function replaceRoutes(int $outletId, array $routes): Collection
    {
        $this->assertOutletActive($outletId);

        return DB::transaction(function () use ($outletId, $routes): Collection {
            $normalized = [];
            $seenCategories = [];
            $seenProducts = [];
            $stationIds = array_values(array_unique(array_map(
                static fn (array $row): int => (int) ($row['station_id'] ?? 0),
                $routes,
            )));
            $stations = KdsStation::query()
                ->where('outlet_id', $outletId)
                ->whereIn('id', $stationIds)
                ->get()
                ->keyBy('id');

            foreach ($routes as $index => $row) {
                $scopeType = (string) ($row['scope_type'] ?? '');
                $stationId = (int) ($row['station_id'] ?? 0);
                $categoryId = isset($row['category_id'])
                    ? (int) $row['category_id']
                    : null;
                $productId = isset($row['product_id'])
                    ? (int) $row['product_id']
                    : null;

                if (! in_array($scopeType, [KdsStationRoute::SCOPE_CATEGORY, KdsStationRoute::SCOPE_PRODUCT], true)) {
                    throw ValidationException::withMessages([
                        "routes.{$index}.scope_type" => ['The scope type must be category or product.'],
                    ]);
                }

                if ($scopeType === KdsStationRoute::SCOPE_CATEGORY) {
                    if ($categoryId === null || $productId !== null) {
                        throw ValidationException::withMessages([
                            "routes.{$index}.category_id" => ['A category route requires category_id only.'],
                        ]);
                    }
                    if (isset($seenCategories[$categoryId])) {
                        throw ValidationException::withMessages([
                            "routes.{$index}.category_id" => ['A category can only be routed once.'],
                        ]);
                    }
                    if (! ProductCategory::query()->whereKey($categoryId)->exists()) {
                        throw ValidationException::withMessages([
                            "routes.{$index}.category_id" => ['The selected product category does not exist.'],
                        ]);
                    }
                    $seenCategories[$categoryId] = true;
                } else {
                    if ($productId === null || $categoryId !== null) {
                        throw ValidationException::withMessages([
                            "routes.{$index}.product_id" => ['A product route requires product_id only.'],
                        ]);
                    }
                    if (isset($seenProducts[$productId])) {
                        throw ValidationException::withMessages([
                            "routes.{$index}.product_id" => ['A product can only be routed once.'],
                        ]);
                    }
                    if (! Product::query()->whereKey($productId)->exists()) {
                        throw ValidationException::withMessages([
                            "routes.{$index}.product_id" => ['The selected product does not exist.'],
                        ]);
                    }
                    $seenProducts[$productId] = true;
                }

                $station = $stations->get($stationId);

                if (! $station instanceof KdsStation) {
                    throw ValidationException::withMessages([
                        "routes.{$index}.station_id" => ['The selected KDS station is invalid for this outlet.'],
                    ]);
                }

                if (! $station->is_active || ! $station->isProduction()) {
                    throw ValidationException::withMessages([
                        "routes.{$index}.station_id" => ['Routes must target an active kitchen or bar station.'],
                    ]);
                }

                $normalized[] = [
                    'outlet_id' => $outletId,
                    'scope_type' => $scopeType,
                    'category_id' => $categoryId,
                    'product_id' => $productId,
                    'station_id' => $stationId,
                ];
            }

            KdsStationRoute::query()->where('outlet_id', $outletId)->delete();

            foreach ($normalized as $row) {
                KdsStationRoute::query()->create($row);
            }

            return $this->routesForOutlet($outletId);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeStationData(int $outletId, array $data, ?KdsStation $existing): array
    {
        $role = (string) ($data['role'] ?? $existing->role ?? KdsStation::ROLE_KITCHEN);

        if (! in_array($role, KdsStation::ROLES, true)) {
            throw ValidationException::withMessages(['role' => ['The station role must be kitchen, bar or checker.']]);
        }

        $defaults = $this->defaultSlaForRole($role);
        $code = trim((string) ($data['code'] ?? $existing->code ?? ''));
        $name = trim((string) ($data['name'] ?? $existing->name ?? ''));

        if ($code === '' || ! preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $code)) {
            throw ValidationException::withMessages([
                'code' => ['The station code is required (max 40, lowercase letters, numbers, dash or underscore).'],
            ]);
        }

        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages([
                'name' => ['The station name is required (max 100 characters).'],
            ]);
        }

        $warning = (int) ($data['warning_minutes'] ?? $existing->warning_minutes ?? $defaults['warning_minutes']);
        $overdue = (int) ($data['overdue_minutes'] ?? $existing->overdue_minutes ?? $defaults['overdue_minutes']);
        $recall = (int) ($data['recall_window_minutes'] ?? $existing->recall_window_minutes ?? 120);

        if ($warning < 1 || $warning > 120) {
            throw ValidationException::withMessages(['warning_minutes' => ['Warning minutes must be between 1 and 120.']]);
        }

        if ($overdue <= $warning || $overdue > 240) {
            throw ValidationException::withMessages([
                'overdue_minutes' => ['Overdue minutes must be greater than warning minutes and at most 240.'],
            ]);
        }

        if ($recall < 5 || $recall > 720) {
            throw ValidationException::withMessages(['recall_window_minutes' => ['Recall window must be between 5 and 720 minutes.']]);
        }

        $linkedPrinterId = array_key_exists('linked_printer_id', $data)
            ? ($data['linked_printer_id'] === null ? null : (int) $data['linked_printer_id'])
            : $existing?->linked_printer_id;

        if ($role === KdsStation::ROLE_CHECKER && $linkedPrinterId !== null) {
            throw ValidationException::withMessages([
                'linked_printer_id' => ['Checker stations cannot be linked to a thermal printer.'],
            ]);
        }

        if ($linkedPrinterId !== null) {
            $printer = OutletPrinter::query()
                ->where('outlet_id', $outletId)
                ->find($linkedPrinterId);

            if (! $printer instanceof OutletPrinter) {
                throw ValidationException::withMessages([
                    'linked_printer_id' => ['The selected printer does not belong to this outlet.'],
                ]);
            }

            if (! $printer->is_active) {
                throw ValidationException::withMessages([
                    'linked_printer_id' => ['The linked printer must be active.'],
                ]);
            }
        }

        $isActive = (bool) ($data['is_active'] ?? $existing->is_active ?? true);
        $isDefault = (bool) ($data['is_default_for_role'] ?? $existing->is_default_for_role ?? false);

        if (! $isActive) {
            $isDefault = false;
        }

        return [
            'code' => $code,
            'name' => $name,
            'role' => $role,
            'linked_printer_id' => $linkedPrinterId,
            'warning_minutes' => $warning,
            'overdue_minutes' => $overdue,
            'recall_window_minutes' => $recall,
            'sound_enabled' => (bool) ($data['sound_enabled'] ?? $existing->sound_enabled ?? true),
            'is_default_for_role' => $isDefault,
            'is_active' => $isActive,
        ];
    }

    /**
     * @return array{warning_minutes:int, overdue_minutes:int}
     */
    private function defaultSlaForRole(string $role): array
    {
        return match ($role) {
            KdsStation::ROLE_BAR => ['warning_minutes' => 3, 'overdue_minutes' => 5],
            default => ['warning_minutes' => 10, 'overdue_minutes' => 15],
        };
    }

    private function assertCodeUnique(int $outletId, string $code, ?int $ignoreId = null): void
    {
        $query = KdsStation::query()->where('outlet_id', $outletId)->where('code', $code);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages(['code' => ['This station code is already used in this outlet.']]);
        }
    }

    private function assertLinkedPrinterUnique(
        int $outletId,
        ?int $linkedPrinterId,
        bool $isActive,
        ?int $ignoreId = null,
    ): void {
        if ($linkedPrinterId === null || ! $isActive) {
            return;
        }

        $query = KdsStation::query()
            ->where('outlet_id', $outletId)
            ->where('is_active', true)
            ->where('linked_printer_id', $linkedPrinterId);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'linked_printer_id' => ['Another active KDS station is already linked to this printer.'],
            ]);
        }
    }

    private function clearOtherDefault(
        int $outletId,
        string $role,
        bool $isDefault,
        bool $isActive,
        ?int $ignoreId = null,
    ): void {
        if (! $isDefault || ! $isActive) {
            return;
        }

        $query = KdsStation::query()
            ->where('outlet_id', $outletId)
            ->where('role', $role)
            ->where('is_default_for_role', true)
            ->where('is_active', true);

        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }

        $query->update(['is_default_for_role' => false]);
    }

    private function assertOutletActive(int $outletId): void
    {
        $outlet = Outlet::query()->find($outletId);

        if ($outlet === null || ! $outlet->is_active) {
            throw new ConflictHttpException('outlet_inactive');
        }
    }
}
