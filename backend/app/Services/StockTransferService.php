<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\StockMovementRepositoryInterface;
use App\Enums\Role;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\StockTransferConflictException;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferEvent;
use App\Models\StockTransferItem;
use App\Models\Unit;
use App\Models\User;
use App\Support\BcMath;
use App\Support\RequestFingerprint;
use App\Support\StockTransferReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * In-transit stock transfer lifecycle (PRD-SR-MOU-002).
 *
 * Lock order: outlets (id ASC) -> stock_transfers -> raw_materials (id ASC)
 * -> outlet_ingredients (outlet_id ASC, raw_material_id ASC).
 */
final class StockTransferService
{
    public function __construct(
        private readonly StockMovementRepositoryInterface $movements,
        private readonly UnitConversionService $conversions,
        private readonly WacCalculationService $wac,
    ) {}

    public function getPaginated(int $outletId, int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(1, $perPage);
        $outlet = Outlet::query()->findOrFail($outletId);
        $direction = (string) ($filters['direction'] ?? 'all');

        $query = StockTransfer::query()->with($this->responseRelations());

        $query->where(function ($scope) use ($outletId, $direction): void {
            if ($direction === 'outgoing') {
                $scope->where('source_outlet_id', $outletId);
            } elseif ($direction === 'incoming') {
                $scope->where('destination_outlet_id', $outletId);
            } else {
                $scope->where('source_outlet_id', $outletId)
                    ->orWhere('destination_outlet_id', $outletId);
            }
        });

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['search'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters['search']).'%';
            $query->whereRaw("transfer_number ILIKE ? ESCAPE '!'", [$pattern]);
        }

        if (! empty($filters['date_from'])) {
            $start = CarbonImmutable::parse((string) $filters['date_from'], $outlet->timezone)->startOfDay()->utc();
            $query->where('created_at', '>=', $start);
        }

        if (! empty($filters['date_to'])) {
            $end = CarbonImmutable::parse((string) $filters['date_to'], $outlet->timezone)->addDay()->startOfDay()->utc();
            $query->where('created_at', '<', $end);
        }

