<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\OutletIngredientRepositoryInterface;
use App\Contracts\Repositories\OutletRepositoryInterface;
use App\Contracts\Repositories\RawMaterialRepositoryInterface;
use App\Contracts\Repositories\StockMovementRepositoryInterface;
use App\Contracts\Repositories\StockMovementRequestRepositoryInterface;
use App\Contracts\Repositories\UnitRepositoryInterface;
use App\DTOs\ReversalResult;
use App\DTOs\StockMovementData;
use App\DTOs\StockMovementPreview;
use App\DTOs\StockMovementResult;
use App\Enums\Role;
use App\Exceptions\BaseUnitLockedException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InventoryBaselineConflictException;
use App\Exceptions\OutletNotAvailableException;
use App\Exceptions\ReversalConflictException;
use App\Exceptions\ReversalNotAllowedException;
use App\Exceptions\StockMovementRequestConflictException;
use App\Exceptions\StockMovementRuleException;
use App\Models\InventorySetting;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\StockMovement;
use App\Models\StockMovementRequest;
use App\Models\User;
use App\Services\Recipe\RecipeUsageGuard;
use App\Support\BcMath;
use App\Support\RequestFingerprint;
use Exception;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class InventoryService
{
    /**
     * Inject the repositories and calculation services.
     */
    public function __construct(
        protected RawMaterialRepositoryInterface $materialRepository,
        protected StockMovementRepositoryInterface $movementRepository,
        protected OutletRepositoryInterface $outletRepository,
        protected OutletIngredientRepositoryInterface $outletIngredientRepository,
        protected UnitRepositoryInterface $unitRepository,
        protected UnitConversionService $unitConversionService,
        protected WacCalculationService $wacCalculationService,
        protected StockMovementRequestRepositoryInterface $movementRequestRepository,
        protected RecipeUsageGuard $recipeUsageGuard,
        protected ModifierRuleUsageGuard $modifierRuleUsageGuard,
    ) {}

    // ==========================================
    // RAW MATERIAL MASTER MANAGEMENT
    // ==========================================

    public function getPaginatedMaterials(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        // Defensive: ensure perPage is at least 1
        // (prevent Collection return from repository when perPage = 0)
        $perPage = max(1, $perPage);

        return $this->materialRepository->getAll($filters, $perPage);
    }

    /**
     * Get a raw material by ID securely.
     * Centralized to avoid Controllers hitting the Model directly.
     *
     * @throws ModelNotFoundException
     */
    public function getMaterialById(int $id): RawMaterial
    {
        $material = $this->materialRepository->findById($id);

        if (! $material) {
            throw new ModelNotFoundException("Raw material with ID {$id} not found.");
        }

        return $material;
    }

    public function createMaterial(array $data): RawMaterial
    {
        // Legacy mirror only: stock starts at 0 until the first Stock In.
        $data['current_stock'] = 0;

        try {
            return DB::transaction(function () use ($data) {
                $material = $this->materialRepository->create($data);

                // Keep the per-outlet balance row in step from day one: it is
                // the single source of truth for stock and minimum stock.
                $balance = $this->outletIngredientRepository->ensure($this->outletRepository->default(), $material);
                $this->outletIngredientRepository->update($balance, [
                    'minimum_stock' => (string) $data['minimum_stock'],
                ]);

                return $this->getMaterialById($material->id);
            });
        } catch (Exception $e) {
            Log::error('Failed to create raw material: '.$e->getMessage());
            throw $e;
        }
    }

    public function updateMaterial(int $id, array $data): RawMaterial
    {
        // Security Guard: Prevent direct modification of current_stock through
        // Master update. The column is a deprecated mirror of the balance.
        unset($data['current_stock']);

        // Ensure material exists before update (throws ModelNotFoundException if not)
        $material = $this->getMaterialById($id);

        // The base unit defines what the recorded balances mean; once history
        // exists it can no longer change.
        $baseUnitChanging = array_key_exists('base_unit_id', $data)
            && (int) ($data['base_unit_id'] ?? 0) !== (int) $material->base_unit_id;

        if ($baseUnitChanging && $material->stockMovements()->exists()) {
            throw BaseUnitLockedException::hasMovements();
        }

        try {
            return DB::transaction(function () use ($id, $data, $material, $baseUnitChanging) {
                // A live recipe pins the material's identity: its base unit,
                // and the material itself while it is still active.
                if ($baseUnitChanging) {
                    $this->recipeUsageGuard->assertRawMaterialBaseUnitCanChange($material);
                    $this->modifierRuleUsageGuard->assertRawMaterialBaseUnitCanChange($material);
                }

                if (array_key_exists('is_active', $data)
                    && $material->is_active
                    && ! (bool) $data['is_active']) {
                    $this->recipeUsageGuard->assertRawMaterialCanBeDeactivated($material);
                    $this->modifierRuleUsageGuard->assertRawMaterialUnused($material, 'dinonaktifkan');
                }

                $this->materialRepository->update($id, $data);

                // The alert level lives on the outlet balance, so a master
                // update has to reach it too.
                if (array_key_exists('minimum_stock', $data)) {
                    $material = $this->getMaterialById($id);
                    $balance = $this->outletIngredientRepository->ensure(
                        $this->outletRepository->default(),
                        $material
                    );
                    $this->outletIngredientRepository->update($balance, [
                        'minimum_stock' => (string) $data['minimum_stock'],
                    ]);
                }

                return $this->getMaterialById($id);
            });
        } catch (Exception $e) {
            Log::error("Failed to update raw material ID {$id}: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Delete a raw material (Soft Delete).
     */
    public function deleteMaterial(int $id): bool
    {
        // Ensure it exists before deleting
        $material = $this->getMaterialById($id);

        try {
            return DB::transaction(function () use ($id, $material): bool {
                $this->recipeUsageGuard->assertRawMaterialCanBeDeleted($material);
                $this->modifierRuleUsageGuard->assertRawMaterialUnused($material, 'dihapus');

                return $this->materialRepository->delete($id);
            });
        } catch (Exception $e) {
            Log::error("Failed to delete raw material ID {$id}: ".$e->getMessage());
            throw $e;
        }
    }

    // ==========================================
    // STOCK MOVEMENT (CORE BUSINESS LOGIC)
    // ==========================================

    public function getPaginatedMovements(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        // Defensive: ensure perPage is at least 1
        // (prevent Collection return from repository when perPage = 0)
        $perPage = max(1, $perPage);

        return $this->movementRepository->getAll($filters, $perPage);
    }

    /**
     * Cost trail of one material (valued movements with their WAC snapshots).
     */
    public function getMaterialCostHistory(int $materialId, int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(1, $perPage);

        return $this->movementRepository->getCostHistory($materialId, $filters, $perPage);
    }

    /**
     * Read-only simulation of a movement: conversion, resulting balance,
     * effective cost, WAC, valuation and anomaly flags. Writes nothing.
     */
    public function previewStockMovement(StockMovementData $data, ?Outlet $outlet = null): StockMovementPreview
    {
        $type = $this->normalizeMovementType($data->movementType);
        $material = $this->getMaterialById($data->rawMaterialId);
        $this->assertMaterialMovable($material);

        $outlet ??= $this->outletRepository->default();

        $balance = $this->outletIngredientRepository->find($outlet->id, $material->id)
            ?? $this->pendingBalance($outlet, $material);

        return $this->evaluate($data, $material, $outlet, $balance, $type);
    }

    /**
     * Process a stock movement strictly inside a database transaction with
     * pessimistic locking on the material and its outlet balance.
     *
     * Signed delta semantics are preserved for the legacy contract:
     * - IN         : quantity is positive delta (abs applied)  -> stock += |qty|
     * - OUT        : quantity is negative delta (abs applied) -> stock -= |qty|
     * - ADJUSTMENT : quantity is SIGNED delta (as-is)          -> stock += qty
     *
     * @throws InvalidArgumentException
     * @throws ModelNotFoundException
     * @throws InsufficientStockException
     * @throws StockMovementRuleException
     */
    public function processStockMovement(
        StockMovementData $data,
        User $actor,
        ?string $idempotencyKey = null,
        ?Outlet $outlet = null
    ): StockMovementResult {
        $type = $this->normalizeMovementType($data->movementType);
        $outlet ??= $this->outletRepository->default();

        $fingerprint = $this->fingerprint($data, $actor->id, $outlet);

        // Fast replay path outside the transaction.
        if ($idempotencyKey !== null) {
            $existing = $this->movementRepository->findByIdempotencyKey($idempotencyKey);

            if ($existing !== null) {
                return StockMovementResult::movement($this->replay($existing, $fingerprint), replayed: true);
            }

            $pending = $this->movementRequestRepository->findByIdempotencyKey($idempotencyKey);

            if ($pending !== null) {
                return StockMovementResult::pending($this->replayRequest($pending, $fingerprint), replayed: true);
            }
        }

        try {
            return DB::transaction(function () use ($data, $actor, $type, $idempotencyKey, $fingerprint, $outlet): StockMovementResult {
                $materialQuery = RawMaterial::query();

                if ($type === 'REFUND_RESTOCK') {
                    $materialQuery->withTrashed();
                }

                $material = $materialQuery->where('id', $data->rawMaterialId)
                    ->lockForUpdate()
                    ->first();

                if (! $material) {
                    throw new ModelNotFoundException("Raw material ID {$data->rawMaterialId} not found.");
                }

                if ($type !== 'REFUND_RESTOCK') {
                    $this->assertMaterialMovable($material);
                }

                // SELECT ... FOR UPDATE on the per-outlet balance: concurrent
                // movements on the same material serialize here.
                $balance = $this->outletIngredientRepository->lockOrCreate($outlet, $material);

                $preview = $this->evaluate($data, $material, $outlet, $balance, $type);

                if ($preview->requiresApproval) {
                    // An anomalous purchase entered by inventory waits for
                    // review; the balance is not touched until approval.
                    if ($actor->role === Role::Inventory) {
                        $request = $this->movementRequestRepository->create(
                            $this->pendingRequestAttributes($preview, $data, $actor, $idempotencyKey, $fingerprint)
                        );

                        return StockMovementResult::pending($request);
                    }

                    $this->assertAnomalyAcknowledged($preview, $data);
                }

                $movement = $this->persistMovement(
                    $preview,
                    $data,
                    $actor->id,
                    $idempotencyKey,
                    $fingerprint,
                    $preview->requiresApproval ? $actor->id : null,
                    $material,
                    $balance
                );

                return StockMovementResult::movement($movement);
            });
        } catch (InventoryBaselineConflictException|InsufficientStockException|ModelNotFoundException|InvalidArgumentException|StockMovementRuleException|IdempotencyConflictException $e) {
            // Business exceptions - rethrow without logging as a system failure.
            throw $e;
        } catch (QueryException $e) {
            // A concurrent retry may have inserted the same idempotency key
            // between our lookup and insert; the unique index catches it.
            if ($idempotencyKey !== null && $e->getCode() === '23505') {
                $existing = $this->movementRepository->findByIdempotencyKey($idempotencyKey);

                if ($existing !== null) {
                    return StockMovementResult::movement($this->replay($existing, $fingerprint), replayed: true);
                }

                $pending = $this->movementRequestRepository->findByIdempotencyKey($idempotencyKey);

                if ($pending !== null) {
                    return StockMovementResult::pending($this->replayRequest($pending, $fingerprint), replayed: true);
                }
            }

            $this->logMovementFailure($data, $actor->id, $e);

            throw $e;
        } catch (Exception $e) {
            $this->logMovementFailure($data, $actor->id, $e);

            throw $e;
        }
    }

    // ==========================================
    // INVENTORY SETTINGS
    // ==========================================

    public function getInventorySettings(): InventorySetting
    {
        return $this->outletRepository->settings($this->outletRepository->default());
    }

    /**
     * Total valuation of the default outlet, for the back-office summary.
     *
     * @return array{outlet_id: int, outlet_code: string, total_inventory_value: string, materials_count: int, needs_cost_baseline_count: int}
     */
    public function getValuationSummary(): array
    {
        $outlet = $this->outletRepository->default();
        $summary = $this->outletIngredientRepository->valuationSummary($outlet);

        return [
            'outlet_id' => $outlet->id,
            'outlet_code' => $outlet->code,
            'total_inventory_value' => BcMath::round($summary['total_inventory_value']),
            'materials_count' => $summary['materials_count'],
            'needs_cost_baseline_count' => $summary['needs_cost_baseline_count'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateInventorySettings(array $data): InventorySetting
    {
        return $this->outletRepository->updateSettings(
            $this->outletRepository->default(),
            $data
        );
    }

    // ==========================================
    // MOVEMENT APPROVAL
    // ==========================================

    public function getPaginatedMovementRequests(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(1, $perPage);

        return $this->movementRequestRepository->getAll($filters, $perPage);
    }

    public function getMovementRequestById(int $id): StockMovementRequest
    {
        $request = $this->movementRequestRepository->findById($id);

        if (! $request) {
            throw new ModelNotFoundException("Stock movement request with ID {$id} not found.");
        }

        return $request;
    }

    /**
     * Approve a pending request: lock the request and the balance, recompute
     * the movement against the *current* WAC, then write the ledger row and
     * link it back. A second reviewer gets a 409 once the first commits.
     *
     * @throws ModelNotFoundException
     * @throws StockMovementRequestConflictException
     */
    public function approveMovementRequest(int $id, User $reviewer, ?string $reviewNote = null): StockMovementRequest
    {
        return DB::transaction(function () use ($id, $reviewer, $reviewNote): StockMovementRequest {
            $request = $this->movementRequestRepository->lockById($id);

            if (! $request) {
                throw new ModelNotFoundException("Stock movement request with ID {$id} not found.");
            }

            if (! $request->isPending()) {
                throw StockMovementRequestConflictException::alreadyReviewed($request->status);
            }

            $data = StockMovementData::fromArray($request->payload);
            $type = $this->normalizeMovementType($data->movementType);

            $material = RawMaterial::where('id', $request->raw_material_id)
                ->lockForUpdate()
                ->first();

            if (! $material) {
                throw new ModelNotFoundException("Raw material ID {$request->raw_material_id} not found.");
            }

            $this->assertMaterialMovable($material);

            $outlet = $this->outletRepository->default();
            $balance = $this->outletIngredientRepository->lockOrCreate($outlet, $material);

            // Recompute with the latest balance: the WAC may have moved while
            // the request was waiting (edge 13).
            $preview = $this->evaluate($data, $material, $outlet, $balance, $type);

            $movement = $this->persistMovement(
                $preview,
                $data,
                $request->requested_by,
                null,
                (string) $request->request_fingerprint,
                $reviewer->id,
                $material,
                $balance
            );

            $this->movementRequestRepository->update($request, [
                'status' => StockMovementRequest::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id,
                'review_note' => $reviewNote,
                'reviewed_at' => now(),
                'resulting_movement_id' => $movement->id,
            ]);

            return $request->fresh(['rawMaterial.category', 'requestedBy', 'reviewedBy', 'resultingMovement']);
        });
    }

    /**
     * Reject a pending request. The balance and the ledger stay untouched.
     *
     * @throws ModelNotFoundException
     * @throws StockMovementRequestConflictException
     */
    public function rejectMovementRequest(int $id, User $reviewer, string $reviewNote): StockMovementRequest
    {
        return DB::transaction(function () use ($id, $reviewer, $reviewNote): StockMovementRequest {
            $request = $this->movementRequestRepository->lockById($id);

            if (! $request) {
                throw new ModelNotFoundException("Stock movement request with ID {$id} not found.");
            }

            if (! $request->isPending()) {
                throw StockMovementRequestConflictException::alreadyReviewed($request->status);
            }

            $this->movementRequestRepository->update($request, [
                'status' => StockMovementRequest::STATUS_REJECTED,
                'reviewed_by' => $reviewer->id,
                'review_note' => $reviewNote,
                'reviewed_at' => now(),
            ]);

            return $request->fresh(['rawMaterial.category', 'requestedBy', 'reviewedBy', 'resultingMovement']);
        });
    }

    // ==========================================
    // MOVEMENT REVERSAL
    // ==========================================

    public function getMovementById(int $id): StockMovement
    {
        $movement = $this->movementRepository->findById($id);

        if (! $movement) {
            throw new ModelNotFoundException("Stock movement with ID {$id} not found.");
        }

        return $movement;
    }

    /**
     * Write an opposite REVERSAL row for a movement (at most once) and move the
     * balance back. The original row is never touched: the ledger is immutable.
     *
     * When later movements already changed the balance, the WAC is recomputed
     * from the resulting value and stock, and the caller is told so.
     *
     * @throws ModelNotFoundException
     * @throws ReversalConflictException
     * @throws ReversalNotAllowedException
     * @throws IdempotencyConflictException
     */
    public function reverseStockMovement(
        int $movementId,
        User $actor,
        string $reason,
        string $idempotencyKey
    ): ReversalResult {
        return $this->reverseMovement($movementId, $actor, $reason, $idempotencyKey, 'REVERSAL', null);
    }

    /**
     * Reverse one SALE_OUT row written by an order checkout. The reversal is
     * a SALE_REVERSAL (an INBOUND movement) and restores the original unit
     * cost and value exactly; it is only reachable through an order void.
     */
    public function reverseOrderSaleMovement(
        int $movementId,
        User $actor,
        string $reason,
        string $idempotencyKey
    ): ReversalResult {
        return $this->reverseMovement($movementId, $actor, $reason, $idempotencyKey, 'SALE_REVERSAL', 'SALE_OUT');
    }

    private function reverseMovement(
        int $movementId,
        User $actor,
        string $reason,
        string $idempotencyKey,
        string $reversalType,
        ?string $requiredOriginalType
    ): ReversalResult {
        $fingerprint = RequestFingerprint::make([
            'user_id' => $actor->id,
            'movement_id' => $movementId,
            'reason' => trim($reason),
        ]);

        // Fast replay path outside the transaction.
        $existing = $this->movementRepository->findByIdempotencyKey($idempotencyKey);

        if ($existing !== null) {
            return $this->replayReversal($existing, $movementId, $fingerprint, $reversalType);
        }

        // The key space is shared with movement submissions: reusing a key
        // from a pending request is a conflict, never a second write.
        if ($this->movementRequestRepository->findByIdempotencyKey($idempotencyKey) !== null) {
            throw IdempotencyConflictException::keyReused();
        }

        try {
            return DB::transaction(function () use ($movementId, $actor, $reason, $idempotencyKey, $fingerprint, $reversalType, $requiredOriginalType): ReversalResult {
                $original = $this->movementRepository->lockById($movementId);

                if (! $original) {
                    throw new ModelNotFoundException("Stock movement with ID {$movementId} not found.");
                }

                if ($requiredOriginalType !== null && $original->movement_type !== $requiredOriginalType) {
                    throw ReversalNotAllowedException::notAReversibleOrderSale($original->movement_type);
                }

                if (in_array($original->movement_type, ['TRANSFER_OUT', 'TRANSFER_IN', 'TRANSFER_RETURN'], true)) {
                    throw ReversalNotAllowedException::transferMovementRequiresTransferWorkflow($original->movement_type);
                }

                if (
                    $original->movement_type === 'PURCHASE_IN'
                    && is_string($original->reference_id)
                    && str_starts_with($original->reference_id, 'goods_receipt:')
                ) {
                    throw ReversalNotAllowedException::goodsReceiptMovementRequiresGrWorkflow($original->movement_type);
                }

                if ($requiredOriginalType === null && in_array($original->movement_type, ['SALE_OUT', 'SALE_REVERSAL'], true)) {
                    throw ReversalNotAllowedException::orderMovementRequiresVoid();
                }

                if ($original->movement_type === 'REVERSAL' || $original->movement_type === 'SALE_REVERSAL') {
                    throw ReversalNotAllowedException::cannotReverseReversal();
                }

                if ($original->movement_type === 'REFUND_RESTOCK') {
                    throw ReversalNotAllowedException::refundRestockRequiresRestockWorkflow();
                }

                $alreadyReversed = StockMovement::query()
                    ->where('reference_movement_id', $original->id)
                    ->whereIn('movement_type', ['REVERSAL', 'SALE_REVERSAL'])
                    ->lockForUpdate()
                    ->first() !== null;

                if ($alreadyReversed) {
                    throw ReversalConflictException::alreadyReversed($original->id);
                }

                $material = RawMaterial::where('id', $original->raw_material_id)
                    ->lockForUpdate()
                    ->first();

                if (! $material) {
                    throw new ModelNotFoundException("Raw material ID {$original->raw_material_id} not found.");
                }

                $outlet = Outlet::query()->find($original->outlet_id);

                if ($outlet === null) {
                    // Never fall back to the default outlet: that would post a
                    // reversal into another branch's balance silently.
                    Log::error('Stock movement references a missing outlet', [
                        'movement_id' => $original->id,
                        'outlet_id' => $original->outlet_id,
                    ]);

                    throw OutletNotAvailableException::missingId((int) $original->outlet_id);
                }

                $balance = $this->outletIngredientRepository->lockOrCreate($outlet, $material);

                $qtyDelta = BcMath::round(BcMath::negate((string) $original->qty_delta));
                $stockBefore = BcMath::round((string) $balance->stock_qty);
                $stockAfter = BcMath::round(bcadd($stockBefore, $qtyDelta, BcMath::SCALE));

                if (bccomp($stockAfter, '0', BcMath::STORAGE_SCALE) < 0) {
                    throw ReversalNotAllowedException::wouldMakeStockNegative(
                        $material->name,
                        $stockBefore,
                        $qtyDelta
                    );
                }

                $wacBefore = BcMath::round((string) $balance->wac_unit_cost);
                $valueBefore = BcMath::round((string) $balance->inventory_value);

                // Legacy rows carry no cost basis; value the reversal at the
                // current WAC so removing unpriced stock does not distort the
                // average cost of what remains.
                $valueDelta = $original->value_delta !== null
                    ? BcMath::round(BcMath::negate((string) $original->value_delta))
                    : BcMath::round(bcmul($qtyDelta, $wacBefore, BcMath::SCALE));
                $valueAfter = BcMath::round(bcadd($valueBefore, $valueDelta, BcMath::SCALE));

                if (bccomp($valueAfter, '0', BcMath::STORAGE_SCALE) < 0) {
                    throw ReversalNotAllowedException::wouldMakeValueNegative(
                        $material->name,
                        $valueBefore,
                        $valueDelta
                    );
                }

                // A zero balance never keeps residual value from rounding.
                if (BcMath::isZero($stockAfter)) {
                    $valueAfter = '0';
                }

                $wacAfter = BcMath::isZero($stockAfter)
                    ? '0'
                    : BcMath::round(bcdiv($valueAfter, $stockAfter, BcMath::SCALE));

                $wacRecalculated = $this->hasLaterOutbound($original);

                $movement = $this->movementRepository->create([
                    'raw_material_id' => $original->raw_material_id,
                    'user_id' => $actor->id,
                    'outlet_id' => $outlet->id,
                    'movement_type' => $reversalType,
                    'quantity' => $qtyDelta,
                    'qty_delta' => $qtyDelta,
                    'balance_before' => $stockBefore,
                    'balance_after' => $stockAfter,
                    'reason' => $reason,
                    'reference_id' => $original->reference_id,
                    'input_unit_id' => $original->input_unit_id,
                    'input_qty' => $original->input_qty,
                    'unit_cost_snapshot' => $original->unit_cost_snapshot,
                    'wac_before' => $wacBefore,
                    'wac_after' => $wacAfter,
                    'value_before' => $valueBefore,
                    'value_delta' => $valueDelta,
                    'value_after' => $valueAfter,
                    'cost_source' => 'reversal',
                    'reference_movement_id' => $original->id,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                ]);

                $this->outletIngredientRepository->update($balance, [
                    'stock_qty' => $stockAfter,
                    'wac_unit_cost' => $wacAfter,
                    'inventory_value' => $valueAfter,
                ]);

                // Dual-write the legacy master column during the transition.
                $material->current_stock = $stockAfter;
                $material->save();

                return new ReversalResult($movement, $wacRecalculated);
            });
        } catch (QueryException $e) {
            // The partial unique index catches a concurrent double reversal;
            // the idempotency index catches a concurrent retry of one request.
            if ($e->getCode() === '23505') {
                $existing = $this->movementRepository->findByIdempotencyKey($idempotencyKey);

                if ($existing !== null) {
                    return $this->replayReversal($existing, $movementId, $fingerprint, $reversalType);
                }

                throw ReversalConflictException::alreadyReversed($movementId);
            }

            throw $e;
        }
    }

    /**
     * Whether a later movement reduced the stock, meaning a reversal now has
     * to recompute the WAC instead of restoring the exact prior state.
     */
    private function hasLaterOutbound(StockMovement $original): bool
    {
        return StockMovement::query()
            ->where('raw_material_id', $original->raw_material_id)
            ->where('outlet_id', $original->outlet_id)
            ->where('id', '>', $original->id)
            ->where('movement_type', '!=', 'REVERSAL')
            ->where('qty_delta', '<', '0')
            ->exists();
    }

    private function replayReversal(
        StockMovement $existing,
        int $movementId,
        string $fingerprint,
        string $reversalType
    ): ReversalResult {
        if ($existing->movement_type !== $reversalType
            || (int) $existing->reference_movement_id !== $movementId
            || ! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        $original = StockMovement::query()->find($movementId);

        return new ReversalResult(
            $existing,
            $original !== null && $this->hasLaterOutbound($original),
            replayed: true,
        );
    }

    // ==========================================
    // MOVEMENT INTERNALS
    // ==========================================

    /**
     * Core movement math shared by preview and commit.
     */
    private function evaluate(
        StockMovementData $data,
        RawMaterial $material,
        Outlet $outlet,
        OutletIngredient $balance,
        string $type
    ): StockMovementPreview {
        $isInbound = in_array($type, StockMovement::INBOUND_TYPES, true);
        $isOutbound = in_array($type, StockMovement::OUTBOUND_TYPES, true);

        if ($data->quantity !== null && $data->inputQty !== null) {
            throw StockMovementRuleException::quantityOrInputQuantity();
        }

        $enteredQty = BcMath::normalize($data->inputQty ?? (string) $data->quantity);

        if (BcMath::isZero(BcMath::round($enteredQty))) {
            throw StockMovementRuleException::zeroQuantity();
        }

        $baseUnit = $material->base_unit_id !== null
            ? $this->unitRepository->findById($material->base_unit_id)
            : null;

        $inputUnit = null;
        $factor = '1';
        $path = [];
        $qtyBase = $enteredQty;

        if ($data->inputUnitId !== null) {
            $inputUnit = $this->unitRepository->findById($data->inputUnitId);

            if ($inputUnit === null) {
                throw new InvalidArgumentException("Input unit ID {$data->inputUnitId} not found.");
            }

            if ($baseUnit === null) {
                throw StockMovementRuleException::inputUnitRequiresBaseUnit();
            }

            $factor = $this->unitConversionService->factor($inputUnit, $baseUnit, $material->id);
            $path = $this->unitConversionService->path($inputUnit, $baseUnit, $material->id);
            $qtyBase = bcmul($enteredQty, $factor, BcMath::SCALE);
        }

        $qtyDelta = match (true) {
            $isInbound => BcMath::abs($qtyBase),
            $isOutbound => BcMath::negate(BcMath::abs($qtyBase)),
            default => $qtyBase, // ADJUSTMENT: already signed
        };

        $qtyDelta = BcMath::round($qtyDelta);

        if (BcMath::isZero($qtyDelta)) {
            throw StockMovementRuleException::zeroQuantity();
        }

        [$gross, $discount, $extra, $net, $costDelta, $costSource] = $this->resolveCost($data, $type, $enteredQty, $isInbound);

        if ($isInbound) {
            $this->assertInboundBaselineCompatible(
                $balance,
                $material,
                $outlet,
                $net !== null && bccomp($net, '0', BcMath::MONEY_SCALE) > 0,
            );
        }

        $kind = match (true) {
            $isInbound => 'in',
            $isOutbound => 'out',
            default => 'adjust',
        };

        $wacResult = $this->wacCalculationService->calculate(
            (string) $balance->stock_qty,
            (string) $balance->inventory_value,
            (string) $balance->wac_unit_cost,
            $qtyDelta,
            $costDelta,
            $kind
        );

        if (bccomp($wacResult->stockQty, '0', 4) < 0) {
            // Amounts are in base units, so label them with the base unit.
            $unitLabel = $baseUnit === null ? $material->unit : $baseUnit->code;

            throw new InsufficientStockException(
                "Insufficient stock for '{$material->name}'. ".
                "Available: {$balance->stock_qty} {$unitLabel}, ".
                "Requested change: {$qtyDelta} {$unitLabel}, ".
                "Result would be: {$wacResult->stockQty} {$unitLabel}."
            );
        }

        $wacBefore = BcMath::round((string) $balance->wac_unit_cost);
        $valueBefore = BcMath::round((string) $balance->inventory_value);
        $valueAfter = $wacResult->inventoryValue;
        $valueDelta = BcMath::round(bcsub($valueAfter, $valueBefore, BcMath::SCALE));

        $unitCost = $isInbound && $net !== null
            ? BcMath::round(bcdiv($net, $qtyDelta, BcMath::SCALE))
            : ($isInbound ? null : $wacBefore);

        [$variancePercent, $requiresApproval] = $this->assessVariance($type, $unitCost, $wacBefore, $material, $outlet);

        return new StockMovementPreview(
            rawMaterialId: $material->id,
            outletId: $outlet->id,
            movementType: $type,
            inputUnitId: $inputUnit->id ?? $material->base_unit_id,
            inputUnitCode: $inputUnit->code ?? $baseUnit?->code,
            inputQty: BcMath::round($enteredQty),
            baseUnitId: $material->base_unit_id,
            baseUnitCode: $baseUnit?->code,
            conversionFactor: BcMath::normalize($factor),
            conversionPath: $path,
            qtyDelta: $qtyDelta,
            stockBefore: BcMath::round((string) $balance->stock_qty),
            stockAfter: $wacResult->stockQty,
            wacBefore: $wacBefore,
            wacAfter: $wacResult->wacUnitCost,
            unitCost: $unitCost,
            grossTotalCost: $gross,
            discountAmount: $discount,
            allocatedExtraCost: $extra,
            netTotalCost: $net,
            costSource: $costSource,
            valueBefore: $valueBefore,
            valueDelta: $valueDelta,
            valueAfter: $valueAfter,
            requiresApproval: $requiresApproval,
            variancePercent: $variancePercent,
        );
    }

    private function assertInboundBaselineCompatible(
        OutletIngredient $balance,
        RawMaterial $material,
        Outlet $outlet,
        bool $incomingHasCost,
    ): void {
        $stock = BcMath::round((string) $balance->stock_qty);

        if (bccomp($stock, '0', BcMath::STORAGE_SCALE) <= 0) {
            return;
        }

        $detail = [
            'outlet_id' => (int) $outlet->id,
            'raw_material_id' => (int) $material->id,
            'sku' => (string) $material->sku,
            'stock_qty' => $stock,
        ];

        if ($incomingHasCost) {
            $wac = BcMath::round((string) $balance->wac_unit_cost);

            if ((bool) $balance->needs_cost_baseline || bccomp($wac, '0', BcMath::STORAGE_SCALE) <= 0) {
                throw InventoryBaselineConflictException::targetNeedsCostBaseline($detail);
            }

            return;
        }

        if (! (bool) $balance->needs_cost_baseline) {
            throw InventoryBaselineConflictException::unvaluedIntoValuedStock($detail);
        }
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string, 4: string, 5: string}
     *                                                                                     [gross, discount, extra, net, cost delta, cost source]
     */
    private function resolveCost(StockMovementData $data, string $type, string $enteredQty, bool $isInbound): array
    {
        $hasCostInput = $data->grossTotalCost !== null
            || $data->unitCost !== null
            || $data->discountAmount !== null
            || $data->allocatedExtraCost !== null;

        if (! $isInbound) {
            if ($hasCostInput) {
                throw StockMovementRuleException::costOnlyForInbound();
            }

            return [null, null, null, null, '0', 'wac'];
        }

        $gross = null;
        $discount = null;
        $extra = null;
        $net = null;
        $costDelta = '0';

        if ($hasCostInput) {
            $gross = $data->costInputMode === 'per_unit'
                ? BcMath::round(bcmul($enteredQty, (string) $data->unitCost, BcMath::SCALE), BcMath::MONEY_SCALE)
                : BcMath::round((string) $data->grossTotalCost, BcMath::MONEY_SCALE);

            $discount = BcMath::round($data->discountAmount ?? '0', BcMath::MONEY_SCALE);
            $extra = BcMath::round($data->allocatedExtraCost ?? '0', BcMath::MONEY_SCALE);

            // net = (gross - discount) + allocated extra cost
            $net = bcadd(bcsub($gross, $discount, BcMath::SCALE), $extra, BcMath::SCALE);

            if (bccomp($net, '0', BcMath::SCALE) < 0) {
                throw StockMovementRuleException::negativeNetCost();
            }

            $costDelta = $net;
        }

        if ($type === 'PURCHASE_IN' && BcMath::isZero($costDelta)) {
            throw StockMovementRuleException::purchaseRequiresCost();
        }

        $costSource = match ($type) {
            'PURCHASE_IN' => 'purchase',
            'BONUS_IN' => 'bonus',
            'IN' => 'legacy_unvalued',
            'REFUND_RESTOCK' => 'refund_restock',
            default => 'manual',
        };

        return [
            $gross !== null ? BcMath::round($gross, BcMath::MONEY_SCALE) : null,
            $discount !== null ? BcMath::round($discount, BcMath::MONEY_SCALE) : null,
            $extra !== null ? BcMath::round($extra, BcMath::MONEY_SCALE) : null,
            $net !== null ? BcMath::round($net, BcMath::MONEY_SCALE) : null,
            $costDelta,
            $costSource,
        ];
    }

    /**
     * Anomaly check (DL-04): only costed purchases, against WAC or, when WAC
     * is still zero, the last purchase price.
     *
     * @return array{0: ?string, 1: bool} [variance percent, requires approval]
     */
    private function assessVariance(
        string $type,
        ?string $unitCost,
        string $wacBefore,
        RawMaterial $material,
        Outlet $outlet
    ): array {
        if ($type !== 'PURCHASE_IN' || $unitCost === null) {
            return [null, false];
        }

        $reference = bccomp($wacBefore, '0', 8) > 0
            ? $wacBefore
            : ($this->movementRepository->lastPurchaseUnitCost($material->id, $outlet->id) ?? '0');

        if (bccomp($reference, '0', 8) <= 0) {
            return [null, false];
        }

        $variance = bcmul(bcdiv(bcsub($unitCost, $reference, 8), $reference, 8), '100', 8);
        $threshold = $this->outletRepository->costVarianceThreshold($outlet);

        return [
            BcMath::round($variance, 2),
            bccomp(BcMath::abs($variance), $threshold, 8) > 0,
        ];
    }

    /**
     * Write the movement and move the balance in one step. Callers own the
     * surrounding transaction and the row locks.
     */
    private function persistMovement(
        StockMovementPreview $preview,
        StockMovementData $data,
        string $userId,
        ?string $idempotencyKey,
        string $fingerprint,
        ?string $approvedBy,
        RawMaterial $material,
        OutletIngredient $balance
    ): StockMovement {
        $movement = $this->movementRepository->create(
            $this->movementAttributes($preview, $data, $userId, $idempotencyKey, $fingerprint, $approvedBy)
        );

        $balanceAttributes = [
            'stock_qty' => $preview->stockAfter,
            'wac_unit_cost' => $preview->wacAfter,
            'inventory_value' => $preview->valueAfter,
        ];

        // Regular inbound transitions maintain the cost-baseline flag: a
        // costed inbound on an empty balance establishes the baseline, while
        // an unvalued inbound on an empty balance marks it as unvalued.
        if (
            in_array($preview->movementType, ['IN', 'PURCHASE_IN', 'BONUS_IN', 'REFUND_RESTOCK'], true)
            && bccomp($preview->qtyDelta, '0', BcMath::SCALE) > 0
        ) {
            $incomingHasCost = $preview->netTotalCost !== null
                && bccomp((string) $preview->netTotalCost, '0', BcMath::MONEY_SCALE) > 0;

            $balanceAttributes['needs_cost_baseline'] = ! $incomingHasCost;
        }

        $this->outletIngredientRepository->update($balance, $balanceAttributes);

        // Dual-write for the transition: the legacy master column must
        // keep matching the outlet balance until it is deprecated.
        $material->current_stock = $preview->stockAfter;
        $material->save();

        return $movement;
    }

    /**
     * @return array<string, mixed>
     */
    private function pendingRequestAttributes(
        StockMovementPreview $preview,
        StockMovementData $data,
        User $actor,
        ?string $idempotencyKey,
        string $fingerprint
    ): array {
        return [
            'outlet_id' => $preview->outletId,
            'raw_material_id' => $preview->rawMaterialId,
            'requested_by' => $actor->id,
            'movement_type' => $preview->movementType,
            'payload' => $data->toArray(),
            'request_fingerprint' => $fingerprint,
            'status' => StockMovementRequest::STATUS_PENDING,
            'variance_percent' => $preview->variancePercent,
            'unit_cost_snapshot' => $preview->unitCost,
            'wac_before' => $preview->wacBefore,
            'idempotency_key' => $idempotencyKey,
        ];
    }

    /**
     * An admin or manager records an anomalous purchase only after explicitly
     * acknowledging it with a meaningful reason.
     */
    private function assertAnomalyAcknowledged(StockMovementPreview $preview, StockMovementData $data): void
    {
        if (! $data->anomalyAcknowledged) {
            throw StockMovementRuleException::anomalyRequiresAcknowledgement($preview->variancePercent);
        }

        if (mb_strlen(trim($data->reason)) < 10) {
            throw StockMovementRuleException::anomalyReasonTooShort();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function movementAttributes(
        StockMovementPreview $preview,
        StockMovementData $data,
        string $userId,
        ?string $idempotencyKey,
        string $fingerprint,
        ?string $approvedBy = null
    ): array {
        return [
            'raw_material_id' => $preview->rawMaterialId,
            'user_id' => $userId,
            'outlet_id' => $preview->outletId,
            'movement_type' => $preview->movementType,
            'quantity' => $preview->qtyDelta,
            'qty_delta' => $preview->qtyDelta,
            'balance_before' => $preview->stockBefore,
            'balance_after' => $preview->stockAfter,
            'reason' => $data->reason,
            'reference_id' => $data->referenceId,
            'order_item_id' => $data->orderItemId,
            'input_unit_id' => $preview->inputUnitId,
            'input_qty' => $preview->inputQty,
            'cost_input_mode' => $data->costInputMode,
            'gross_total_cost' => $preview->grossTotalCost,
            'discount_amount' => $preview->discountAmount,
            'allocated_extra_cost' => $preview->allocatedExtraCost,
            'net_total_cost' => $preview->netTotalCost,
            'unit_cost_snapshot' => $preview->unitCost,
            'wac_before' => $preview->wacBefore,
            'wac_after' => $preview->wacAfter,
            'value_before' => $preview->valueBefore,
            'value_delta' => $preview->valueDelta,
            'value_after' => $preview->valueAfter,
            'cost_source' => $preview->costSource,
            'approved_by' => $approvedBy,
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => $fingerprint,
        ];
    }

    /**
     * A balance row that does not exist yet, shaped with zero stock. The
     * legacy material columns are a deprecated mirror and are never read.
     */
    private function pendingBalance(Outlet $outlet, RawMaterial $material): OutletIngredient
    {
        return new OutletIngredient([
            'outlet_id' => $outlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => '0',
            'minimum_stock' => '0',
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => false,
        ]);
    }

    private function normalizeMovementType(string $type): string
    {
        $type = strtoupper(trim($type));

        // SALE_OUT is accepted by the service for internal order checkouts;
        // the generic HTTP endpoint still validates against RECORDABLE_TYPES
        // and can never record order movements by hand.
        $allowed = [...StockMovement::RECORDABLE_TYPES, 'SALE_OUT', 'REFUND_RESTOCK'];

        if (! in_array($type, $allowed, true)) {
            throw new InvalidArgumentException(
                "Invalid movement type: '{$type}'. Allowed: ".implode(', ', StockMovement::RECORDABLE_TYPES)
            );
        }

        return $type;
    }

    private function assertMaterialMovable(RawMaterial $material): void
    {
        if (! $material->is_active) {
            throw new InvalidArgumentException(
                "Cannot process stock movement: material '{$material->name}' (SKU: {$material->sku}) is inactive. ".
                'Reactivate the material first if you need to adjust its stock.'
            );
        }
    }

    private function replay(StockMovement $existing, string $fingerprint): StockMovement
    {
        if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        return $existing;
    }

    private function replayRequest(StockMovementRequest $existing, string $fingerprint): StockMovementRequest
    {
        if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        return $existing;
    }

    /**
     * Stable hash of the request payload, so a retry can be told apart from a
     * reuse of the same key with different data.
     */
    private function fingerprint(StockMovementData $data, string $userId, Outlet $outlet): string
    {
        return RequestFingerprint::make([
            'user_id' => $userId,
            'outlet_id' => (int) $outlet->id,
            ...$data->toArray(),
        ]);
    }

    private function logMovementFailure(StockMovementData $data, string $userId, Exception $e): void
    {
        Log::error('Failed to process stock movement', [
            'material_id' => $data->rawMaterialId,
            'user_id' => $userId,
            'type' => $data->movementType,
            'quantity' => $data->quantity,
            'input_qty' => $data->inputQty,
            'reference_id' => $data->referenceId,
            'error' => $e->getMessage(),
        ]);
    }
}
