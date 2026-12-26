<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\OutletIngredientRepositoryInterface;
use App\Contracts\Repositories\StockMovementRepositoryInterface;
use App\Enums\Role;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\StockOpnameConflictException;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\StockOpname;
use App\Models\StockOpnameEvent;
use App\Models\StockOpnameItem;
use App\Models\Unit;
use App\Models\User;
use App\Support\BcMath;
use App\Support\RequestFingerprint;
use App\Support\StockOpnameReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Stock opname lifecycle (PRD-SR-REP-002 v1.1).
 *
 * State machine: draft -> in_progress -> submitted -> posted | cancelled,
 * with reject returning submitted -> in_progress while keeping the material
 * locks. Material locks are only released on posted/cancelled.
 *
 * Lock order for every mutating operation:
 *   outlets -> stock_opnames -> raw_materials (id ASC)
 *   -> outlet_ingredients (raw_material_id ASC).
 */
final class StockOpnameService
{
    public function __construct(
        private readonly OutletIngredientRepositoryInterface $balances,
        private readonly UnitConversionService $conversions,
        private readonly WacCalculationService $wac,
        private readonly StockMovementRepositoryInterface $movements,
    ) {}

    public function getPaginated(int $outletId, int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(1, $perPage);
        $outlet = Outlet::query()->findOrFail($outletId);

        $query = StockOpname::query()
            ->where('outlet_id', $outletId)
            ->with($this->responseRelations());

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['scope_type'])) {
            $query->where('scope_type', $filters['scope_type']);
        }

        if (! empty($filters['search'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters['search']).'%';
            $query->whereRaw("opname_number ILIKE ? ESCAPE '!'", [$pattern]);
        }

        if (! empty($filters['date_from'])) {
            $start = CarbonImmutable::parse((string) $filters['date_from'], $outlet->timezone)->startOfDay()->utc();
            $query->where('created_at', '>=', $start);
        }

        if (! empty($filters['date_to'])) {
            $end = CarbonImmutable::parse((string) $filters['date_to'], $outlet->timezone)->addDay()->startOfDay()->utc();
            $query->where('created_at', '<', $end);
        }

        $query->orderByDesc('created_at')->orderByDesc('id');

        $paginator = $query->paginate($perPage);

        foreach ($paginator->items() as $opname) {
            $this->attachConcurrentMovements($opname);
        }

        return $paginator;
    }

    public function findForOutlet(int $id, int $outletId): StockOpname
    {
        $opname = StockOpname::query()
            ->whereKey($id)
            ->where('outlet_id', $outletId)
            ->first();

        if (! $opname instanceof StockOpname) {
            throw (new ModelNotFoundException)->setModel(StockOpname::class, [$id]);
        }

        return $opname;
    }

    public function show(int $id, int $outletId): StockOpname
    {
        return $this->loadForResponse($this->findForOutlet($id, $outletId));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, int $outletId, array $data): StockOpname
    {
        return DB::transaction(function () use ($actor, $outletId, $data): StockOpname {
            $outlet = $this->lockOutlet($outletId);

            $scopeType = (string) ($data['scope_type'] ?? StockOpname::SCOPE_FULL);
            [$scopeMeta, $materials] = $this->resolveScope($scopeType, $data);

            if ($materials->isEmpty()) {
                throw ValidationException::withMessages([
                    'scope_type' => ['No active materials match the selected scope.'],
                ]);
            }

            $isBlindCount = $actor->roleValue() === Role::Inventory->value
                ? true
                : (bool) ($data['is_blind_count'] ?? true);

            $opname = StockOpname::query()->create([
                'outlet_id' => $outlet->id,
                'opname_number' => $this->nextOpnameNumber($outlet),
                'scope_type' => $scopeType,
                'scope_meta' => $scopeMeta,
                'status' => StockOpname::STATUS_DRAFT,
                'is_blind_count' => $isBlindCount,
                'notes' => isset($data['notes']) ? (string) $data['notes'] : null,
                'created_by' => $actor->id,
                'version' => 1,
            ]);

            foreach ($materials as $material) {
                StockOpnameItem::query()->create([
                    'stock_opname_id' => $opname->id,
                    'raw_material_id' => $material->id,
                    'base_unit_id' => $material->base_unit_id,
                ]);
            }

            $this->recordEvent($opname, StockOpnameEvent::EVENT_CREATED, $actor, [
                'scope_type' => $scopeType,
                'item_count' => $materials->count(),
                'is_blind_count' => $isBlindCount,
            ]);

            return $this->loadForResponse($opname->fresh());
        });
    }

    public function start(int $id, User $actor, int $outletId, ?int $expectedVersion = null): StockOpname
    {
        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion): StockOpname {
            $outlet = $this->lockOutlet($outletId);
            $opname = $this->lockOpname($id, $outletId);

            if ($opname->status !== StockOpname::STATUS_DRAFT) {
                throw StockOpnameConflictException::invalidStatus($opname->status, 'be started');
            }

            $this->assertVersion($opname, $expectedVersion);

            $items = StockOpnameItem::query()
                ->where('stock_opname_id', $opname->id)
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['A stock opname needs at least one material.'],
                ]);
            }

            $materialIds = $items->pluck('raw_material_id')->map(fn ($value): int => (int) $value)->sort()->values()->all();

            // Lock order: raw_materials (id ASC) then outlet_ingredients
            // (raw_material_id ASC). Soft-deleted materials stay lockable.
            RawMaterial::withTrashed()
                ->whereIn('id', $materialIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $balances = $this->lockBalances($outlet, $materialIds);

            $this->assertNoLockOverlap($outlet, $opname, $materialIds);

            $now = now();
            $lockRows = [];

            foreach ($items as $item) {
                $balance = $balances->get((int) $item->raw_material_id);
                $snapshot = $this->snapshotFor($balance);

                $item->update([
                    'system_qty_snapshot' => $snapshot['qty'],
                    'wac_snapshot' => $snapshot['wac'],
                ]);

                $lockRows[] = [
                    'outlet_id' => $outlet->id,
                    'raw_material_id' => $item->raw_material_id,
                    'stock_opname_id' => $opname->id,
                    'created_at' => $now,
                ];
            }

            DB::table('stock_opname_active_locks')->insert($lockRows);

            $opname->update([
                'status' => StockOpname::STATUS_IN_PROGRESS,
                'cutoff_at' => $now,
                'version' => $opname->version + 1,
            ]);

            $this->recordEvent($opname, StockOpnameEvent::EVENT_STARTED, $actor, [
                'item_count' => $items->count(),
                'cutoff_at' => $now->toIso8601String(),
            ]);

            return $this->loadForResponse($opname->fresh());
        });
    }

    public function refreshSnapshot(int $id, User $actor, int $outletId, ?int $expectedVersion = null): StockOpname
    {
        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion): StockOpname {
            $outlet = $this->lockOutlet($outletId);
            $opname = $this->lockOpname($id, $outletId);

            if ($opname->status !== StockOpname::STATUS_IN_PROGRESS) {
                throw StockOpnameConflictException::invalidStatus($opname->status, 'refresh its snapshot');
            }

            $this->assertVersion($opname, $expectedVersion);

            $items = StockOpnameItem::query()
                ->where('stock_opname_id', $opname->id)
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get();

            $materialIds = $items->pluck('raw_material_id')->map(fn ($value): int => (int) $value)->sort()->values()->all();

            RawMaterial::withTrashed()
                ->whereIn('id', $materialIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $balances = $this->lockBalances($outlet, $materialIds);

            $now = now();
            $flagged = 0;

            foreach ($items as $item) {
                $balance = $balances->get((int) $item->raw_material_id);
                $snapshot = $this->snapshotFor($balance);
                $changed = $this->snapshotChanged(
                    $item->system_qty_snapshot === null ? '0' : (string) $item->system_qty_snapshot,
                    $item->wac_snapshot === null ? null : (string) $item->wac_snapshot,
                    $snapshot['qty'],
                    $snapshot['wac'],
                );

                $recount = $item->is_recount_flagged || $item->counted_qty !== null || $changed;
                if ($recount && ! $item->is_recount_flagged) {
                    $flagged++;
                }

                $item->update([
                    'system_qty_snapshot' => $snapshot['qty'],
                    'wac_snapshot' => $snapshot['wac'],
                    'is_recount_flagged' => $recount,
                ]);
            }

            $opname->update([
                'cutoff_at' => $now,
                'snapshot_refresh_count' => $opname->snapshot_refresh_count + 1,
                'version' => $opname->version + 1,
            ]);

            $this->recordEvent($opname, StockOpnameEvent::EVENT_SNAPSHOT_REFRESHED, $actor, [
                'refresh_count' => $opname->snapshot_refresh_count,
                'cutoff_at' => $now->toIso8601String(),
                'flagged_item_count' => $flagged,
            ]);

            return $this->loadForResponse($opname->fresh());
        });
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    public function updateItems(int $id, User $actor, int $outletId, int $expectedVersion, array $rows): StockOpname
    {
        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion, $rows): StockOpname {
            $this->lockOutlet($outletId);
            $opname = $this->lockOpname($id, $outletId);

            if ($opname->status !== StockOpname::STATUS_IN_PROGRESS) {
                throw StockOpnameConflictException::invalidStatus($opname->status, 'be edited');
            }

            if ((int) $opname->version !== $expectedVersion) {
                throw StockOpnameConflictException::versionConflict($expectedVersion, (int) $opname->version);
            }

            $items = StockOpnameItem::query()
                ->where('stock_opname_id', $opname->id)
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get();

            $byId = $items->keyBy('id');
            $byMaterial = $items->keyBy('raw_material_id');
            $savedIds = [];

            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    throw ValidationException::withMessages(["items.{$index}" => ['Each item must be an object.']]);
                }

                $item = null;

                if (isset($row['id'])) {
                    $item = $byId->get((int) $row['id']);
                } elseif (isset($row['raw_material_id'])) {
                    $item = $byMaterial->get((int) $row['raw_material_id']);
                }

                if (! $item instanceof StockOpnameItem) {
                    throw ValidationException::withMessages([
                        "items.{$index}" => ['The selected stock opname item does not exist in this session.'],
                    ]);
                }

                $updates = [];
                $hasInputQty = array_key_exists('input_qty', $row) && $row['input_qty'] !== null;
                $hasInputUnit = array_key_exists('input_unit_id', $row) && $row['input_unit_id'] !== null;
                $hasCounted = array_key_exists('counted_qty', $row);

                if ($hasInputQty || $hasInputUnit) {
                    if (! $hasInputQty) {
                        throw ValidationException::withMessages([
                            "items.{$index}.input_qty" => ['input_qty is required when input_unit_id is provided.'],
                        ]);
                    }

                    if ($item->base_unit_id === null) {
                        throw ValidationException::withMessages([
                            "items.{$index}.input_unit_id" => ['This material has no base unit, so input conversions are not allowed.'],
                        ]);
                    }

                    $baseUnit = Unit::query()->find((int) $item->base_unit_id);
                    $inputUnitId = $hasInputUnit ? (int) $row['input_unit_id'] : (int) $item->base_unit_id;
                    $inputUnit = Unit::query()->find($inputUnitId);

                    if (! $baseUnit instanceof Unit || ! $inputUnit instanceof Unit) {
                        throw ValidationException::withMessages([
                            "items.{$index}.input_unit_id" => ['The selected unit is invalid.'],
                        ]);
                    }

                    $factor = $this->conversions->factor($inputUnit, $baseUnit, (int) $item->raw_material_id);
                    $inputQty = BcMath::round((string) $row['input_qty'], BcMath::STORAGE_SCALE);
                    $countedQty = BcMath::round(bcmul($inputQty, $factor, BcMath::SCALE), BcMath::STORAGE_SCALE);

                    if (bccomp($countedQty, '0', BcMath::STORAGE_SCALE) < 0) {
                        throw ValidationException::withMessages([
                            "items.{$index}.counted_qty" => ['counted_qty must be at least 0.'],
                        ]);
                    }

                    $updates['counted_qty'] = $countedQty;
                    $updates['input_unit_id'] = $inputUnitId;
                    $updates['input_qty'] = $inputQty;
                } elseif ($hasCounted) {
                    if ($row['counted_qty'] === null) {
                        $updates['counted_qty'] = null;
                        $updates['input_unit_id'] = null;
                        $updates['input_qty'] = null;
                        $updates['variance_qty'] = null;
                        $updates['counted_by'] = null;
                        $updates['counted_at'] = null;
                    } else {
                        $countedQty = BcMath::round((string) $row['counted_qty'], BcMath::STORAGE_SCALE);

                        if (bccomp($countedQty, '0', BcMath::STORAGE_SCALE) < 0) {
                            throw ValidationException::withMessages([
                                "items.{$index}.counted_qty" => ['counted_qty must be at least 0.'],
                            ]);
                        }

                        $updates['counted_qty'] = $countedQty;
                        $updates['input_unit_id'] = null;
                        $updates['input_qty'] = null;
                    }
                }

                if (array_key_exists('counted_qty', $updates)) {
                    if ($updates['counted_qty'] !== null) {
                        $systemQty = $item->system_qty_snapshot === null ? '0' : (string) $item->system_qty_snapshot;
                        $updates['variance_qty'] = BcMath::round(
                            bcsub((string) $updates['counted_qty'], $systemQty, BcMath::SCALE),
                            BcMath::STORAGE_SCALE,
                        );
                        $updates['counted_by'] = $actor->id;
                        $updates['counted_at'] = now();
                    }
                }

                if (array_key_exists('reason_code', $row)) {
                    $updates['reason_code'] = $row['reason_code'] === null ? null : (string) $row['reason_code'];
                }

                if (array_key_exists('notes', $row)) {
                    $notes = $row['notes'] === null ? null : trim((string) $row['notes']);
                    $updates['notes'] = $notes === '' ? null : $notes;
                }

                $updates['is_recount_flagged'] = false;
                $item->update($updates);
                $savedIds[] = (int) $item->id;
            }

            $opname->update(['version' => $opname->version + 1]);

            $this->recordEvent($opname, StockOpnameEvent::EVENT_ITEMS_UPDATED, $actor, [
                'item_ids' => $savedIds,
                'item_count' => count($savedIds),
            ]);

            return $this->loadForResponse($opname->fresh());
        });
    }

    public function submit(int $id, User $actor, int $outletId, ?int $expectedVersion = null): StockOpname
    {
        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion): StockOpname {
            $this->lockOutlet($outletId);
            $opname = $this->lockOpname($id, $outletId);

            if ($opname->status !== StockOpname::STATUS_IN_PROGRESS) {
                throw StockOpnameConflictException::invalidStatus($opname->status, 'be submitted');
            }

            $this->assertVersion($opname, $expectedVersion);

            $items = StockOpnameItem::query()
                ->where('stock_opname_id', $opname->id)
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get();

            $errors = [];
            $varianceItems = 0;

            foreach ($items as $item) {
                if ($item->counted_qty === null) {
                    $errors['items'][] = "Item #{$item->id} (material #{$item->raw_material_id}) has not been counted.";

                    continue;
                }

                if ($item->is_recount_flagged) {
                    $errors['recount'][] = "Item #{$item->id} (material #{$item->raw_material_id}) must be recounted after the snapshot refresh.";
                }

                $systemQty = $item->system_qty_snapshot === null ? '0' : (string) $item->system_qty_snapshot;
                $variance = BcMath::round(
                    bcsub((string) $item->counted_qty, $systemQty, BcMath::SCALE),
                    BcMath::STORAGE_SCALE,
                );

                if ($variance !== (string) $item->variance_qty) {
                    $item->update(['variance_qty' => $variance]);
                }

                if (! BcMath::isZero($variance)) {
                    $varianceItems++;

                    if ($item->reason_code === null || trim((string) $item->reason_code) === '') {
                        $errors['reason_code'][] = "Item #{$item->id} has a variance and requires a reason_code.";
                    } elseif ($item->reason_code === StockOpnameItem::REASON_OTHER
                        && ($item->notes === null || trim((string) $item->notes) === '')) {
                        $errors['notes'][] = "Item #{$item->id} uses reason_code 'other' and requires notes.";
                    }
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $opname->update([
                'status' => StockOpname::STATUS_SUBMITTED,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'version' => $opname->version + 1,
            ]);

            $this->recordEvent($opname, StockOpnameEvent::EVENT_SUBMITTED, $actor, [
                'item_count' => $items->count(),
                'variance_item_count' => $varianceItems,
            ]);

            return $this->loadForResponse($opname->fresh());
        });
    }

    public function reject(
        int $id,
        User $actor,
        int $outletId,
        string $reason,
        ?int $expectedVersion = null
    ): StockOpname {
        return DB::transaction(function () use ($id, $actor, $outletId, $reason, $expectedVersion): StockOpname {
            $this->lockOutlet($outletId);
            $opname = $this->lockOpname($id, $outletId);

            if ($opname->status !== StockOpname::STATUS_SUBMITTED) {
                throw StockOpnameConflictException::invalidStatus($opname->status, 'be rejected');
            }

            $this->assertVersion($opname, $expectedVersion);

            // Locks stay held: reject returns the session to in_progress so
            // the same materials remain protected while they are recounted.
            $opname->update([
                'status' => StockOpname::STATUS_IN_PROGRESS,
                'rejection_reason' => trim($reason),
                'version' => $opname->version + 1,
            ]);

            $this->recordEvent($opname, StockOpnameEvent::EVENT_REJECTED, $actor, [
                'reason' => trim($reason),
            ]);

            return $this->loadForResponse($opname->fresh());
        });
    }

    public function cancel(
        int $id,
        User $actor,
        int $outletId,
        string $reason,
        ?int $expectedVersion = null
    ): StockOpname {
        return DB::transaction(function () use ($id, $actor, $outletId, $reason, $expectedVersion): StockOpname {
            $this->lockOutlet($outletId);
            $opname = $this->lockOpname($id, $outletId);

            if (! in_array($opname->status, [
                StockOpname::STATUS_DRAFT,
                StockOpname::STATUS_IN_PROGRESS,
                StockOpname::STATUS_SUBMITTED,
            ], true)) {
                throw StockOpnameConflictException::invalidStatus($opname->status, 'be cancelled');
            }

            $this->assertVersion($opname, $expectedVersion);

            DB::table('stock_opname_active_locks')
                ->where('stock_opname_id', $opname->id)
                ->delete();

            $opname->update([
                'status' => StockOpname::STATUS_CANCELLED,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancel_reason' => trim($reason),
                'version' => $opname->version + 1,
            ]);

            $this->recordEvent($opname, StockOpnameEvent::EVENT_CANCELLED, $actor, [
                'reason' => trim($reason),
            ]);

            return $this->loadForResponse($opname->fresh());
        });
    }

    /**
     * Approve and post atomically. Idempotent per Idempotency-Key +
     * request fingerprint (opname id + expected version + actor).
     *
     * @return array{opname: StockOpname, replayed: bool}
     */
    public function approve(
        int $id,
        User $actor,
        int $outletId,
        int $expectedVersion,
        string $idempotencyKey
    ): array {
        $fingerprint = RequestFingerprint::make([
            'stock_opname_id' => $id,
            'version' => $expectedVersion,
            'actor_id' => $actor->id,
        ]);

        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion, $idempotencyKey, $fingerprint): array {
            $outlet = $this->lockOutlet($outletId);
            $opname = $this->lockOpname($id, $outletId);

            // Replay/idempotency check happens after the outlet+opname locks
            // so a concurrent retry waits for the first posting to commit.
            $postedEvent = StockOpnameEvent::query()
                ->where('event_type', StockOpnameEvent::EVENT_POSTED)
                ->where('payload->idempotency_key', $idempotencyKey)
                ->first();

            if ($postedEvent instanceof StockOpnameEvent) {
                $payload = $postedEvent->payload ?? [];
                $sameOpname = (int) $postedEvent->stock_opname_id === (int) $opname->id;
                $sameFingerprint = isset($payload['request_fingerprint'])
                    && hash_equals((string) $payload['request_fingerprint'], $fingerprint);

                if ($sameOpname && $sameFingerprint) {
                    return [
                        'opname' => $this->loadForResponse($opname->fresh()),
                        'replayed' => true,
                    ];
                }

                throw IdempotencyConflictException::keyReused();
            }

            if ($opname->status !== StockOpname::STATUS_SUBMITTED) {
                throw StockOpnameConflictException::invalidStatus($opname->status, 'be approved');
            }

            if ((int) $opname->version !== $expectedVersion) {
                throw StockOpnameConflictException::versionConflict($expectedVersion, (int) $opname->version);
            }

            $items = StockOpnameItem::query()
                ->where('stock_opname_id', $opname->id)
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get();

            $materialIds = $items->pluck('raw_material_id')->map(fn ($value): int => (int) $value)->sort()->values()->all();

            $materials = RawMaterial::withTrashed()
                ->whereIn('id', $materialIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $balances = $this->lockBalances($outlet, $materialIds);
            $concurrent = $this->concurrentMovementsMap($opname, $materialIds);
            $now = now();
            $variances = [];
            $negative = [];

            foreach ($items as $item) {
                if ($item->counted_qty === null) {
                    throw ValidationException::withMessages([
                        'items' => ["Item #{$item->id} has no counted quantity."],
                    ]);
                }

                $systemQty = $item->system_qty_snapshot === null ? '0' : (string) $item->system_qty_snapshot;
                $variance = BcMath::round(
                    bcsub((string) $item->counted_qty, $systemQty, BcMath::SCALE),
                    BcMath::STORAGE_SCALE,
                );
                $balance = $balances->get((int) $item->raw_material_id);
                $currentQty = $balance instanceof OutletIngredient
                    ? BcMath::round((string) $balance->stock_qty)
                    : '0';
                $resulting = BcMath::round(bcadd($currentQty, $variance, BcMath::SCALE));

                $variances[(int) $item->id] = $variance;

                if (bccomp($resulting, '0', BcMath::STORAGE_SCALE) < 0) {
                    $material = $materials->get((int) $item->raw_material_id);
                    $row = $concurrent[(int) $item->raw_material_id] ?? ['qty' => '0.0000', 'has' => false];

                    $negative[] = [
                        'raw_material_id' => (int) $item->raw_material_id,
                        'sku' => $material instanceof RawMaterial ? (string) $material->sku : '',
                        'current_qty' => $currentQty,
                        'variance_qty' => $variance,
                        'concurrent_movements_qty' => $row['qty'],
                    ];
                }
            }

            if ($negative !== []) {
                throw StockOpnameConflictException::wouldCauseNegativeStock($negative);
            }

            $changed = 0;
            $unvaluedCount = 0;
            $referenceId = StockOpnameReference::forOpname((int) $opname->id);

            foreach ($items as $item) {
                $variance = $variances[(int) $item->id] ?? '0';
                $material = $materials->get((int) $item->raw_material_id);
                $balance = $balances->get((int) $item->raw_material_id);

                if (! $material instanceof RawMaterial || ! $balance instanceof OutletIngredient) {
                    throw (new ModelNotFoundException)->setModel(RawMaterial::class, [(int) $item->raw_material_id]);
                }

                if (BcMath::isZero($variance)) {
                    $item->update([
                        'variance_qty' => $variance,
                        'variance_value' => null,
                        'stock_movement_id' => null,
                    ]);

                    continue;
                }

                $changed++;
                $currentQty = BcMath::round((string) $balance->stock_qty);
                $wacBefore = BcMath::round((string) $balance->wac_unit_cost);
                $valueBefore = BcMath::round((string) $balance->inventory_value);
                $valued = ! $balance->needs_cost_baseline && bccomp($wacBefore, '0', BcMath::STORAGE_SCALE) > 0;

                if ($valued) {
                    $result = $this->wac->calculate(
                        (string) $balance->stock_qty,
                        (string) $balance->inventory_value,
                        (string) $balance->wac_unit_cost,
                        $variance,
                        '0',
                        'adjust',
                    );

                    $stockAfter = $result->stockQty;
                    $valueAfter = $result->inventoryValue;
                    $wacAfter = $result->wacUnitCost;
                    $valueDelta = BcMath::round(bcsub($valueAfter, $valueBefore, BcMath::SCALE));
                    $varianceValue = BcMath::round(bcmul($variance, $wacBefore, BcMath::SCALE), BcMath::MONEY_SCALE);
                    $costSource = 'wac';
                    $unitCostSnapshot = $wacBefore;
                    $movementValueDelta = $valueDelta;
                } else {
                    $unvaluedCount++;
                    $stockAfter = BcMath::round(bcadd($currentQty, $variance, BcMath::SCALE));
                    $valueAfter = $valueBefore;
                    $wacAfter = $wacBefore;
                    $valueDelta = null;
                    $varianceValue = null;
                    $costSource = 'legacy_unvalued';
                    $unitCostSnapshot = null;
                    $movementValueDelta = null;
                }

                $movement = $this->movements->create([
                    'raw_material_id' => $item->raw_material_id,
                    'user_id' => $actor->id,
                    'outlet_id' => $outlet->id,
                    'movement_type' => 'MANUAL_ADJUST',
                    'quantity' => $variance,
                    'qty_delta' => $variance,
                    'balance_before' => $currentQty,
                    'balance_after' => $stockAfter,
                    'reason' => 'Stock opname '.$opname->opname_number,
                    'reference_id' => $referenceId,
                    'input_unit_id' => $item->base_unit_id,
                    'input_qty' => $variance,
                    'cost_input_mode' => null,
                    'gross_total_cost' => null,
                    'discount_amount' => null,
                    'allocated_extra_cost' => null,
                    'net_total_cost' => null,
                    'unit_cost_snapshot' => $unitCostSnapshot,
                    'wac_before' => $wacBefore,
                    'wac_after' => $wacAfter,
                    'value_before' => $valueBefore,
                    'value_delta' => $movementValueDelta,
                    'value_after' => $valueAfter,
                    'cost_source' => $costSource,
                    'reference_movement_id' => null,
                    'approved_by' => null,
                    'idempotency_key' => StockOpnameReference::idempotencyKey((int) $opname->id, (int) $item->id),
                    'request_fingerprint' => RequestFingerprint::make([
                        'stock_opname_id' => (int) $opname->id,
                        'item_id' => (int) $item->id,
                        'variance_qty' => $variance,
                    ]),
                ]);

                $balanceUpdates = [
                    'stock_qty' => $stockAfter,
                    'inventory_value' => $valueAfter,
                    'wac_unit_cost' => $wacAfter,
                ];

                $this->balances->update($balance, $balanceUpdates);

                // Dual-write the deprecated legacy stock mirror.
                $material->current_stock = $stockAfter;
                $material->save();

                $item->update([
                    'variance_qty' => $variance,
                    'variance_value' => $varianceValue,
                    'stock_movement_id' => $movement->id,
                ]);
            }

            DB::table('stock_opname_active_locks')
                ->where('stock_opname_id', $opname->id)
                ->delete();

            $newVersion = (int) $opname->version + 1;

            $opname->update([
                'status' => StockOpname::STATUS_POSTED,
                'approved_by' => $actor->id,
                'posted_at' => $now,
                'version' => $newVersion,
            ]);

            $this->recordEvent($opname, StockOpnameEvent::EVENT_POSTED, $actor, [
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
                'version' => $newVersion,
                'item_count' => $items->count(),
                'changed_item_count' => $changed,
                'unvalued_item_count' => $unvaluedCount,
            ]);

            return [
                'opname' => $this->loadForResponse($opname->fresh()),
                'replayed' => false,
            ];
        });
    }

    private function lockOutlet(int $outletId): Outlet
    {
        // Outlet-level inventory mutex. FOR NO KEY UPDATE still serializes
        // against other stock-opname/transfer/settlement writers (which take
        // FOR NO KEY UPDATE/FOR UPDATE on the outlet), but stays compatible
        // with the implicit FOR KEY SHARE that stock_movements inserts take
        // on the referenced outlet row. FOR UPDATE there deadlocks against a
        // SALE_OUT transaction that already holds raw_materials.
        $outlet = Outlet::query()->whereKey($outletId)->lock('for no key update')->first();

        if (! $outlet instanceof Outlet) {
            throw (new ModelNotFoundException)->setModel(Outlet::class, [$outletId]);
        }

        if (! $outlet->is_active) {
            throw new ConflictHttpException('outlet_inactive');
        }

        return $outlet;
    }

    private function lockOpname(int $id, int $outletId): StockOpname
    {
        $opname = StockOpname::query()
            ->whereKey($id)
            ->where('outlet_id', $outletId)
            ->lockForUpdate()
            ->first();

        if (! $opname instanceof StockOpname) {
            throw (new ModelNotFoundException)->setModel(StockOpname::class, [$id]);
        }

        return $opname;
    }

    private function assertVersion(StockOpname $opname, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && (int) $opname->version !== $expectedVersion) {
            throw StockOpnameConflictException::versionConflict($expectedVersion, (int) $opname->version);
        }
    }

    /**
     * @return array{0: ?array<string, mixed>, 1: EloquentCollection<int, RawMaterial>}
     */
    private function resolveScope(string $scopeType, array $data): array
    {
        $meta = is_array($data['scope_meta'] ?? null) ? $data['scope_meta'] : [];

        if ($scopeType === StockOpname::SCOPE_CATEGORY) {
            $categoryIds = $this->normalizeIds(
                $meta['category_ids']
                    ?? (isset($meta['category_id']) ? [$meta['category_id']] : null)
                    ?? $data['category_ids']
                    ?? (isset($data['category_id']) ? [$data['category_id']] : null)
            );

            if ($categoryIds === []) {
                throw ValidationException::withMessages([
                    'scope_meta.category_ids' => ['Select at least one category for a category scope.'],
                ]);
            }

            $materials = RawMaterial::query()
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->whereIn('category_id', $categoryIds)
                ->orderBy('id')
                ->get();

            return [['category_ids' => $categoryIds], $materials];
        }

        if ($scopeType === StockOpname::SCOPE_SELECTED) {
            $materialIds = $this->normalizeIds(
                $meta['raw_material_ids']
                    ?? (isset($meta['raw_material_id']) ? [$meta['raw_material_id']] : null)
                    ?? $data['raw_material_ids']
                    ?? (isset($data['raw_material_id']) ? [$data['raw_material_id']] : null)
            );

            if ($materialIds === []) {
                throw ValidationException::withMessages([
                    'scope_meta.raw_material_ids' => ['Select at least one material for a selected scope.'],
                ]);
            }

            $materials = RawMaterial::query()
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->whereIn('id', $materialIds)
                ->orderBy('id')
                ->get();

            return [['raw_material_ids' => $materialIds], $materials];
        }

        $materials = RawMaterial::query()
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        return [null, $materials];
    }

    /**
     * @return list<int>
     */
    private function normalizeIds(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = [];

        foreach ($value as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $ids[] = (int) $id;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    private function nextOpnameNumber(Outlet $outlet): string
    {
        $localNow = now($outlet->timezone);
        $businessDate = $localNow->format('Y-m-d');

        /** @var object $row */
        $row = DB::selectOne(
            'INSERT INTO outlet_opname_sequences (outlet_id, business_date, last_sequence, created_at, updated_at)
             VALUES (?, ?, 1, now(), now())
             ON CONFLICT (outlet_id, business_date)
             DO UPDATE SET last_sequence = outlet_opname_sequences.last_sequence + 1, updated_at = now()
             RETURNING last_sequence',
            [$outlet->id, $businessDate],
        );

        return sprintf(
            'OPN-%s-%s-%04d',
            $outlet->code,
            $localNow->format('Ymd'),
            (int) $row->last_sequence,
        );
    }

    /**
     * @param  list<int>  $materialIds
     */
    private function assertNoLockOverlap(Outlet $outlet, StockOpname $opname, array $materialIds): void
    {
        $conflicts = DB::table('stock_opname_active_locks as l')
            ->join('stock_opnames as o', 'o.id', '=', 'l.stock_opname_id')
            ->join('raw_materials as rm', 'rm.id', '=', 'l.raw_material_id')
            ->where('l.outlet_id', $outlet->id)
            ->whereIn('l.raw_material_id', $materialIds)
            ->where('l.stock_opname_id', '!=', $opname->id)
            ->orderBy('l.raw_material_id')
            ->get(['l.raw_material_id', 'rm.sku', 'o.opname_number', 'o.id as stock_opname_id'])
            ->map(static fn (object $row): array => [
                'raw_material_id' => (int) $row->raw_material_id,
                'sku' => (string) $row->sku,
                'opname_number' => (string) $row->opname_number,
                'stock_opname_id' => (int) $row->stock_opname_id,
            ])
            ->all();

        if ($conflicts !== []) {
            throw StockOpnameConflictException::materialOverlap($conflicts);
        }
    }

    /**
     * Lock or create the outlet balances in raw_material_id ASC order.
     *
     * @param  list<int>  $materialIds
     * @return EloquentCollection<int, OutletIngredient> keyed by raw_material_id
     */
    private function lockBalances(Outlet $outlet, array $materialIds): EloquentCollection
    {
        if ($materialIds === []) {
            return new EloquentCollection;
        }

        sort($materialIds, SORT_NUMERIC);

        $balances = OutletIngredient::query()
            ->where('outlet_id', $outlet->id)
            ->whereIn('raw_material_id', $materialIds)
            ->orderBy('raw_material_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('raw_material_id');

        $missing = array_values(array_filter(
            $materialIds,
            static fn (int $id): bool => ! $balances->has($id),
        ));

        if ($missing !== []) {
            foreach ($missing as $materialId) {
                OutletIngredient::query()->create([
                    'outlet_id' => $outlet->id,
                    'raw_material_id' => $materialId,
                    'stock_qty' => '0',
                    'minimum_stock' => '0',
                    'wac_unit_cost' => '0',
                    'inventory_value' => '0',
                    'needs_cost_baseline' => false,
                ]);
            }

            $balances = OutletIngredient::query()
                ->where('outlet_id', $outlet->id)
                ->whereIn('raw_material_id', $materialIds)
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get()
                ->keyBy('raw_material_id');
        }

        return $balances;
    }

    /**
     * @return array{qty: string, wac: ?string}
     */
    private function snapshotFor(?OutletIngredient $balance): array
    {
        if (! $balance instanceof OutletIngredient) {
            return ['qty' => '0.0000', 'wac' => null];
        }

        $wac = BcMath::normalize((string) $balance->wac_unit_cost);
        $wacSnapshot = $balance->needs_cost_baseline || bccomp($wac, '0', BcMath::SCALE) <= 0
            ? null
            : BcMath::round($wac, BcMath::STORAGE_SCALE);

        return [
            'qty' => BcMath::round((string) $balance->stock_qty, BcMath::STORAGE_SCALE),
            'wac' => $wacSnapshot,
        ];
    }

    private function snapshotChanged(string $oldQty, ?string $oldWac, string $newQty, ?string $newWac): bool
    {
        if (bccomp(BcMath::round($oldQty), BcMath::round($newQty), BcMath::STORAGE_SCALE) !== 0) {
            return true;
        }

        if ($oldWac === null || $newWac === null) {
            return $oldWac !== $newWac;
        }

        return bccomp(BcMath::round($oldWac), BcMath::round($newWac), BcMath::STORAGE_SCALE) !== 0;
    }

    /**
     * @param  list<int>  $materialIds
     * @return array<int, array{qty: string, has: bool}>
     */
    private function concurrentMovementsMap(StockOpname $opname, array $materialIds): array
    {
        if ($materialIds === [] || $opname->cutoff_at === null) {
            return [];
        }

        $reference = StockOpnameReference::forOpname((int) $opname->id);

        $rows = DB::table('stock_movements')
            ->where('outlet_id', $opname->outlet_id)
            ->whereIn('raw_material_id', $materialIds)
            ->where('created_at', '>=', $opname->cutoff_at)
            ->where('created_at', '<=', now())
            ->where(function ($query) use ($reference): void {
                $query->whereNull('reference_id')->orWhere('reference_id', '<>', $reference);
            })
            ->groupBy('raw_material_id')
            ->selectRaw('raw_material_id, COALESCE(SUM(qty_delta), 0) AS qty, COUNT(*) AS cnt')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $qty = BcMath::round((string) $row->qty, BcMath::STORAGE_SCALE);
            $map[(int) $row->raw_material_id] = [
                'qty' => $qty,
                'has' => (int) $row->cnt > 0 || ! BcMath::isZero($qty),
            ];
        }

        return $map;
    }

    private function attachConcurrentMovements(StockOpname $opname): void
    {
        if (! $opname->relationLoaded('items')) {
            return;
        }

        $materialIds = $opname->items
            ->pluck('raw_material_id')
            ->map(fn ($value): int => (int) $value)
            ->unique()
            ->values()
            ->all();

        $map = $this->concurrentMovementsMap($opname, $materialIds);

        foreach ($opname->items as $item) {
            $row = $map[(int) $item->raw_material_id] ?? ['qty' => '0.0000', 'has' => false];
            $item->setAttribute('concurrent_movements_qty', $row['qty']);
            $item->setAttribute('has_concurrent_movements', $row['has']);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordEvent(StockOpname $opname, string $type, User $actor, array $payload = []): StockOpnameEvent
    {
        return StockOpnameEvent::query()->create([
            'stock_opname_id' => $opname->id,
            'event_type' => $type,
            'actor_id' => $actor->id,
            'payload' => $payload,
        ]);
    }

    /**
     * @return array<int|string, mixed>
     */
    private function responseRelations(): array
    {
        return [
            'outlet',
            'items' => fn ($query) => $query->orderBy('raw_material_id'),
            'items.rawMaterial' => fn ($query) => $query->withTrashed(),
            'items.rawMaterial.baseUnit',
            'items.baseUnit',
            'items.inputUnit',
            'events' => fn ($query) => $query->orderBy('id'),
            'events.actor',
            'createdBy',
            'submittedBy',
            'approvedBy',
            'cancelledBy',
        ];
    }

    private function loadForResponse(StockOpname $opname): StockOpname
    {
        $opname->load($this->responseRelations());
        $this->attachConcurrentMovements($opname);

        return $opname;
    }
}