        return $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);
    }

    public function findForOutlet(int $id, int $outletId): StockTransfer
    {
        $transfer = StockTransfer::query()
            ->whereKey($id)
            ->where(function ($query) use ($outletId): void {
                $query->where('source_outlet_id', $outletId)
                    ->orWhere('destination_outlet_id', $outletId);
            })
            ->first();

        if (! $transfer instanceof StockTransfer) {
            throw (new ModelNotFoundException)->setModel(StockTransfer::class, [$id]);
        }

        return $transfer;
    }

    public function show(int $id, int $outletId): StockTransfer
    {
        return $this->loadForResponse($this->findForOutlet($id, $outletId));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, int $sourceOutletId, array $data): StockTransfer
    {
        if (isset($data['source_outlet_id']) && (int) $data['source_outlet_id'] !== $sourceOutletId) {
            throw StockTransferConflictException::outletContextMismatch('source', $sourceOutletId);
        }

        $destinationOutletId = (int) ($data['destination_outlet_id'] ?? 0);

        return DB::transaction(function () use ($actor, $sourceOutletId, $destinationOutletId, $data): StockTransfer {
            if ($destinationOutletId <= 0 || $destinationOutletId === $sourceOutletId) {
                throw ValidationException::withMessages([
                    'destination_outlet_id' => ['Destination outlet must be a different active outlet.'],
                ]);
            }

            $outlets = $this->lockOutlets([$sourceOutletId, $destinationOutletId], [$sourceOutletId, $destinationOutletId]);
            $source = $outlets[$sourceOutletId] ?? null;
            $destination = $outlets[$destinationOutletId] ?? null;

            if (! $source instanceof Outlet || ! $destination instanceof Outlet) {
                throw ValidationException::withMessages([
                    'destination_outlet_id' => ['The selected destination outlet does not exist.'],
                ]);
            }

            $items = $this->normalizeDraftItems(is_array($data['items'] ?? null) ? $data['items'] : []);

            $transfer = StockTransfer::query()->create([
                'transfer_number' => $this->nextTransferNumber($source),
                'source_outlet_id' => $sourceId = $sourceOutletId,
                'destination_outlet_id' => $destinationOutletId,
                'status' => StockTransfer::STATUS_DRAFT,
                'notes' => $this->nullableText($data['notes'] ?? null),
                'discrepancy_notes' => $this->nullableText($data['discrepancy_notes'] ?? null),
                'created_by' => $actor->id,
                'version' => 1,
            ]);

            $this->replaceItems($transfer, $items, $sourceOutletId);
            $this->recordEvent($transfer, StockTransferEvent::EVENT_CREATED, $actor, [
                'source_outlet_id' => $sourceId,
                'destination_outlet_id' => $destinationOutletId,
                'item_count' => count($items),
            ]);

            return $this->loadForResponse($transfer->fresh());
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, User $actor, int $outletId, int $expectedVersion, array $data): StockTransfer
    {
        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion, $data): StockTransfer {
            $probe = StockTransfer::query()->findOrFail($id);
            $this->lockOutlets([$probe->source_outlet_id, $probe->destination_outlet_id], [$probe->source_outlet_id, $probe->destination_outlet_id]);
            $transfer = $this->lockTransfer($id);

            if ($transfer->status !== StockTransfer::STATUS_DRAFT) {
                throw StockTransferConflictException::invalidStatus($transfer->status, 'be edited');
            }

            if ((int) $transfer->source_outlet_id !== $outletId) {
                throw StockTransferConflictException::outletContextMismatch('source', $outletId);
            }

            if ((int) $transfer->version !== $expectedVersion) {
                throw StockTransferConflictException::versionConflict($expectedVersion, (int) $transfer->version);
            }

            $updates = [];
            if (array_key_exists('notes', $data)) {
                $updates['notes'] = $this->nullableText($data['notes']);
            }
            if (array_key_exists('discrepancy_notes', $data)) {
                $updates['discrepancy_notes'] = $this->nullableText($data['discrepancy_notes']);
            }

            $updatedItems = 0;
            if (array_key_exists('items', $data) && is_array($data['items'])) {
                $items = $this->normalizeDraftItems($data['items']);
                $this->replaceItems($transfer, $items, (int) $transfer->source_outlet_id);
                $updatedItems = count($items);
            }

            $updates['version'] = (int) $transfer->version + 1;
            $transfer->update($updates);

            $this->recordEvent($transfer, StockTransferEvent::EVENT_UPDATED, $actor, [
                'item_count' => $updatedItems > 0 ? $updatedItems : $transfer->items()->count(),
            ]);

            return $this->loadForResponse($transfer->fresh());
        });
    }

    /**
     * @return array{transfer: StockTransfer, replayed: bool}
     */
    public function dispatch(int $id, User $actor, int $outletId, int $expectedVersion, string $idempotencyKey): array
    {
        $fingerprint = RequestFingerprint::make([
            'stock_transfer_id' => $id,
            'action' => 'dispatch',
            'version' => $expectedVersion,
            'actor_id' => $actor->id,
        ]);

        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion, $idempotencyKey, $fingerprint): array {
            $probe = StockTransfer::query()->findOrFail($id);
            $this->lockOutlets([$probe->source_outlet_id, $probe->destination_outlet_id], [$probe->source_outlet_id, $probe->destination_outlet_id]);
            $transfer = $this->lockTransfer($id);

            $replay = $this->replay($transfer, StockTransferEvent::EVENT_DISPATCHED, $idempotencyKey, $fingerprint);
            if ($replay !== null) {
                return ['transfer' => $replay, 'replayed' => true];
            }

            if ((int) $transfer->source_outlet_id !== $outletId) {
                throw StockTransferConflictException::outletContextMismatch('source', $outletId);
            }

            if ($transfer->status !== StockTransfer::STATUS_DRAFT) {
                throw StockTransferConflictException::invalidStatus($transfer->status, 'be dispatched');
            }

            if ((int) $transfer->version !== $expectedVersion) {
                throw StockTransferConflictException::versionConflict($expectedVersion, (int) $transfer->version);
            }

            $items = StockTransferItem::query()
                ->where('stock_transfer_id', $transfer->id)
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get();

            $materialIds = $items->pluck('raw_material_id')->map(fn ($v): int => (int) $v)->sort()->values()->all();
            $materials = $this->lockMaterials($materialIds);
            $balances = $this->lockBalances([(int) $transfer->source_outlet_id], $materialIds);

            $sourceId = (int) $transfer->source_outlet_id;
            $insufficient = [];

            foreach ($items as $item) {
                $balance = $balances->get("{$sourceId}:{$item->raw_material_id}");
                $current = $balance instanceof OutletIngredient ? BcMath::round((string) $balance->stock_qty) : '0';
                $requested = BcMath::round((string) $item->sent_qty);

                if (bccomp($current, $requested, BcMath::STORAGE_SCALE) < 0) {
                    $material = $materials->get((int) $item->raw_material_id);
                    $insufficient[] = [
                        'raw_material_id' => (int) $item->raw_material_id,
                        'sku' => $material instanceof RawMaterial ? (string) $material->sku : '',
                        'current_qty' => $current,
                        'requested_qty' => $requested,
                    ];
                }
            }

            if ($insufficient !== []) {
                throw StockTransferConflictException::insufficientStock($insufficient);
            }

            $now = now();
            $destinationId = (int) $transfer->destination_outlet_id;
            $destination = Outlet::query()->findOrFail($destinationId);

            foreach ($items as $item) {
                $material = $materials->get((int) $item->raw_material_id);
                $balance = $balances->get("{$sourceId}:{$item->raw_material_id}");

                if (! $material instanceof RawMaterial || ! $balance instanceof OutletIngredient) {
                    throw (new ModelNotFoundException)->setModel(RawMaterial::class, [(int) $item->raw_material_id]);
                }

                $sentQty = BcMath::round((string) $item->sent_qty);
                $stockBefore = BcMath::round((string) $balance->stock_qty);
                $valueBefore = BcMath::round((string) $balance->inventory_value);
                $wacBefore = BcMath::round((string) $balance->wac_unit_cost);
                $valued = ! $balance->needs_cost_baseline && bccomp($wacBefore, '0', BcMath::STORAGE_SCALE) > 0;

                if ($valued) {
                    $result = $this->wac->calculate(
                        (string) $balance->stock_qty,
                        (string) $balance->inventory_value,
                        (string) $balance->wac_unit_cost,
                        BcMath::negate($sentQty),
                        '0',
                        'out',
                    );
                    $stockAfter = $result->stockQty;
                    $valueAfter = $result->inventoryValue;
                    $wacAfter = $result->wacUnitCost;
                    $valueDelta = BcMath::round(bcsub($valueAfter, $valueBefore, BcMath::SCALE));
                    $unitCostSnapshot = $wacBefore;
                    $lineValue = BcMath::round(bcmul($sentQty, $wacBefore, BcMath::SCALE), BcMath::MONEY_SCALE);
                    $costSource = 'wac';
                    $isUnvalued = false;
                    $movementValueDelta = $valueDelta;
                } else {
                    $stockAfter = BcMath::round(bcsub($stockBefore, $sentQty, BcMath::SCALE));
                    $valueAfter = $valueBefore;
                    $wacAfter = $wacBefore;
                    $valueDelta = null;
                    $unitCostSnapshot = null;
                    $lineValue = null;
                    $costSource = 'legacy_unvalued';
                    $isUnvalued = true;
                    $movementValueDelta = null;
                }

                $movement = $this->movements->create([
                    'raw_material_id' => $item->raw_material_id,
                    'user_id' => $actor->id,
                    'outlet_id' => $sourceId,
                    'movement_type' => 'TRANSFER_OUT',
                    'quantity' => BcMath::negate($sentQty),
                    'qty_delta' => BcMath::negate($sentQty),
                    'balance_before' => $stockBefore,
                    'balance_after' => $stockAfter,
                    'reason' => "Transfer {$transfer->transfer_number} to {$destination->code}",
                    'reference_id' => StockTransferReference::forTransfer((int) $transfer->id),
                    'input_unit_id' => $item->base_unit_id,
                    'input_qty' => BcMath::negate($sentQty),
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
                    'idempotency_key' => StockTransferReference::outIdempotencyKey((int) $transfer->id, (int) $item->id),
                    'request_fingerprint' => RequestFingerprint::make([
                        'stock_transfer_id' => (int) $transfer->id,
                        'item_id' => (int) $item->id,
                        'direction' => 'out',
                        'qty' => $sentQty,
                    ]),
                ]);

                $this->updateBalance($balance, $stockAfter, $valueAfter, $wacAfter, $valued ? false : null);
                $material->current_stock = $stockAfter;
                $material->save();

                $item->update([
                    'unit_cost_snapshot' => $unitCostSnapshot,
                    'line_value' => $lineValue,
                    'is_unvalued' => $isUnvalued,
                    'cost_source' => $costSource,
                    'out_movement_id' => $movement->id,
                ]);
            }

            $newVersion = (int) $transfer->version + 1;
            $transfer->update([
                'status' => StockTransfer::STATUS_IN_TRANSIT,
                'dispatched_by' => $actor->id,
                'dispatched_at' => $now,
                'version' => $newVersion,
            ]);

            $this->recordEvent($transfer, StockTransferEvent::EVENT_DISPATCHED, $actor, [
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
                'version' => $newVersion,
                'item_count' => $items->count(),
            ]);

            return ['transfer' => $this->loadForResponse($transfer->fresh()), 'replayed' => false];
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{transfer: StockTransfer, replayed: bool}
     */
    public function receive(int $id, User $actor, int $outletId, int $expectedVersion, string $idempotencyKey, array $data): array
    {
        $normalizedRows = $this->normalizeReceiveFingerprint($data);
        $fingerprint = RequestFingerprint::make([
            'stock_transfer_id' => $id,
            'action' => 'receive',
            'version' => $expectedVersion,
            'actor_id' => $actor->id,
            'items' => $normalizedRows,
            'resolution' => $data['discrepancy_resolution'] ?? null,
            'notes' => $this->nullableText($data['discrepancy_notes'] ?? null),
        ]);

        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion, $idempotencyKey, $fingerprint, $data): array {
            $probe = StockTransfer::query()->findOrFail($id);
            $this->lockOutlets([$probe->source_outlet_id, $probe->destination_outlet_id], [$probe->destination_outlet_id]);
            $transfer = $this->lockTransfer($id);

            $replay = $this->replay($transfer, StockTransferEvent::EVENT_RECEIVED, $idempotencyKey, $fingerprint);
            if ($replay !== null) {
                return ['transfer' => $replay, 'replayed' => true];
            }

            if ((int) $transfer->destination_outlet_id !== $outletId) {
                throw StockTransferConflictException::outletContextMismatch('destination', $outletId);
            }

            if ($transfer->status !== StockTransfer::STATUS_IN_TRANSIT) {
                throw StockTransferConflictException::invalidStatus($transfer->status, 'be received');
            }

            if ((int) $transfer->version !== $expectedVersion) {
                throw StockTransferConflictException::versionConflict($expectedVersion, (int) $transfer->version);
            }

            $items = StockTransferItem::query()
                ->where('stock_transfer_id', $transfer->id)
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get();

            [$receivedMap, $resolution] = $this->normalizeReceiveRows($data, $items);

            $sourceId = (int) $transfer->source_outlet_id;
            $destinationId = (int) $transfer->destination_outlet_id;
            $materialIds = $items->pluck('raw_material_id')->map(fn ($v): int => (int) $v)->sort()->values()->all();
            $materials = $this->lockMaterials($materialIds);
            $balances = $this->lockBalances([$sourceId, $destinationId], $materialIds);

            $inboundChecks = [];

            foreach ($items as $item) {
                $material = $materials->get((int) $item->raw_material_id);

                if (! $material instanceof RawMaterial) {
                    throw (new ModelNotFoundException)->setModel(RawMaterial::class, [(int) $item->raw_material_id]);
                }

                $row = $receivedMap[(int) $item->id];
                $isUnvalued = (bool) $item->is_unvalued;

                if (bccomp($row['received_qty'], '0', BcMath::STORAGE_SCALE) > 0) {
                    $inboundChecks[] = $this->inboundValuationCheck(
                        $destinationId,
                        $item,
                        $material,
                        $balances->get("{$destinationId}:{$item->raw_material_id}"),
                        $isUnvalued,
                    );
                }

                if (
                    bccomp($row['shortage_qty'], '0', BcMath::STORAGE_SCALE) > 0
                    && $resolution === StockTransfer::RESOLUTION_RETURN_TO_SOURCE
                ) {
                    $inboundChecks[] = $this->inboundValuationCheck(
                        $sourceId,
                        $item,
                        $material,
                        $balances->get("{$sourceId}:{$item->raw_material_id}"),
                        $isUnvalued,
                    );
                }
            }

            $this->assertInboundValuationCompatible($inboundChecks);

            foreach ($items as $item) {
                $material = $materials->get((int) $item->raw_material_id);

                if (! $material instanceof RawMaterial) {
                    throw (new ModelNotFoundException)->setModel(RawMaterial::class, [(int) $item->raw_material_id]);
                }

                $row = $receivedMap[(int) $item->id];
                $receivedQty = $row['received_qty'];
                $sentQty = BcMath::round((string) $item->sent_qty);
                $shortageQty = BcMath::round(bcsub($sentQty, $receivedQty, BcMath::SCALE));
                $isUnvalued = (bool) $item->is_unvalued;
                $snapshot = $item->unit_cost_snapshot !== null ? BcMath::round((string) $item->unit_cost_snapshot) : null;

                $destBalance = $balances->get("{$destinationId}:{$item->raw_material_id}");
                $inMovementId = null;
                $receivedValue = null;

                if ($receivedQty !== '0.0000' && bccomp($receivedQty, '0', BcMath::STORAGE_SCALE) > 0) {
                    $destBalance = $destBalance instanceof OutletIngredient
                        ? $destBalance
                        : OutletIngredient::query()->create([
                            'outlet_id' => $destinationId,
                            'raw_material_id' => $item->raw_material_id,
                            'stock_qty' => '0',
                            'minimum_stock' => '0',
                            'wac_unit_cost' => '0',
                            'inventory_value' => '0',
                            'needs_cost_baseline' => false,
                        ]);

                    [$inMovement, $destStockAfter, $destValueAfter, $destWacAfter, $receivedValue] = $this->postInbound(
                        $transfer,
                        $item,
                        $material,
                        $destBalance,
                        $actor,
                        $destinationId,
                        'TRANSFER_IN',
                        $receivedQty,
                        $isUnvalued,
                        $snapshot,
                        StockTransferReference::inIdempotencyKey((int) $transfer->id, (int) $item->id),
                        $isUnvalued ? 'legacy_unvalued' : 'wac',
                    );
                    $inMovementId = (int) $inMovement->id;
                    $this->updateBalance($destBalance, $destStockAfter, $destValueAfter, $destWacAfter, $isUnvalued);
                    $material->current_stock = $destStockAfter;
                    $material->save();
                }

                $returnMovementId = null;
                $discrepancyValue = null;

                if (bccomp($shortageQty, '0', BcMath::STORAGE_SCALE) > 0) {
                    if (! $isUnvalued && $snapshot !== null) {
                        $discrepancyValue = BcMath::round(bcmul($shortageQty, $snapshot, BcMath::SCALE), BcMath::MONEY_SCALE);
                    }

                    if ($resolution === StockTransfer::RESOLUTION_RETURN_TO_SOURCE) {
                        $sourceBalance = $balances->get("{$sourceId}:{$item->raw_material_id}");
                        $sourceBalance = $sourceBalance instanceof OutletIngredient
                            ? $sourceBalance
                            : OutletIngredient::query()->create([
                                'outlet_id' => $sourceId,
                                'raw_material_id' => $item->raw_material_id,
                                'stock_qty' => '0',
                                'minimum_stock' => '0',
                                'wac_unit_cost' => '0',
                                'inventory_value' => '0',
                                'needs_cost_baseline' => false,
                            ]);

                        [$returnMovement, $srcStockAfter, $srcValueAfter, $srcWacAfter] = $this->postInbound(
                            $transfer,
                            $item,
                            $material,
                            $sourceBalance,
                            $actor,
                            $sourceId,
                            'TRANSFER_RETURN',
                            $shortageQty,
                            $isUnvalued,
                            $snapshot,
                            StockTransferReference::returnIdempotencyKey((int) $transfer->id, (int) $item->id),
                            $isUnvalued ? 'legacy_unvalued' : 'wac',
                        );
                        $returnMovementId = (int) $returnMovement->id;
                        $this->updateBalance($sourceBalance, $srcStockAfter, $srcValueAfter, $srcWacAfter, $isUnvalued);
                        $material->current_stock = $srcStockAfter;
                        $material->save();
                    }
                }

                $item->update([
                    'received_qty' => $receivedQty,
                    'shortage_qty' => $shortageQty,
                    'received_value' => $receivedValue,
                    'discrepancy_value' => $discrepancyValue,
                    'discrepancy_reason' => $row['discrepancy_reason'],
                    'in_movement_id' => $inMovementId,
                    'return_movement_id' => $returnMovementId,
                ]);
            }

            $newVersion = (int) $transfer->version + 1;
            $transfer->update([
                'status' => StockTransfer::STATUS_RECEIVED,
                'discrepancy_resolution' => $resolution,
                'discrepancy_notes' => $this->nullableText($data['discrepancy_notes'] ?? null),
                'received_by' => $actor->id,
                'received_at' => now(),
                'version' => $newVersion,
            ]);

            $this->recordEvent($transfer, StockTransferEvent::EVENT_RECEIVED, $actor, [
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
                'version' => $newVersion,
                'item_count' => $items->count(),
                'shortage_item_count' => collect($receivedMap)->filter(
                    static fn (array $row): bool => bccomp((string) $row['shortage_qty'], '0', BcMath::STORAGE_SCALE) > 0
                )->count(),
            ]);

            return ['transfer' => $this->loadForResponse($transfer->fresh()), 'replayed' => false];
        });
    }

    public function cancel(int $id, User $actor, int $outletId, int $expectedVersion, string $reason): StockTransfer
    {
        return DB::transaction(function () use ($id, $actor, $outletId, $expectedVersion, $reason): StockTransfer {
            $probe = StockTransfer::query()->findOrFail($id);
            $this->lockOutlets([$probe->source_outlet_id, $probe->destination_outlet_id], [$probe->destination_outlet_id]);
            $transfer = $this->lockTransfer($id);

            if ($transfer->status === StockTransfer::STATUS_DRAFT) {
                if ((int) $transfer->source_outlet_id !== $outletId) {
                    throw StockTransferConflictException::outletContextMismatch('source', $outletId);
                }
            } elseif ($transfer->status === StockTransfer::STATUS_IN_TRANSIT) {
                if (! in_array($actor->role, [Role::Admin, Role::Manager], true)) {
                    throw new AccessDeniedHttpException('inventory_cannot_cancel_in_transit');
                }

                if (! in_array($outletId, [(int) $transfer->source_outlet_id, (int) $transfer->destination_outlet_id], true)) {
                    throw StockTransferConflictException::outletContextMismatch('source/destination', $outletId);
                }
            } else {
                throw StockTransferConflictException::invalidStatus($transfer->status, 'be cancelled');
            }

            if ((int) $transfer->version !== $expectedVersion) {
                throw StockTransferConflictException::versionConflict($expectedVersion, (int) $transfer->version);
            }

            if ($transfer->status === StockTransfer::STATUS_IN_TRANSIT) {
                $items = StockTransferItem::query()
                    ->where('stock_transfer_id', $transfer->id)
                    ->orderBy('raw_material_id')
                    ->lockForUpdate()
                    ->get();
                $materialIds = $items->pluck('raw_material_id')->map(fn ($v): int => (int) $v)->sort()->values()->all();
                $materials = $this->lockMaterials($materialIds);
                $sourceId = (int) $transfer->source_outlet_id;
                $balances = $this->lockBalances([$sourceId], $materialIds);

                $inboundChecks = [];

                foreach ($items as $item) {
                    $material = $materials->get((int) $item->raw_material_id);
                    $balance = $balances->get("{$sourceId}:{$item->raw_material_id}");

                    if (! $material instanceof RawMaterial || ! $balance instanceof OutletIngredient) {
                        throw (new ModelNotFoundException)->setModel(RawMaterial::class, [(int) $item->raw_material_id]);
                    }

                    $inboundChecks[] = $this->inboundValuationCheck(
                        $sourceId,
                        $item,
                        $material,
                        $balance,
                        (bool) $item->is_unvalued,
                    );
                }

                $this->assertInboundValuationCompatible($inboundChecks);

                foreach ($items as $item) {
                    $material = $materials->get((int) $item->raw_material_id);
                    $balance = $balances->get("{$sourceId}:{$item->raw_material_id}");

                    if (! $material instanceof RawMaterial || ! $balance instanceof OutletIngredient) {
                        throw (new ModelNotFoundException)->setModel(RawMaterial::class, [(int) $item->raw_material_id]);
                    }

                    $qty = BcMath::round((string) $item->sent_qty);
                    $isUnvalued = (bool) $item->is_unvalued;
                    $snapshot = $item->unit_cost_snapshot !== null ? BcMath::round((string) $item->unit_cost_snapshot) : null;

                    [$movement, $stockAfter, $valueAfter, $wacAfter] = $this->postInbound(
                        $transfer,
                        $item,
                        $material,
                        $balance,
                        $actor,
                        $sourceId,
                        'TRANSFER_RETURN',
                        $qty,
                        $isUnvalued,
                        $snapshot,
                        StockTransferReference::returnIdempotencyKey((int) $transfer->id, (int) $item->id),
                        $isUnvalued ? 'legacy_unvalued' : 'wac',
                    );

                    $this->updateBalance($balance, $stockAfter, $valueAfter, $wacAfter, $isUnvalued);
                    $material->current_stock = $stockAfter;
                    $material->save();
                    $item->update(['return_movement_id' => $movement->id]);
                }
            }

            $newVersion = (int) $transfer->version + 1;
            $transfer->update([
                'status' => StockTransfer::STATUS_CANCELLED,
                'cancel_reason' => trim($reason),
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'version' => $newVersion,
            ]);

            $this->recordEvent($transfer, StockTransferEvent::EVENT_CANCELLED, $actor, [
                'reason' => trim($reason),
                'version' => $newVersion,
            ]);

            return $this->loadForResponse($transfer->fresh());
        });
    }

    /**
     * @param  list<int>  $outletIds
     * @param  list<int>  $requireActiveIds
     * @return array<int, Outlet>
     */
    private function lockOutlets(array $outletIds, array $requireActiveIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $outletIds)));
        sort($ids, SORT_NUMERIC);
        $outlets = Outlet::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($requireActiveIds as $id) {
            $outlet = $outlets->get((int) $id);

            if (! $outlet instanceof Outlet) {
                throw ValidationException::withMessages([
                    'outlet_id' => ["Outlet {$id} does not exist."],
                ]);
            }

            if (! $outlet->is_active) {
                throw new ConflictHttpException('outlet_inactive');
            }
        }

        return $outlets->all();
    }

    private function lockTransfer(int $id): StockTransfer
    {
        $transfer = StockTransfer::query()->whereKey($id)->lockForUpdate()->first();

        if (! $transfer instanceof StockTransfer) {
            throw (new ModelNotFoundException)->setModel(StockTransfer::class, [$id]);
        }

        return $transfer;
    }

    /**
     * @param  list<int>  $materialIds
     * @return EloquentCollection<int, RawMaterial>
     */
    private function lockMaterials(array $materialIds): EloquentCollection
    {
        if ($materialIds === []) {
            return new EloquentCollection;
        }

        return RawMaterial::withTrashed()
            ->whereIn('id', $materialIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  list<int>  $outletIds
     * @param  list<int>  $materialIds
     * @return EloquentCollection<string, OutletIngredient>
     */
    private function lockBalances(array $outletIds, array $materialIds): EloquentCollection
    {
        $outletIds = array_values(array_unique(array_map('intval', $outletIds)));
        $materialIds = array_values(array_unique(array_map('intval', $materialIds)));
        sort($outletIds, SORT_NUMERIC);
        sort($materialIds, SORT_NUMERIC);

        if ($outletIds === [] || $materialIds === []) {
            return new EloquentCollection;
        }

        $fetch = function () use ($outletIds, $materialIds): EloquentCollection {
            return OutletIngredient::query()
                ->whereIn('outlet_id', $outletIds)
                ->whereIn('raw_material_id', $materialIds)
                ->orderBy('outlet_id')
                ->orderBy('raw_material_id')
                ->lockForUpdate()
                ->get()
                ->keyBy(static fn (OutletIngredient $row): string => "{$row->outlet_id}:{$row->raw_material_id}");
        };

        $balances = $fetch();

        foreach ($outletIds as $outletId) {
            foreach ($materialIds as $materialId) {
                if (! $balances->has("{$outletId}:{$materialId}")) {
                    OutletIngredient::query()->create([
                        'outlet_id' => $outletId,
                        'raw_material_id' => $materialId,
                        'stock_qty' => '0',
                        'minimum_stock' => '0',
                        'wac_unit_cost' => '0',
                        'inventory_value' => '0',
                        'needs_cost_baseline' => false,
                    ]);
                }
            }
        }

        return $fetch();
    }

    /**
     * @return array{0: StockMovement, 1: string, 2: string, 3: string, 4: ?string}
     */
    private function postInbound(
        StockTransfer $transfer,
        StockTransferItem $item,
        RawMaterial $material,
        OutletIngredient $balance,
        User $actor,
        int $outletId,
        string $movementType,
        string $qty,
        bool $isUnvalued,
        ?string $snapshot,
        string $idempotencyKey,
        string $costSource,
    ): array {
        $stockBefore = BcMath::round((string) $balance->stock_qty);
        $valueBefore = BcMath::round((string) $balance->inventory_value);
        $wacBefore = BcMath::round((string) $balance->wac_unit_cost);
        $receivedValue = null;

        if (! $isUnvalued && $snapshot !== null) {
            $cost = BcMath::round(bcmul($qty, $snapshot, BcMath::SCALE), BcMath::MONEY_SCALE);
            $result = $this->wac->calculate(
                (string) $balance->stock_qty,
                (string) $balance->inventory_value,
                (string) $balance->wac_unit_cost,
                $qty,
                $cost,
                'in',
            );
            $stockAfter = $result->stockQty;
            $valueAfter = $result->inventoryValue;
            $wacAfter = $result->wacUnitCost;
            $valueDelta = BcMath::round(bcsub($valueAfter, $valueBefore, BcMath::SCALE));
            $unitCostSnapshot = $snapshot;
            $movementValueDelta = $valueDelta;
            $receivedValue = BcMath::round(bcmul($qty, $snapshot, BcMath::SCALE), BcMath::MONEY_SCALE);
        } else {
            $stockAfter = BcMath::round(bcadd($stockBefore, $qty, BcMath::SCALE));
            $valueAfter = $valueBefore;
            $wacAfter = $wacBefore;
            $valueDelta = null;
            $unitCostSnapshot = null;
            $movementValueDelta = null;
            $costSource = 'legacy_unvalued';
        }

        $outlet = Outlet::query()->findOrFail($outletId);
        $reason = $movementType === 'TRANSFER_RETURN'
            ? "Transfer {$transfer->transfer_number} return to {$outlet->code}"
            : "Transfer {$transfer->transfer_number} received at {$outlet->code}";

        $movement = $this->movements->create([
            'raw_material_id' => $item->raw_material_id,
            'user_id' => $actor->id,
            'outlet_id' => $outletId,
            'movement_type' => $movementType,
            'quantity' => $qty,
            'qty_delta' => $qty,
            'balance_before' => $stockBefore,
            'balance_after' => $stockAfter,
            'reason' => $reason,
            'reference_id' => StockTransferReference::forTransfer((int) $transfer->id),
            'input_unit_id' => $item->base_unit_id,
            'input_qty' => $qty,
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
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => RequestFingerprint::make([
                'stock_transfer_id' => (int) $transfer->id,
                'item_id' => (int) $item->id,
                'movement_type' => $movementType,
                'qty' => $qty,
            ]),
        ]);

        return [$movement, $stockAfter, $valueAfter, $wacAfter, $receivedValue];
    }

    /**
     * @return array{outlet_id: int, raw_material_id: int, sku: string, stock_qty: string, needs_cost_baseline: bool, wac_unit_cost: string, is_unvalued: bool}
     */
    private function inboundValuationCheck(
        int $outletId,
        StockTransferItem $item,
        RawMaterial $material,
        ?OutletIngredient $balance,
        bool $isUnvalued,
    ): array {
        return [
            'outlet_id' => $outletId,
            'raw_material_id' => (int) $item->raw_material_id,
            'sku' => (string) $material->sku,
            'stock_qty' => $balance instanceof OutletIngredient ? BcMath::round((string) $balance->stock_qty) : '0.0000',
            'needs_cost_baseline' => $balance instanceof OutletIngredient && (bool) $balance->needs_cost_baseline,
            'wac_unit_cost' => $balance instanceof OutletIngredient ? BcMath::round((string) $balance->wac_unit_cost) : '0.0000',
            'is_unvalued' => $isUnvalued,
        ];
    }

    /**
     * Reject mixing costed and legacy-unvalued stock when the receiving
     * balance is non-empty. An empty balance may establish a fresh baseline
     * in either direction.
     *
     * @param  list<array{outlet_id: int, raw_material_id: int, sku: string, stock_qty: string, needs_cost_baseline: bool, wac_unit_cost: string, is_unvalued: bool}>  $checks
     */
    private function assertInboundValuationCompatible(array $checks): void
    {
        $baselineConflicts = [];
        $unvaluedConflicts = [];

        foreach ($checks as $check) {
            if (bccomp($check['stock_qty'], '0', BcMath::STORAGE_SCALE) <= 0) {
                continue;
            }

            $detail = [
                'outlet_id' => $check['outlet_id'],
                'raw_material_id' => $check['raw_material_id'],
                'sku' => $check['sku'],
                'stock_qty' => $check['stock_qty'],
            ];

            if ($check['is_unvalued']) {
                if (! $check['needs_cost_baseline']) {
                    $unvaluedConflicts[] = $detail;
                }

                continue;
            }

            if (
                $check['needs_cost_baseline']
                || bccomp($check['wac_unit_cost'], '0', BcMath::STORAGE_SCALE) <= 0
            ) {
                $baselineConflicts[] = $detail;
            }
        }

        if ($baselineConflicts !== []) {
            throw StockTransferConflictException::targetNeedsCostBaseline($baselineConflicts);
        }

        if ($unvaluedConflicts !== []) {
            throw StockTransferConflictException::unvaluedIntoValuedStock($unvaluedConflicts);
        }
    }

    private function updateBalance(
        OutletIngredient $balance,
        string $stockQty,
        string $inventoryValue,
        string $wacUnitCost,
        ?bool $needsCostBaseline,
    ): void {
        $attributes = [
            'stock_qty' => $stockQty,
            'inventory_value' => $inventoryValue,
            'wac_unit_cost' => $wacUnitCost,
        ];

        if ($needsCostBaseline !== null) {
            $attributes['needs_cost_baseline'] = $needsCostBaseline;
        }

        $balance->update($attributes);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{raw_material_id: int, base_unit_id: ?int, sent_qty: string, input_unit_id: ?int, input_qty: ?string}>
     */
    private function normalizeDraftItems(array $rows): array
    {
        if ($rows === []) {
            throw ValidationException::withMessages(['items' => ['A transfer needs at least one item.']]);
        }

        $ids = [];

        foreach ($rows as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(["items.{$index}" => ['Each item must be an object.']]);
            }

            $materialId = (int) ($row['raw_material_id'] ?? 0);

            if ($materialId <= 0) {
                throw ValidationException::withMessages(["items.{$index}.raw_material_id" => ['Raw material is required.']]);
            }

            if (in_array($materialId, $ids, true)) {
                throw ValidationException::withMessages(["items.{$index}.raw_material_id" => ['Each material may only appear once.']]);
            }

            $ids[] = $materialId;
        }

        $materials = RawMaterial::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $normalized = [];

        foreach ($rows as $index => $row) {
            $materialId = (int) ($row['raw_material_id'] ?? 0);
            $material = $materials->get($materialId);

            if (! $material instanceof RawMaterial) {
                throw ValidationException::withMessages([
                    "items.{$index}.raw_material_id" => ['The selected raw material is invalid, inactive, or deleted.'],
                ]);
            }

            $inputQtyRaw = $row['input_qty'] ?? null;
            $inputUnitRaw = $row['input_unit_id'] ?? null;
            $inputUnitId = $inputUnitRaw !== null && $inputUnitRaw !== '' ? (int) $inputUnitRaw : null;
            $inputQty = null;

            if ($inputQtyRaw !== null && $inputQtyRaw !== '') {
                if ($inputUnitId === null) {
                    throw ValidationException::withMessages([
                        "items.{$index}.input_unit_id" => ['An input unit is required when input_qty is provided.'],
                    ]);
                }

                if ($material->base_unit_id === null) {
                    throw ValidationException::withMessages([
                        "items.{$index}.input_unit_id" => ['The material has no base unit, so conversions are not allowed.'],
                    ]);
                }

                $unit = Unit::query()->find($inputUnitId);
                $baseUnit = Unit::query()->find((int) $material->base_unit_id);

                if (! $unit instanceof Unit || ! $baseUnit instanceof Unit) {
                    throw ValidationException::withMessages([
                        "items.{$index}.input_unit_id" => ['The selected unit is invalid.'],
                    ]);
                }

                $inputQty = BcMath::round((string) $inputQtyRaw, BcMath::STORAGE_SCALE);

                if (bccomp($inputQty, '0', BcMath::STORAGE_SCALE) <= 0) {
                    throw ValidationException::withMessages([
                        "items.{$index}.input_qty" => ['Input quantity must be greater than zero.'],
                    ]);
                }

                $factor = $this->conversions->factor($unit, $baseUnit, $materialId);
                $sentQty = BcMath::round(bcmul($inputQty, $factor, BcMath::SCALE), BcMath::STORAGE_SCALE);
            } else {
                $sentQty = BcMath::round((string) ($row['sent_qty'] ?? '0'), BcMath::STORAGE_SCALE);
                $inputUnitId = null;
            }

            if (bccomp($sentQty, '0', BcMath::STORAGE_SCALE) <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.sent_qty" => ['Sent quantity must be greater than zero.'],
                ]);
            }

            $normalized[] = [
                'raw_material_id' => $materialId,
                'base_unit_id' => $material->base_unit_id !== null ? (int) $material->base_unit_id : null,
                'sent_qty' => $sentQty,
                'input_unit_id' => $inputUnitId,
                'input_qty' => $inputQty,
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{raw_material_id: int, base_unit_id: ?int, sent_qty: string, input_unit_id: ?int, input_qty: ?string}>  $items
     */
    private function replaceItems(StockTransfer $transfer, array $items, int $sourceOutletId): void
    {
        StockTransferItem::query()->where('stock_transfer_id', $transfer->id)->delete();

        foreach ($items as $item) {
            StockTransferItem::query()->create([
                'stock_transfer_id' => $transfer->id,
                'raw_material_id' => $item['raw_material_id'],
                'base_unit_id' => $item['base_unit_id'],
                'sent_qty' => $item['sent_qty'],
                'input_unit_id' => $item['input_unit_id'],
                'input_qty' => $item['input_qty'],
            ]);
        }
    }

    /**
     * @param  EloquentCollection<int, StockTransferItem>  $items
     * @param  array<string, mixed>  $data
     * @return array{0: array<int, array{received_qty: string, shortage_qty: string, discrepancy_reason: ?string}>, 1: ?string}
     */
    private function normalizeReceiveRows(array $data, EloquentCollection $items): array
    {
        $rows = is_array($data['items'] ?? null) ? $data['items'] : [];

        if ($rows === []) {
            throw ValidationException::withMessages(['items' => ['Received items are required.']]);
        }

        $byId = $items->keyBy('id');
        $byMaterial = $items->keyBy('raw_material_id');
        $seen = [];
        $normalized = [];
        $shortageCount = 0;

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

            if (! $item instanceof StockTransferItem) {
                throw ValidationException::withMessages(["items.{$index}" => ['The item does not belong to this transfer.']]);
            }

            if (isset($seen[(int) $item->id])) {
                throw ValidationException::withMessages(["items.{$index}" => ['Duplicate transfer item.']]);
            }
            $seen[(int) $item->id] = true;

            if (! array_key_exists('received_qty', $row) || $row['received_qty'] === '' || $row['received_qty'] === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.received_qty" => ['received_qty is required for every transfer item.'],
                ]);
            }

            $received = BcMath::round((string) $row['received_qty'], BcMath::STORAGE_SCALE);
            $sent = BcMath::round((string) $item->sent_qty);

            if (bccomp($received, '0', BcMath::STORAGE_SCALE) < 0 || bccomp($received, $sent, BcMath::STORAGE_SCALE) > 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.received_qty" => ['received_qty must be between 0 and sent_qty.'],
                ]);
            }

            $shortage = BcMath::round(bcsub($sent, $received, BcMath::SCALE));
            $reason = null;

            if (bccomp($shortage, '0', BcMath::STORAGE_SCALE) > 0) {
                $shortageCount++;
                $reasonRaw = isset($row['discrepancy_reason']) ? trim((string) $row['discrepancy_reason']) : '';

                if (! in_array($reasonRaw, StockTransferItem::DISCREPANCY_REASONS, true)) {
                    throw ValidationException::withMessages([
                        "items.{$index}.discrepancy_reason" => ['discrepancy_reason is required when received_qty is less than sent_qty.'],
                    ]);
                }

                $reason = $reasonRaw;
            }

            $normalized[(int) $item->id] = [
                'received_qty' => $received,
                'shortage_qty' => $shortage,
                'discrepancy_reason' => $reason,
            ];
        }

        if (count($normalized) !== $items->count()) {
            throw ValidationException::withMessages([
                'items' => ['Every transfer item must be included in the receive payload.'],
            ]);
        }

        $resolution = isset($data['discrepancy_resolution']) && $data['discrepancy_resolution'] !== ''
            ? (string) $data['discrepancy_resolution']
            : null;

        if ($shortageCount > 0) {
            if (! in_array($resolution, StockTransfer::RESOLUTIONS, true)) {
                throw ValidationException::withMessages([
                    'discrepancy_resolution' => ['discrepancy_resolution is required when there is a shortage.'],
                ]);
            }
        } else {
            $resolution = null;
        }

        return [$normalized, $resolution];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function normalizeReceiveFingerprint(array $data): array
    {
        $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
        $out = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $out[] = [
                'id' => isset($row['id']) ? (int) $row['id'] : null,
                'raw_material_id' => isset($row['raw_material_id']) ? (int) $row['raw_material_id'] : null,
                'received_qty' => isset($row['received_qty']) ? BcMath::round((string) $row['received_qty']) : null,
                'discrepancy_reason' => $row['discrepancy_reason'] ?? null,
            ];
        }

        usort($out, static fn (array $a, array $b): int => [$a['id'], $a['raw_material_id']] <=> [$b['id'], $b['raw_material_id']]);

        return $out;
    }

    private function replay(
        StockTransfer $transfer,
        string $eventType,
        string $idempotencyKey,
        string $fingerprint,
    ): ?StockTransfer {
        $event = StockTransferEvent::query()
            ->where('event_type', $eventType)
            ->where('payload->idempotency_key', $idempotencyKey)
            ->first();

        if (! $event instanceof StockTransferEvent) {
            return null;
        }

        $payload = $event->payload ?? [];
        $sameTransfer = (int) $event->stock_transfer_id === (int) $transfer->id;
        $sameFingerprint = isset($payload['request_fingerprint'])
            && hash_equals((string) $payload['request_fingerprint'], $fingerprint);

        if ($sameTransfer && $sameFingerprint) {
            return $this->loadForResponse($transfer->fresh());
        }

        throw IdempotencyConflictException::keyReused();
    }

    private function nextTransferNumber(Outlet $source): string
    {
        $localNow = now($source->timezone);
        $businessDate = $localNow->format('Y-m-d');

        /** @var object $row */
        $row = DB::selectOne(
            'INSERT INTO outlet_transfer_sequences (outlet_id, business_date, last_sequence, created_at, updated_at)
             VALUES (?, ?, 1, now(), now())
             ON CONFLICT (outlet_id, business_date)
             DO UPDATE SET last_sequence = outlet_transfer_sequences.last_sequence + 1, updated_at = now()
             RETURNING last_sequence',
            [$source->id, $businessDate],
        );

        return sprintf('TRF-%s-%s-%04d', $source->code, $localNow->format('Ymd'), (int) $row->last_sequence);
    }

    private function nullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function responseRelations(): array
    {
        return [
            'sourceOutlet',
            'destinationOutlet',
            'items' => fn ($query) => $query->orderBy('raw_material_id'),
            'items.rawMaterial' => fn ($query) => $query->withTrashed(),
            'items.rawMaterial.baseUnit',
            'items.baseUnit',
            'items.inputUnit',
            'events' => fn ($query) => $query->orderBy('id'),
            'events.actor',
            'createdBy',
            'dispatchedBy',
            'receivedBy',
            'cancelledBy',
        ];
    }

    private function loadForResponse(StockTransfer $transfer): StockTransfer
    {
        $transfer->load($this->responseRelations());

        return $transfer;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordEvent(StockTransfer $transfer, string $type, User $actor, array $payload = []): StockTransferEvent
    {
        return StockTransferEvent::query()->create([
            'stock_transfer_id' => $transfer->id,
            'event_type' => $type,
            'actor_id' => $actor->id,
            'payload' => $payload,
        ]);
    }
}
