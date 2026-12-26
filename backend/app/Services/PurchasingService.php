<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\StockMovementRepositoryInterface;
use App\Enums\Role;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InventoryBaselineConflictException;
use App\Exceptions\PurchasingConflictException;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchasingEvent;
use App\Models\RawMaterial;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\Unit;
use App\Models\User;
use App\Support\BcMath;
use App\Support\RequestFingerprint;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Purchasing domain: suppliers, purchase orders and goods receipts
 * (PRD-SR-PUR-001 v1). GR posting writes the existing PURCHASE_IN ledger and
 * follows the canonical lock order:
 * outlets -> purchase_orders -> goods_receipts -> purchase_order_items (id ASC)
 * -> raw_materials (id ASC) -> outlet_ingredients (outlet_id, raw_material_id).
 */
final class PurchasingService
{
    public const EXPORT_LIMIT = 10000;

    public function __construct(
        private readonly StockMovementRepositoryInterface $movements,
        private readonly WacCalculationService $wac,
    ) {}

    // ==========================================
    // SUPPLIERS (GLOBAL MASTER)
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     */
    public function getSuppliers(array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = Supplier::query()->orderBy('name')->orderBy('id');

        $isActive = $filters['is_active'] ?? null;
        if ($isActive !== null && $isActive !== '') {
            $query->where('is_active', filter_var($isActive, FILTER_VALIDATE_BOOLEAN));
        }

        if (! empty($filters['search'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters['search']).'%';
            $query->where(function ($scope) use ($pattern): void {
                $scope->whereRaw("code ILIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("name ILIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("contact_person ILIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        return $query->paginate(max(1, $perPage));
    }

    public function findSupplier(int $id): Supplier
    {
        $supplier = Supplier::query()->with('items.rawMaterial.baseUnit', 'items.purchaseUnit')->find($id);

        if (! $supplier instanceof Supplier) {
            throw (new ModelNotFoundException)->setModel(Supplier::class, [$id]);
        }

        return $supplier;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createSupplier(array $data, User $actor): Supplier
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($data): Supplier {
            $attributes = $this->normalizeSupplier($data);
            $this->assertSupplierCodeUnique($attributes['code']);

            return Supplier::query()->create([
                ...$attributes,
                'version' => 1,
            ])->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateSupplier(int $id, array $data, User $actor): Supplier
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($id, $data): Supplier {
            $supplier = Supplier::query()->whereKey($id)->lockForUpdate()->first();

            if (! $supplier instanceof Supplier) {
                throw (new ModelNotFoundException)->setModel(Supplier::class, [$id]);
            }

            if (isset($data['expected_version']) && (int) $data['expected_version'] !== (int) $supplier->version) {
                throw PurchasingConflictException::versionConflict('supplier', (int) $data['expected_version'], (int) $supplier->version);
            }

            $current = $supplier->only([
                'code', 'name', 'contact_person', 'phone', 'email', 'address', 'npwp',
                'payment_terms_days', 'bank_name', 'bank_account_number', 'bank_account_holder',
                'notes', 'is_active',
            ]);
            $attributes = $this->normalizeSupplier(array_merge($current, $data));
            $this->assertSupplierCodeUnique($attributes['code'], (int) $supplier->id);

            $supplier->update([
                ...$attributes,
                'version' => (int) $supplier->version + 1,
            ]);

            return $supplier->fresh(['items.rawMaterial.baseUnit', 'items.purchaseUnit']);
        });
    }

    public function deactivateSupplier(int $id, User $actor, ?int $expectedVersion = null): Supplier
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($id, $expectedVersion): Supplier {
            $supplier = Supplier::query()->whereKey($id)->lockForUpdate()->first();

            if (! $supplier instanceof Supplier) {
                throw (new ModelNotFoundException)->setModel(Supplier::class, [$id]);
            }

            if ($expectedVersion !== null && $expectedVersion !== (int) $supplier->version) {
                throw PurchasingConflictException::versionConflict('supplier', $expectedVersion, (int) $supplier->version);
            }

            $supplier->update([
                'is_active' => false,
                'version' => (int) $supplier->version + 1,
            ]);

            return $supplier->fresh();
        });
    }

    /**
     * @return EloquentCollection<int, SupplierItem>
     */
    public function getSupplierItems(int $supplierId): EloquentCollection
    {
        $this->findSupplier($supplierId);

        return SupplierItem::query()
            ->where('supplier_id', $supplierId)
            ->with(['rawMaterial.baseUnit', 'purchaseUnit'])
            ->orderBy('raw_material_id')
            ->get();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return EloquentCollection<int, SupplierItem>
     */
    public function replaceSupplierItems(int $supplierId, array $items, User $actor): EloquentCollection
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($supplierId, $items): EloquentCollection {
            $supplier = Supplier::query()->whereKey($supplierId)->lockForUpdate()->first();

            if (! $supplier instanceof Supplier) {
                throw (new ModelNotFoundException)->setModel(Supplier::class, [$supplierId]);
            }

            $seen = [];

            foreach ($items as $index => $item) {
                $materialId = (int) ($item['raw_material_id'] ?? 0);

                if ($materialId <= 0 || in_array($materialId, $seen, true)) {
                    throw ValidationException::withMessages([
                        "items.{$index}.raw_material_id" => ['Each raw material may only appear once.'],
                    ]);
                }
                $seen[] = $materialId;
            }

            $normalized = [];
            foreach ($items as $index => $item) {
                $normalized[] = $this->normalizeSupplierItem($item, $index);
            }

            SupplierItem::query()->where('supplier_id', $supplierId)->delete();

            foreach ($normalized as $row) {
                SupplierItem::query()->create([
                    ...$row,
                    'supplier_id' => $supplierId,
                ]);
            }

            return SupplierItem::query()
                ->where('supplier_id', $supplierId)
                ->with(['rawMaterial.baseUnit', 'purchaseUnit'])
                ->orderBy('raw_material_id')
                ->get();
        });
    }

    // ==========================================
    // PURCHASE ORDERS
    // ==========================================

    /**
     * @param  array<string, mixed>  $filters
     */
    public function getPurchaseOrders(int $outletId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = PurchaseOrder::query()
            ->where('outlet_id', $outletId)
            ->with($this->poRelations());

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['search'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters['search']).'%';
            $query->whereRaw("po_number ILIKE ? ESCAPE '!'", [$pattern]);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('order_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('order_date', '<=', (string) $filters['date_to']);
        }

        return $query->orderByDesc('order_date')->orderByDesc('id')->paginate(max(1, $perPage));
    }

    public function findPurchaseOrder(int $id, int $outletId): PurchaseOrder
    {
        $order = PurchaseOrder::query()
            ->where('outlet_id', $outletId)
            ->whereKey($id)
            ->with($this->poRelations())
            ->first();

        if (! $order instanceof PurchaseOrder) {
            throw (new ModelNotFoundException)->setModel(PurchaseOrder::class, [$id]);
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPurchaseOrder(int $outletId, array $data, User $actor): PurchaseOrder
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($outletId, $data, $actor): PurchaseOrder {
            $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();

            if (! $outlet instanceof Outlet || ! $outlet->is_active) {
                abort(409, 'outlet_inactive');
            }

            $supplierId = (int) ($data['supplier_id'] ?? 0);
            $supplier = Supplier::query()->find($supplierId);
            if (! $supplier instanceof Supplier) {
                throw ValidationException::withMessages(['supplier_id' => ['The selected supplier does not exist.']]);
            }
            if (! $supplier->is_active) {
                throw ValidationException::withMessages(['supplier_id' => ['The selected supplier is inactive.']]);
            }

            $orderDate = $this->dateString($data['order_date'] ?? null, $outlet->timezone);
            $taxTreatment = (string) ($data['tax_treatment'] ?? config('purchasing.default_tax_treatment', PurchaseOrder::TAX_TREATMENT_NON_PKP_CAPITALIZE));
            if (! in_array($taxTreatment, PurchaseOrder::TAX_TREATMENTS, true)) {
                throw ValidationException::withMessages(['tax_treatment' => ['The tax treatment is invalid.']]);
            }
            $taxPercent = $this->moneyLikePercent($data['tax_percent_snapshot'] ?? $data['tax_percent'] ?? config('purchasing.default_tax_percent', '0'));
            if (bccomp($taxPercent, '0', 2) < 0 || bccomp($taxPercent, '100', 2) > 0) {
                throw ValidationException::withMessages(['tax_percent_snapshot' => ['Tax percent must be between 0 and 100.']]);
            }
            $isTaxInclusive = filter_var($data['is_tax_inclusive'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $termsDays = (int) ($data['payment_terms_days_snapshot'] ?? $supplier->payment_terms_days);
            if ($termsDays < 0 || $termsDays > 180) {
                throw ValidationException::withMessages(['payment_terms_days_snapshot' => ['Payment terms must be between 0 and 180 days.']]);
            }

            $itemRows = $this->normalizePurchaseOrderItems($supplierId, $data['items'] ?? [], $taxTreatment, $taxPercent, $isTaxInclusive);
            $totals = $this->sumPoTotals($itemRows);

            $po = PurchaseOrder::query()->create([
                'po_number' => $this->nextNumber('outlet_po_sequences', 'PO', $outlet, $orderDate),
                'outlet_id' => $outletId,
                'supplier_id' => $supplierId,
                'status' => PurchaseOrder::STATUS_DRAFT,
                'order_date' => $orderDate,
                'expected_delivery_date' => isset($data['expected_delivery_date']) && $data['expected_delivery_date'] !== ''
                    ? (string) $data['expected_delivery_date']
                    : null,
                'payment_terms_days_snapshot' => $termsDays,
                'tax_treatment' => $taxTreatment,
                'tax_percent_snapshot' => $taxPercent,
                'is_tax_inclusive' => $isTaxInclusive,
                ...$totals,
                'notes' => $this->nullableText($data['notes'] ?? null),
                'created_by' => $actor->id,
                'version' => 1,
            ]);

            foreach ($itemRows as $row) {
                unset($row['id']);
                PurchaseOrderItem::query()->create([...$row, 'purchase_order_id' => $po->id]);
            }

            $this->recordEvent($outletId, PurchasingEvent::ENTITY_PURCHASE_ORDER, (int) $po->id, PurchasingEvent::EVENT_CREATED, $actor, [
                'po_number' => $po->po_number,
                'item_count' => count($itemRows),
                'grand_total' => $totals['grand_total'],
            ]);

            return $this->findPurchaseOrder((int) $po->id, $outletId);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updatePurchaseOrder(int $id, int $outletId, array $data, int $expectedVersion, User $actor): PurchaseOrder
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($id, $outletId, $data, $expectedVersion, $actor): PurchaseOrder {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
            $probe = PurchaseOrder::query()->where('outlet_id', $outletId)->findOrFail($id);
            $po = PurchaseOrder::query()->whereKey($probe->id)->lockForUpdate()->firstOrFail();

            if ($po->status !== PurchaseOrder::STATUS_DRAFT) {
                throw PurchasingConflictException::invalidStatus('Purchase order', $po->status, 'be edited');
            }
            if ((int) $po->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('purchase order', $expectedVersion, (int) $po->version);
            }

            $taxTreatment = (string) ($data['tax_treatment'] ?? $po->tax_treatment);
            if (! in_array($taxTreatment, PurchaseOrder::TAX_TREATMENTS, true)) {
                throw ValidationException::withMessages(['tax_treatment' => ['The tax treatment is invalid.']]);
            }
            $taxPercent = $this->moneyLikePercent($data['tax_percent_snapshot'] ?? $data['tax_percent'] ?? $po->tax_percent_snapshot);
            $isTaxInclusive = array_key_exists('is_tax_inclusive', $data)
                ? filter_var($data['is_tax_inclusive'], FILTER_VALIDATE_BOOLEAN)
                : (bool) $po->is_tax_inclusive;

            $supplierId = (int) $po->supplier_id;
            $itemRows = $this->normalizePurchaseOrderItems(
                $supplierId,
                $data['items'] ?? null,
                $taxTreatment,
                $taxPercent,
                $isTaxInclusive,
            );

            if ($itemRows === null) {
                $existing = PurchaseOrderItem::query()
                    ->where('purchase_order_id', $po->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                // Recalculate existing rows using current header values.
                $itemRows = [];
                foreach ($existing as $index => $row) {
                    $itemRows[] = $this->calculatePoItemRow([
                        'raw_material_id' => (int) $row->raw_material_id,
                        'purchase_unit_id' => $row->purchase_unit_id,
                        'conversion_factor' => (string) $row->conversion_factor_snapshot,
                        'supplier_sku' => $row->supplier_sku_snapshot,
                        'ordered_input_qty' => (string) $row->ordered_input_qty,
                        'unit_price_gross' => (string) $row->unit_price_gross,
                        'line_discount_total' => (string) $row->line_discount_total,
                        'notes' => $row->notes,
                        'id' => (int) $row->id,
                    ], $supplierId, $index, $taxTreatment, $taxPercent, $isTaxInclusive);
                }
            }

            $existing = PurchaseOrderItem::query()
                ->where('purchase_order_id', $po->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $seenIds = [];
            $seenMaterials = [];

            foreach ($itemRows as $row) {
                $existingId = isset($row['id']) ? (int) $row['id'] : null;
                if ($existingId !== null && ! $existing->has($existingId)) {
                    throw ValidationException::withMessages([
                        'items' => ['One of the purchase order items does not belong to this purchase order.'],
                    ]);
                }
                $item = $existingId !== null ? $existing->get($existingId) : null;
                if (! $item instanceof PurchaseOrderItem) {
                    $item = $existing->firstWhere('raw_material_id', $row['raw_material_id']);
                }
                if (! $item instanceof PurchaseOrderItem) {
                    unset($row['id']);
                    $item = PurchaseOrderItem::query()->create([...$row, 'purchase_order_id' => $po->id]);
                    $existing->put((int) $item->id, $item);
                } else {
                    if (in_array((int) $item->id, $seenIds, true)) {
                        throw ValidationException::withMessages([
                            'items' => ['Each purchase order item may only be updated once.'],
                        ]);
                    }
                    if (bccomp((string) $item->received_input_qty, '0', 4) > 0) {
                        throw ValidationException::withMessages(['items' => ['Received purchase order items cannot be edited.']]);
                    }
                    $item->update([
                        'raw_material_id' => $row['raw_material_id'],
                        'supplier_sku_snapshot' => $row['supplier_sku_snapshot'],
                        'purchase_unit_id' => $row['purchase_unit_id'],
                        'base_unit_id' => $row['base_unit_id'],
                        'conversion_factor_snapshot' => $row['conversion_factor_snapshot'],
                        'ordered_input_qty' => $row['ordered_input_qty'],
                        'ordered_base_qty' => $row['ordered_base_qty'],
                        'unit_price_gross' => $row['unit_price_gross'],
                        'line_discount_total' => $row['line_discount_total'],
                        'line_net_before_tax' => $row['line_net_before_tax'],
                        'line_tax_amount' => $row['line_tax_amount'],
                        'line_total_gross' => $row['line_total_gross'],
                        'line_capitalizable_cost_total' => $row['line_capitalizable_cost_total'],
                        'notes' => $row['notes'],
                    ]);
                }
                if (in_array((int) $item->raw_material_id, $seenMaterials, true)) {
                    throw ValidationException::withMessages([
                        'items' => ['Each raw material may only appear once on a purchase order.'],
                    ]);
                }
                $seenIds[] = (int) $item->id;
                $seenMaterials[] = (int) $item->raw_material_id;
            }

            $unsent = $existing->filter(fn (PurchaseOrderItem $row): bool => ! in_array((int) $row->id, $seenIds, true));
            foreach ($unsent as $removed) {
                if (bccomp((string) $removed->received_input_qty, '0', 4) > 0) {
                    throw ValidationException::withMessages(['items' => ['Received purchase order items cannot be removed.']]);
                }
                $removed->delete();
            }

            $totals = $this->sumPoTotals($itemRows);

            $po->update([
                'order_date' => isset($data['order_date']) ? $this->dateString($data['order_date'], $outletId) : $po->order_date->toDateString(),
                'expected_delivery_date' => array_key_exists('expected_delivery_date', $data)
                    ? $this->nullableText($data['expected_delivery_date'])
                    : $po->expected_delivery_date?->toDateString(),
                'payment_terms_days_snapshot' => array_key_exists('payment_terms_days_snapshot', $data)
                    ? (int) $data['payment_terms_days_snapshot']
                    : (int) $po->payment_terms_days_snapshot,
                'tax_treatment' => $taxTreatment,
                'tax_percent_snapshot' => $taxPercent,
                'is_tax_inclusive' => $isTaxInclusive,
                ...$totals,
                'notes' => array_key_exists('notes', $data) ? $this->nullableText($data['notes']) : $po->notes,
                'version' => (int) $po->version + 1,
            ]);

            $this->recordEvent($outletId, PurchasingEvent::ENTITY_PURCHASE_ORDER, (int) $po->id, PurchasingEvent::EVENT_UPDATED, $actor, [
                'version' => (int) $po->version,
                'item_count' => count($itemRows),
            ]);

            return $this->findPurchaseOrder((int) $po->id, $outletId);
        });
    }

    public function issuePurchaseOrder(int $id, int $outletId, int $expectedVersion, User $actor): PurchaseOrder
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($id, $outletId, $expectedVersion, $actor): PurchaseOrder {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
            $probe = PurchaseOrder::query()->where('outlet_id', $outletId)->findOrFail($id);
            $po = PurchaseOrder::query()->whereKey($probe->id)->lockForUpdate()->firstOrFail();

            if ($po->status !== PurchaseOrder::STATUS_DRAFT) {
                throw PurchasingConflictException::invalidStatus('Purchase order', $po->status, 'be issued');
            }
            if ((int) $po->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('purchase order', $expectedVersion, (int) $po->version);
            }

            $po->update([
                'status' => PurchaseOrder::STATUS_ISSUED,
                'issued_by' => $actor->id,
                'issued_at' => now(),
                'version' => (int) $po->version + 1,
            ]);
            $this->recordEvent($outletId, PurchasingEvent::ENTITY_PURCHASE_ORDER, (int) $po->id, PurchasingEvent::EVENT_ISSUED, $actor, [
                'version' => (int) $po->version,
            ]);

            return $this->findPurchaseOrder((int) $po->id, $outletId);
        });
    }

    public function cancelPurchaseOrder(int $id, int $outletId, int $expectedVersion, string $reason, User $actor): PurchaseOrder
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($id, $outletId, $expectedVersion, $reason, $actor): PurchaseOrder {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
            $probe = PurchaseOrder::query()->where('outlet_id', $outletId)->findOrFail($id);
            $po = PurchaseOrder::query()->whereKey($probe->id)->lockForUpdate()->firstOrFail();

            if ((int) $po->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('purchase order', $expectedVersion, (int) $po->version);
            }
            if (in_array($po->status, PurchaseOrder::TERMINAL_STATUSES, true)) {
                throw PurchasingConflictException::invalidStatus('Purchase order', $po->status, 'be cancelled');
            }

            $receipts = GoodsReceipt::query()->where('purchase_order_id', $po->id);
            if ((clone $receipts)->where('status', GoodsReceipt::STATUS_DRAFT)->exists()) {
                throw PurchasingConflictException::poHasDraftReceipts();
            }
            if ((clone $receipts)->where('status', GoodsReceipt::STATUS_POSTED)->exists()) {
                throw PurchasingConflictException::poHasReceipts('Purchase order already has posted goods receipts.');
            }

            $po->update([
                'status' => PurchaseOrder::STATUS_CANCELLED,
                'cancel_reason' => trim($reason),
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'version' => (int) $po->version + 1,
            ]);
            $this->recordEvent($outletId, PurchasingEvent::ENTITY_PURCHASE_ORDER, (int) $po->id, PurchasingEvent::EVENT_CANCELLED, $actor, [
                'reason' => trim($reason),
                'version' => (int) $po->version,
            ]);

            return $this->findPurchaseOrder((int) $po->id, $outletId);
        });
    }

    public function shortClosePurchaseOrder(int $id, int $outletId, int $expectedVersion, string $reason, User $actor): PurchaseOrder
    {
        $this->assertManager($actor);

        return DB::transaction(function () use ($id, $outletId, $expectedVersion, $reason, $actor): PurchaseOrder {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
            $probe = PurchaseOrder::query()->where('outlet_id', $outletId)->findOrFail($id);
            $po = PurchaseOrder::query()->whereKey($probe->id)->lockForUpdate()->firstOrFail();

            if ((int) $po->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('purchase order', $expectedVersion, (int) $po->version);
            }
            if (! in_array($po->status, [PurchaseOrder::STATUS_ISSUED, PurchaseOrder::STATUS_PARTIALLY_RECEIVED], true)) {
                throw PurchasingConflictException::invalidStatus('Purchase order', $po->status, 'be short-closed');
            }
            if (GoodsReceipt::query()->where('purchase_order_id', $po->id)->where('status', GoodsReceipt::STATUS_DRAFT)->exists()) {
                throw PurchasingConflictException::poHasDraftReceipts();
            }

            $po->update([
                'status' => PurchaseOrder::STATUS_SHORT_CLOSED,
                'close_reason' => trim($reason),
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'version' => (int) $po->version + 1,
            ]);
            $this->recordEvent($outletId, PurchasingEvent::ENTITY_PURCHASE_ORDER, (int) $po->id, PurchasingEvent::EVENT_SHORT_CLOSED, $actor, [
                'reason' => trim($reason),
                'version' => (int) $po->version,
            ]);

            return $this->findPurchaseOrder((int) $po->id, $outletId);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{count:int, headers:list<string>, rows:list<array<string,mixed>>, text_columns:list<string>}
     */
    public function exportPurchaseOrders(int $outletId, array $filters = []): array
    {
        $query = PurchaseOrder::query()
            ->where('outlet_id', $outletId)
            ->with('supplier')
            ->orderByDesc('order_date')
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('order_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('order_date', '<=', (string) $filters['date_to']);
        }

        $count = (int) (clone $query)->count();
        if ($count > self::EXPORT_LIMIT) {
            return ['count' => $count, 'headers' => [], 'rows' => [], 'text_columns' => []];
        }

        $headers = [
            'po_number', 'supplier_code', 'supplier_name', 'status', 'order_date',
            'expected_delivery_date', 'tax_treatment', 'tax_percent', 'is_tax_inclusive',
            'subtotal_gross', 'discount_total', 'dpp_total', 'tax_total', 'grand_total',
            'notes', 'cancel_reason', 'close_reason',
        ];
        $rows = [];
        foreach ($query->get() as $po) {
            $rows[] = [
                'po_number' => $po->po_number,
                'supplier_code' => $po->supplier->code,
                'supplier_name' => $po->supplier->name,
                'status' => $po->status,
                'order_date' => $po->order_date->toDateString(),
                'expected_delivery_date' => $po->expected_delivery_date?->toDateString() ?? '',
                'tax_treatment' => $po->tax_treatment,
                'tax_percent' => (string) $po->tax_percent_snapshot,
                'is_tax_inclusive' => $po->is_tax_inclusive ? 'true' : 'false',
                'subtotal_gross' => (string) $po->subtotal_gross,
                'discount_total' => (string) $po->discount_total,
                'dpp_total' => (string) $po->dpp_total,
                'tax_total' => (string) $po->tax_total,
                'grand_total' => (string) $po->grand_total,
                'notes' => $po->notes ?? '',
                'cancel_reason' => $po->cancel_reason ?? '',
                'close_reason' => $po->close_reason ?? '',
            ];
        }

        return [
            'count' => $count,
            'headers' => $headers,
            'rows' => $rows,
            'text_columns' => ['po_number', 'supplier_code', 'supplier_name', 'status', 'notes', 'cancel_reason', 'close_reason'],
        ];
    }

    // ==========================================
    // GOODS RECEIPTS
    // ==========================================

    /**
     * @return EloquentCollection<int, PurchaseOrder>
     */
    public function getReceivablePos(int $outletId): EloquentCollection
    {
        return PurchaseOrder::query()
            ->where('outlet_id', $outletId)
            ->whereIn('status', PurchaseOrder::ACTIVE_RECEIVABLE_STATUSES)
            ->with($this->poRelations())
            ->orderBy('order_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function getGoodsReceipts(int $outletId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = GoodsReceipt::query()
            ->where('outlet_id', $outletId)
            ->with($this->grRelations());

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['purchase_order_id'])) {
            $query->where('purchase_order_id', (int) $filters['purchase_order_id']);
        }
        if (! empty($filters['search'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $filters['search']).'%';
            $query->whereRaw("gr_number ILIKE ? ESCAPE '!'", [$pattern]);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('received_date', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('received_date', '<=', (string) $filters['date_to']);
        }

        return $query->orderByDesc('received_date')->orderByDesc('id')->paginate(max(1, $perPage));
    }

    public function findGoodsReceipt(int $id, int $outletId): GoodsReceipt
    {
        $receipt = GoodsReceipt::query()
            ->where('outlet_id', $outletId)
            ->whereKey($id)
            ->with($this->grRelations())
            ->first();

        if (! $receipt instanceof GoodsReceipt) {
            throw (new ModelNotFoundException)->setModel(GoodsReceipt::class, [$id]);
        }

        return $receipt;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createGoodsReceipt(int $outletId, array $data, User $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($outletId, $data, $actor): GoodsReceipt {
            $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();

            if (! $outlet instanceof Outlet || ! $outlet->is_active) {
                abort(409, 'outlet_inactive');
            }

            $poId = (int) ($data['purchase_order_id'] ?? 0);
            $po = PurchaseOrder::query()->where('outlet_id', $outletId)->whereKey($poId)->lockForUpdate()->first();
            if (! $po instanceof PurchaseOrder) {
                throw ValidationException::withMessages(['purchase_order_id' => ['The selected purchase order does not exist for this outlet.']]);
            }
            if (! in_array($po->status, PurchaseOrder::ACTIVE_RECEIVABLE_STATUSES, true)) {
                throw PurchasingConflictException::invalidStatus('Purchase order', $po->status, 'receive goods');
            }

            $receivedDate = $this->dateString($data['received_date'] ?? null, $outlet->timezone);
            $poItems = PurchaseOrderItem::query()
                ->where('purchase_order_id', $po->id)
                ->orderBy('id')
                ->get()
                ->keyBy('id');
            $rows = $this->normalizeGrItems($poItems, $data['items'] ?? null);
            if ($rows === null) {
                throw ValidationException::withMessages(['items' => ['A goods receipt needs at least one item.']]);
            }

            $receipt = GoodsReceipt::query()->create([
                'gr_number' => $this->nextNumber('outlet_gr_sequences', 'GR', $outlet, $receivedDate),
                'outlet_id' => $outletId,
                'purchase_order_id' => $po->id,
                'supplier_id' => $po->supplier_id,
                'status' => GoodsReceipt::STATUS_DRAFT,
                'received_date' => $receivedDate,
                'delivery_note_number' => $this->nullableText($data['delivery_note_number'] ?? null),
                'notes' => $this->nullableText($data['notes'] ?? null),
                'created_by' => $actor->id,
                'version' => 1,
            ]);

            foreach ($rows as $row) {
                GoodsReceiptItem::query()->create([...$row, 'goods_receipt_id' => $receipt->id]);
            }

            $this->recordEvent($outletId, PurchasingEvent::ENTITY_GOODS_RECEIPT, (int) $receipt->id, PurchasingEvent::EVENT_CREATED, $actor, [
                'gr_number' => $receipt->gr_number,
                'purchase_order_id' => (int) $po->id,
                'item_count' => count($rows),
            ]);

            return $this->findGoodsReceipt((int) $receipt->id, $outletId);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateGoodsReceipt(int $id, int $outletId, array $data, int $expectedVersion, User $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($id, $outletId, $data, $expectedVersion, $actor): GoodsReceipt {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
            $probe = GoodsReceipt::query()->where('outlet_id', $outletId)->findOrFail($id);
            $po = PurchaseOrder::query()->whereKey($probe->purchase_order_id)->lockForUpdate()->firstOrFail();
            $receipt = GoodsReceipt::query()->whereKey($probe->id)->lockForUpdate()->firstOrFail();

            if ($receipt->status !== GoodsReceipt::STATUS_DRAFT) {
                throw PurchasingConflictException::invalidStatus('Goods receipt', $receipt->status, 'be edited');
            }
            if ((int) $receipt->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('goods receipt', $expectedVersion, (int) $receipt->version);
            }

            $poItems = PurchaseOrderItem::query()
                ->where('purchase_order_id', $po->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $existing = GoodsReceiptItem::query()
                ->where('goods_receipt_id', $receipt->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $rows = $this->normalizeGrItems($poItems, $data['items'] ?? null);
            $receivedKeys = [];

            foreach ($rows ?? [] as $row) {
                $match = $existing->firstWhere('purchase_order_item_id', $row['purchase_order_item_id']);
                if ($match instanceof GoodsReceiptItem) {
                    $match->update([
                        'received_input_qty' => $row['received_input_qty'],
                        'received_base_qty' => $row['received_base_qty'],
                        'rejected_input_qty' => $row['rejected_input_qty'],
                        'reject_reason' => $row['reject_reason'],
                        'reject_notes' => $row['reject_notes'],
                    ]);
                    $receivedKeys[] = (int) $match->purchase_order_item_id;
                } else {
                    GoodsReceiptItem::query()->create([...$row, 'goods_receipt_id' => $receipt->id]);
                    $receivedKeys[] = (int) $row['purchase_order_item_id'];
                }
            }

            if ($rows !== null) {
                foreach ($existing as $row) {
                    if (! in_array((int) $row->purchase_order_item_id, $receivedKeys, true)) {
                        $row->update([
                            'received_input_qty' => '0',
                            'received_base_qty' => '0',
                            'rejected_input_qty' => '0',
                            'reject_reason' => null,
                            'reject_notes' => null,
                        ]);
                    }
                }
            }

            $receipt->update([
                'received_date' => isset($data['received_date'])
                    ? $this->dateString($data['received_date'], $outletId)
                    : $receipt->received_date->toDateString(),
                'delivery_note_number' => array_key_exists('delivery_note_number', $data)
                    ? $this->nullableText($data['delivery_note_number'])
                    : $receipt->delivery_note_number,
                'notes' => array_key_exists('notes', $data) ? $this->nullableText($data['notes']) : $receipt->notes,
                'version' => (int) $receipt->version + 1,
            ]);

            $this->recordEvent($outletId, PurchasingEvent::ENTITY_GOODS_RECEIPT, (int) $receipt->id, PurchasingEvent::EVENT_UPDATED, $actor, [
                'version' => (int) $receipt->version,
                'item_count' => GoodsReceiptItem::query()->where('goods_receipt_id', $receipt->id)->where(function ($q): void {
                    $q->where('received_input_qty', '>', 0)->orWhere('rejected_input_qty', '>', 0);
                })->count(),
            ]);

            return $this->findGoodsReceipt((int) $receipt->id, $outletId);
        });
    }

    /**
     * @return array{receipt:GoodsReceipt, replayed:bool}
     */
    public function postGoodsReceipt(int $id, int $outletId, int $expectedVersion, string $idempotencyKey, User $actor): array
    {
        $fingerprint = RequestFingerprint::make([
            'goods_receipt_id' => $id,
            'action' => 'post',
            'version' => $expectedVersion,
            'actor_id' => $actor->id,
        ]);

        return DB::transaction(function () use ($id, $outletId, $expectedVersion, $idempotencyKey, $actor, $fingerprint): array {
            $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();

            if (! $outlet instanceof Outlet || ! $outlet->is_active) {
                abort(409, 'outlet_inactive');
            }

            $probe = GoodsReceipt::query()->where('outlet_id', $outletId)->whereKey($id)->first();
            if (! $probe instanceof GoodsReceipt) {
                throw (new ModelNotFoundException)->setModel(GoodsReceipt::class, [$id]);
            }

            $po = PurchaseOrder::query()->whereKey($probe->purchase_order_id)->lockForUpdate()->firstOrFail();
            $receipt = GoodsReceipt::query()->whereKey($probe->id)->lockForUpdate()->firstOrFail();

            $replay = $this->findPostedReplay((int) $receipt->id, $idempotencyKey, $fingerprint);
            if ($replay !== null) {
                return ['receipt' => $this->findGoodsReceipt((int) $receipt->id, $outletId), 'replayed' => true];
            }

            if ($receipt->status === GoodsReceipt::STATUS_POSTED) {
                $existing = PurchasingEvent::query()
                    ->where('entity_type', PurchasingEvent::ENTITY_GOODS_RECEIPT)
                    ->where('entity_id', $receipt->id)
                    ->where('event_type', PurchasingEvent::EVENT_POSTED)
                    ->latest('id')
                    ->first();
                if ($existing !== null && (($existing->payload['idempotency_key'] ?? null) === $idempotencyKey)) {
                    throw IdempotencyConflictException::keyReused();
                }
                throw PurchasingConflictException::invalidStatus('Goods receipt', $receipt->status, 'be posted again');
            }
            if ($receipt->status !== GoodsReceipt::STATUS_DRAFT) {
                throw PurchasingConflictException::invalidStatus('Goods receipt', $receipt->status, 'be posted');
            }
            if ((int) $receipt->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('goods receipt', $expectedVersion, (int) $receipt->version);
            }
            if (! in_array($po->status, PurchaseOrder::ACTIVE_RECEIVABLE_STATUSES, true)) {
                throw PurchasingConflictException::invalidStatus('Purchase order', $po->status, 'receive goods');
            }

            $poItems = PurchaseOrderItem::query()
                ->where('purchase_order_id', $po->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $items = GoodsReceiptItem::query()
                ->where('goods_receipt_id', $receipt->id)
                ->orderBy('purchase_order_item_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => ['A goods receipt needs at least one item.']]);
            }

            $positive = false;
            $toPost = [];
            $overReceive = [];

            foreach ($items as $item) {
                $received = $this->roundQty((string) $item->received_input_qty);
                $rejected = $this->roundQty((string) $item->rejected_input_qty);

                if (bccomp($received, '0', 4) < 0 || bccomp($rejected, '0', 4) < 0) {
                    throw ValidationException::withMessages(['items' => ['Received and rejected quantities cannot be negative.']]);
                }
                if (bccomp($received, '0', 4) === 0 && bccomp($rejected, '0', 4) === 0) {
                    continue;
                }
                $positive = true;

                if (bccomp($rejected, '0', 4) > 0 && ($item->reject_reason === null || $item->reject_reason === '')) {
                    throw ValidationException::withMessages(['items' => ['Rejected quantity requires a reject_reason.']]);
                }

                $poItem = $poItems->get((int) $item->purchase_order_item_id);
                if (! $poItem instanceof PurchaseOrderItem) {
                    throw (new ModelNotFoundException)->setModel(PurchaseOrderItem::class, [(int) $item->purchase_order_item_id]);
                }
                $remaining = BcMath::round(bcsub((string) $poItem->ordered_input_qty, (string) $poItem->received_input_qty, 8), 4);

                if (bccomp($received, $remaining, 4) > 0) {
                    $material = RawMaterial::withTrashed()->find($item->raw_material_id);
                    $overReceive[] = [
                        'purchase_order_item_id' => (int) $poItem->id,
                        'raw_material_id' => (int) $item->raw_material_id,
                        'sku' => $material instanceof RawMaterial ? (string) $material->sku : '',
                        'remaining' => $remaining,
                        'requested' => $received,
                    ];
                }

                $toPost[] = [$item, $poItem, $received, $rejected];
            }

            if ($overReceive !== []) {
                throw PurchasingConflictException::goodsReceiptExceedsPo($overReceive);
            }
            if (! $positive) {
                throw ValidationException::withMessages(['items' => ['At least one item must contain received_input_qty or rejected_input_qty greater than zero.']]);
            }

            $materialIds = collect($toPost)->map(fn (array $row): int => (int) $row[0]->raw_material_id)->unique()->sort()->values()->all();
            $materials = RawMaterial::withTrashed()
                ->whereIn('id', $materialIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $balances = $this->lockBalances($outletId, $materialIds, $materials);

            $baselineConflicts = [];
            foreach ($toPost as [$item, $poItem, $received]) {
                if (bccomp($received, '0', 4) <= 0) {
                    continue;
                }
                $material = $materials->get((int) $item->raw_material_id);
                $balance = $balances->get((int) $item->raw_material_id);
                if (! $material instanceof RawMaterial) {
                    throw (new ModelNotFoundException)->setModel(RawMaterial::class, [(int) $item->raw_material_id]);
                }
                if (! $balance instanceof OutletIngredient) {
                    continue;
                }
                $stock = BcMath::round((string) $balance->stock_qty);
                $wac = BcMath::round((string) $balance->wac_unit_cost);
                if (bccomp($stock, '0', 4) > 0 && ((bool) $balance->needs_cost_baseline || bccomp($wac, '0', 8) <= 0)) {
                    $baselineConflicts[] = [
                        'outlet_id' => $outletId,
                        'raw_material_id' => (int) $material->id,
                        'sku' => (string) $material->sku,
                        'stock_qty' => $stock,
                    ];
                }
            }

            if ($baselineConflicts !== []) {
                $first = $baselineConflicts[0];
                throw InventoryBaselineConflictException::targetNeedsCostBaseline($first);
            }

            foreach ($toPost as [$item, $poItem, $received, $rejected]) {
                $material = $materials->get((int) $item->raw_material_id);
                if (! $material instanceof RawMaterial) {
                    throw (new ModelNotFoundException)->setModel(RawMaterial::class, [(int) $item->raw_material_id]);
                }
                $factor = (string) $item->conversion_factor_snapshot;
                $receivedBase = BcMath::round(bcmul($received, $factor, BcMath::SCALE), 4);
                $affectedPoItem = $poItem;

                if (bccomp($received, '0', 4) > 0) {
                    $balance = $balances->get((int) $item->raw_material_id);
                    if (! $balance instanceof OutletIngredient) {
                        $balance = OutletIngredient::query()->create([
                            'outlet_id' => $outletId,
                            'raw_material_id' => $material->id,
                            'stock_qty' => '0',
                            'minimum_stock' => '0',
                            'wac_unit_cost' => '0',
                            'inventory_value' => '0',
                            'needs_cost_baseline' => false,
                        ]);
                        $balances->put((int) $item->raw_material_id, $balance);
                    }

                    $newReceived = BcMath::round(bcadd((string) $poItem->received_input_qty, $received, 8), 4);
                    $isClosing = bccomp($newReceived, (string) $poItem->ordered_input_qty, 4) === 0;
                    $totalCapitalizable = (string) $poItem->line_capitalizable_cost_total;
                    $postedTotal = (string) $poItem->posted_inventory_cost_total;

                    if ($isClosing) {
                        $grCost = BcMath::round(bcsub($totalCapitalizable, $postedTotal, 8), 2);
                    } else {
                        $grCost = BcMath::round(
                            bcdiv(bcmul($totalCapitalizable, $received, 8), (string) $poItem->ordered_input_qty, 8),
                            2
                        );
                    }
                    if (bccomp($grCost, '0', 2) < 0) {
                        $grCost = '0.00';
                    }
                    if (bccomp($grCost, '0', 2) === 0 && bccomp($receivedBase, '0', 4) > 0) {
                        // A purchase item must carry a positive cost; guard the ledger contract.
                        throw ValidationException::withMessages(['items' => ['Received purchase cost rounds to zero; review PO pricing or quantity.']]);
                    }

                    $unitCostBase = BcMath::round(bcdiv($grCost, $receivedBase, BcMath::SCALE), 6);
                    $result = $this->wac->calculate(
                        (string) $balance->stock_qty,
                        (string) $balance->inventory_value,
                        (string) $balance->wac_unit_cost,
                        $receivedBase,
                        $grCost,
                        'in',
                    );
                    $stockBefore = BcMath::round((string) $balance->stock_qty);
                    $valueBefore = BcMath::round((string) $balance->inventory_value);
                    $wacBefore = BcMath::round((string) $balance->wac_unit_cost);
                    $valueDelta = BcMath::round(bcsub($result->inventoryValue, $valueBefore, 8), 4);

                    $movement = $this->movements->create([
                        'raw_material_id' => $material->id,
                        'user_id' => $actor->id,
                        'outlet_id' => $outletId,
                        'movement_type' => 'PURCHASE_IN',
                        'quantity' => $receivedBase,
                        'qty_delta' => $receivedBase,
                        'balance_before' => $stockBefore,
                        'balance_after' => $result->stockQty,
                        'reason' => "Goods receipt {$receipt->gr_number} ({$po->po_number})",
                        'reference_id' => "goods_receipt:{$receipt->id}",
                        'input_unit_id' => $item->purchase_unit_id ?? $item->base_unit_id,
                        'input_qty' => $received,
                        'cost_input_mode' => 'total',
                        'gross_total_cost' => $grCost,
                        'discount_amount' => '0.00',
                        'allocated_extra_cost' => '0.00',
                        'net_total_cost' => $grCost,
                        'unit_cost_snapshot' => BcMath::round($unitCostBase, 4),
                        'wac_before' => $wacBefore,
                        'wac_after' => $result->wacUnitCost,
                        'value_before' => $valueBefore,
                        'value_delta' => $valueDelta,
                        'value_after' => $result->inventoryValue,
                        'cost_source' => 'purchase',
                        'reference_movement_id' => null,
                        'approved_by' => null,
                        'idempotency_key' => "goods_receipt:{$receipt->id}:item:{$item->id}",
                        'request_fingerprint' => RequestFingerprint::make([
                            'goods_receipt_id' => (int) $receipt->id,
                            'goods_receipt_item_id' => (int) $item->id,
                            'qty' => $receivedBase,
                            'cost' => $grCost,
                        ]),
                    ]);

                    $balance->update([
                        'stock_qty' => $result->stockQty,
                        'wac_unit_cost' => $result->wacUnitCost,
                        'inventory_value' => $result->inventoryValue,
                        'needs_cost_baseline' => false,
                    ]);
                    $material->current_stock = $result->stockQty;
                    $material->save();

                    $newReceivedBase = BcMath::round(bcadd((string) $poItem->received_base_qty, $receivedBase, 8), 4);
                    $affectedPoItem->update([
                        'received_input_qty' => $newReceived,
                        'received_base_qty' => $newReceivedBase,
                        'posted_inventory_cost_total' => BcMath::round(bcadd($postedTotal, $grCost, 8), 2),
                    ]);

                    $item->update([
                        'received_input_qty' => $received,
                        'received_base_qty' => $receivedBase,
                        'rejected_input_qty' => $rejected,
                        'capitalized_line_cost' => $grCost,
                        'unit_cost_base_snapshot' => $unitCostBase,
                        'stock_movement_id' => $movement->id,
                    ]);
                } elseif (bccomp($rejected, '0', 4) > 0) {
                    $item->update([
                        'received_input_qty' => $received,
                        'received_base_qty' => $receivedBase,
                        'rejected_input_qty' => $rejected,
                    ]);
                }

                $poItem->rejected_input_qty = BcMath::round(
                    bcadd((string) $poItem->rejected_input_qty, $rejected, 8),
                    4
                );
                $poItem->save();
            }

            $freshPoItems = PurchaseOrderItem::query()->where('purchase_order_id', $po->id)->get();
            $anyReceived = $freshPoItems->contains(fn (PurchaseOrderItem $row): bool => bccomp((string) $row->received_input_qty, '0', 4) > 0);
            $allReceived = $freshPoItems->every(fn (PurchaseOrderItem $row): bool => bccomp((string) $row->received_input_qty, (string) $row->ordered_input_qty, 4) >= 0);
            if ($anyReceived) {
                $po->update([
                    'status' => $allReceived ? PurchaseOrder::STATUS_RECEIVED : PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
                    'version' => (int) $po->version + 1,
                ]);
            }

            $receipt->update([
                'status' => GoodsReceipt::STATUS_POSTED,
                'posted_by' => $actor->id,
                'posted_at' => now(),
                'version' => (int) $receipt->version + 1,
            ]);

            $sumBase = '0';
            $sumRejected = '0';
            foreach ($toPost as [$item, $poItem, $received, $rejected]) {
                $sumBase = bcadd($sumBase, bcmul($received, (string) $item->conversion_factor_snapshot, 8), 8);
                $sumRejected = bcadd($sumRejected, $rejected, 8);
            }

            $this->recordEvent($outletId, PurchasingEvent::ENTITY_GOODS_RECEIPT, (int) $receipt->id, PurchasingEvent::EVENT_POSTED, $actor, [
                'version' => (int) $receipt->version,
                'item_count' => count($toPost),
                'received_base_qty' => BcMath::round($sumBase, 4),
                'rejected_input_qty' => BcMath::round($sumRejected, 4),
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
            ]);

            return ['receipt' => $this->findGoodsReceipt((int) $receipt->id, $outletId), 'replayed' => false];
        });
    }

    public function cancelGoodsReceipt(int $id, int $outletId, int $expectedVersion, string $reason, User $actor): GoodsReceipt
    {
        return DB::transaction(function () use ($id, $outletId, $expectedVersion, $reason, $actor): GoodsReceipt {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->first();
            $probe = GoodsReceipt::query()->where('outlet_id', $outletId)->findOrFail($id);
            PurchaseOrder::query()->whereKey($probe->purchase_order_id)->lockForUpdate()->firstOrFail();
            $receipt = GoodsReceipt::query()->whereKey($probe->id)->lockForUpdate()->firstOrFail();

            if ($receipt->status !== GoodsReceipt::STATUS_DRAFT) {
                throw PurchasingConflictException::invalidStatus('Goods receipt', $receipt->status, 'be cancelled');
            }
            if ((int) $receipt->version !== $expectedVersion) {
                throw PurchasingConflictException::versionConflict('goods receipt', $expectedVersion, (int) $receipt->version);
            }

            $receipt->update([
                'status' => GoodsReceipt::STATUS_CANCELLED,
                'cancel_reason' => trim($reason),
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'version' => (int) $receipt->version + 1,
            ]);
            $this->recordEvent($outletId, PurchasingEvent::ENTITY_GOODS_RECEIPT, (int) $receipt->id, PurchasingEvent::EVENT_CANCELLED, $actor, [
                'reason' => trim($reason),
                'version' => (int) $receipt->version,
            ]);

            return $this->findGoodsReceipt((int) $receipt->id, $outletId);
        });
    }

    // ==========================================
    // HELPERS
    // ==========================================

    private function assertManager(User $actor): void
    {
        if (! in_array($actor->role, [Role::Admin, Role::Manager], true)) {
            throw new AccessDeniedHttpException('Only admin or manager may manage purchasing documents.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeSupplier(array $data): array
    {
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        $name = trim((string) ($data['name'] ?? ''));
        if ($code === '' || ! preg_match('/^[A-Z0-9][A-Z0-9_-]{0,39}$/', $code)) {
            throw ValidationException::withMessages(['code' => ['Supplier code is required (max 40, letters/numbers/dash/underscore).']]);
        }
        if ($name === '' || mb_strlen($name) > 150) {
            throw ValidationException::withMessages(['name' => ['Supplier name is required (max 150 characters).']]);
        }
        $terms = (int) ($data['payment_terms_days'] ?? 0);
        if ($terms < 0 || $terms > 180) {
            throw ValidationException::withMessages(['payment_terms_days' => ['Payment terms must be between 0 and 180 days.']]);
        }

        return [
            'code' => $code,
            'name' => $name,
            'contact_person' => $this->nullableText($data['contact_person'] ?? null),
            'phone' => $this->nullableText($data['phone'] ?? null),
            'email' => $this->nullableText($data['email'] ?? null),
            'address' => $this->nullableText($data['address'] ?? null),
            'npwp' => $this->nullableText($data['npwp'] ?? null),
            'payment_terms_days' => $terms,
            'bank_name' => $this->nullableText($data['bank_name'] ?? null),
            'bank_account_number' => $this->nullableText($data['bank_account_number'] ?? null),
            'bank_account_holder' => $this->nullableText($data['bank_account_holder'] ?? null),
            'notes' => $this->nullableText($data['notes'] ?? null),
            'is_active' => filter_var($data['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private function assertSupplierCodeUnique(string $code, ?int $ignoreId = null): void
    {
        $query = Supplier::query()->where('code', $code);
        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['code' => ['This supplier code is already used.']]);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function normalizeSupplierItem(array $item, int $index): array
    {
        $materialId = (int) ($item['raw_material_id'] ?? 0);
        $material = RawMaterial::withTrashed()->find($materialId);
        if (! $material instanceof RawMaterial) {
            throw ValidationException::withMessages(["items.{$index}.raw_material_id" => ['The selected raw material does not exist.']]);
        }
        if ($material->trashed()) {
            throw ValidationException::withMessages(["items.{$index}.raw_material_id" => ['The selected raw material has been deleted.']]);
        }
        $unitValue = $item['purchase_unit_id'] ?? null;
        $unitId = $unitValue !== null && $unitValue !== '' ? (int) $unitValue : null;
        if ($unitId !== null && ! Unit::query()->whereKey($unitId)->exists()) {
            throw ValidationException::withMessages(["items.{$index}.purchase_unit_id" => ['The selected purchase unit does not exist.']]);
        }
        $factor = $this->roundFactor((string) ($item['conversion_factor'] ?? '1'));
        if (bccomp($factor, '0', 6) <= 0) {
            throw ValidationException::withMessages(["items.{$index}.conversion_factor" => ['Conversion factor must be greater than zero.']]);
        }
        $price = BcMath::round((string) ($item['last_unit_price'] ?? '0'), 2);
        if (bccomp($price, '0', 2) < 0) {
            throw ValidationException::withMessages(["items.{$index}.last_unit_price" => ['Last unit price cannot be negative.']]);
        }
        $minOrderValue = $item['min_order_qty'] ?? null;
        $minOrder = $minOrderValue !== null && $minOrderValue !== ''
            ? $this->roundQty((string) $minOrderValue)
            : null;
        if ($minOrder !== null && bccomp($minOrder, '0', 4) <= 0) {
            throw ValidationException::withMessages(["items.{$index}.min_order_qty" => ['Minimum order quantity must be greater than zero.']]);
        }

        return [
            'raw_material_id' => $materialId,
            'supplier_sku' => $this->nullableText($item['supplier_sku'] ?? null),
            'purchase_unit_id' => $unitId,
            'conversion_factor' => $factor,
            'last_unit_price' => $price,
            'min_order_qty' => $minOrder,
            'is_active' => filter_var($item['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @param  array<int, mixed>|null  $items
     * @return list<array<string, mixed>>|null
     */
    private function normalizePurchaseOrderItems(
        int $supplierId,
        ?array $items,
        string $taxTreatment,
        string $taxPercent,
        bool $isTaxInclusive,
    ): ?array {
        if ($items === null) {
            return null;
        }
        if ($items === []) {
            throw ValidationException::withMessages(['items' => ['A purchase order needs at least one item.']]);
        }

        $seen = [];
        $rows = [];
        foreach (array_values($items) as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(["items.{$index}" => ['Each item must be an object.']]);
            }
            $materialId = (int) ($row['raw_material_id'] ?? 0);
            if ($materialId <= 0 || in_array($materialId, $seen, true)) {
                throw ValidationException::withMessages(["items.{$index}.raw_material_id" => ['Raw material is required and may only appear once.']]);
            }
            $seen[] = $materialId;
            $rows[] = $this->calculatePoItemRow($row, $supplierId, $index, $taxTreatment, $taxPercent, $isTaxInclusive);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function calculatePoItemRow(
        array $row,
        int $supplierId,
        int $index,
        string $taxTreatment,
        string $taxPercent,
        bool $isTaxInclusive,
    ): array {
        $materialId = (int) ($row['raw_material_id'] ?? 0);
        $material = RawMaterial::withTrashed()->find($materialId);
        if (! $material instanceof RawMaterial || $material->trashed()) {
            throw ValidationException::withMessages(["items.{$index}.raw_material_id" => ['The selected raw material is invalid or deleted.']]);
        }

        $supplierItem = SupplierItem::query()
            ->where('supplier_id', $supplierId)
            ->where('raw_material_id', $materialId)
            ->where('is_active', true)
            ->first();

        $purchaseUnitId = array_key_exists('purchase_unit_id', $row) && $row['purchase_unit_id'] !== null && $row['purchase_unit_id'] !== ''
            ? (int) $row['purchase_unit_id']
            : ($supplierItem?->purchase_unit_id);
        if ($purchaseUnitId !== null && ! Unit::query()->whereKey($purchaseUnitId)->exists()) {
            throw ValidationException::withMessages(["items.{$index}.purchase_unit_id" => ['The selected purchase unit does not exist.']]);
        }

        $factorSource = array_key_exists('conversion_factor', $row) && $row['conversion_factor'] !== null && $row['conversion_factor'] !== ''
            ? (string) $row['conversion_factor']
            : ($supplierItem !== null ? (string) $supplierItem->conversion_factor : '1');
        $factor = $this->roundFactor($factorSource);
        if (bccomp($factor, '0', 6) <= 0) {
            throw ValidationException::withMessages(["items.{$index}.conversion_factor" => ['Conversion factor must be greater than zero.']]);
        }

        $orderedInput = $this->roundQty((string) ($row['ordered_input_qty'] ?? '0'));
        if (bccomp($orderedInput, '0', 4) <= 0) {
            throw ValidationException::withMessages(["items.{$index}.ordered_input_qty" => ['Ordered quantity must be greater than zero.']]);
        }
        $unitPrice = BcMath::round((string) ($row['unit_price_gross'] ?? '0'), 2);
        if (bccomp($unitPrice, '0', 2) <= 0) {
            throw ValidationException::withMessages(["items.{$index}.unit_price_gross" => ['Unit price must be greater than zero.']]);
        }

        $orderedBase = BcMath::round(bcmul($orderedInput, $factor, BcMath::SCALE), 4);
        if (bccomp($orderedBase, '0', 4) <= 0) {
            throw ValidationException::withMessages(["items.{$index}.ordered_input_qty" => ['Ordered base quantity must be greater than zero.']]);
        }

        $line = $this->calculateDocumentLine(
            $orderedInput,
            $unitPrice,
            (string) ($row['line_discount_total'] ?? '0'),
            $taxPercent,
            $isTaxInclusive,
            $taxTreatment,
        );

        $result = [
            'raw_material_id' => $materialId,
            'supplier_sku_snapshot' => $supplierItem?->supplier_sku !== null ? (string) $supplierItem->supplier_sku : null,
            'purchase_unit_id' => $purchaseUnitId,
            'base_unit_id' => $material->base_unit_id !== null ? (int) $material->base_unit_id : null,
            'conversion_factor_snapshot' => $factor,
            'ordered_input_qty' => $orderedInput,
            'ordered_base_qty' => $orderedBase,
            'unit_price_gross' => $unitPrice,
            'line_discount_total' => $line['discount'],
            'line_net_before_tax' => $line['dpp'],
            'line_tax_amount' => $line['tax'],
            'line_total_gross' => $line['total_gross'],
            'line_capitalizable_cost_total' => $line['capitalizable'],
            'notes' => $this->nullableText($row['notes'] ?? null),
        ];

        if (isset($row['id'])) {
            $result['id'] = (int) $row['id'];
        }

        return $result;
    }

    /**
     * PRD-SR-PUR-001 7.1 line calculation with bcmath.
     *
     * @return array{discount:string, dpp:string, tax:string, total_gross:string, capitalizable:string}
     */
    public function calculateDocumentLine(
        string $inputQty,
        string $unitPriceGross,
        string $discount,
        string $taxPercent,
        bool $isTaxInclusive,
        string $taxTreatment,
    ): array {
        $qty = $this->roundQty($inputQty);
        $price = BcMath::round($unitPriceGross, 2);
        $lineGross = BcMath::round(bcmul($qty, $price, BcMath::SCALE), 2);
        $lineDiscount = BcMath::round($discount, 2);
        if (bccomp($lineDiscount, '0', 2) < 0 || bccomp($lineDiscount, $lineGross, 2) > 0) {
            throw ValidationException::withMessages(['line_discount_total' => ['Line discount must be between zero and the line gross amount.']]);
        }
        $netAfterDiscount = BcMath::round(bcsub($lineGross, $lineDiscount, 8), 2);
        $rate = $this->moneyLikePercent($taxPercent);

        if (! $isTaxInclusive) {
            $dpp = $netAfterDiscount;
            $tax = BcMath::round(bcdiv(bcmul($dpp, $rate, 8), '100', 8), 2);
            $totalGross = BcMath::round(bcadd($dpp, $tax, 8), 2);
        } else {
            $totalGross = $netAfterDiscount;
            $divisor = bcadd('1', bcdiv($rate, '100', 8), 8);
            $dpp = bccomp($divisor, '0', 8) > 0
                ? BcMath::round(bcdiv($totalGross, $divisor, 8), 2)
                : $totalGross;
            $tax = BcMath::round(bcsub($totalGross, $dpp, 8), 2);
        }

        $capitalizable = $taxTreatment === PurchaseOrder::TAX_TREATMENT_PKP_EXCLUDE ? $dpp : $totalGross;

        return [
            'discount' => $lineDiscount,
            'dpp' => $dpp,
            'tax' => $tax,
            'total_gross' => $totalGross,
            'capitalizable' => $capitalizable,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{subtotal_gross:string, discount_total:string, dpp_total:string, tax_total:string, grand_total:string}
     */
    private function sumPoTotals(array $rows): array
    {
        $subtotal = '0';
        $discount = '0';
        $dpp = '0';
        $tax = '0';
        $total = '0';
        foreach ($rows as $row) {
            $gross = BcMath::round(bcmul((string) $row['ordered_input_qty'], (string) $row['unit_price_gross'], 8), 2);
            $subtotal = bcadd($subtotal, $gross, 8);
            $discount = bcadd($discount, (string) $row['line_discount_total'], 8);
            $dpp = bcadd($dpp, (string) $row['line_net_before_tax'], 8);
            $tax = bcadd($tax, (string) $row['line_tax_amount'], 8);
            $total = bcadd($total, (string) $row['line_total_gross'], 8);
        }

        return [
            'subtotal_gross' => BcMath::round($subtotal, 2),
            'discount_total' => BcMath::round($discount, 2),
            'dpp_total' => BcMath::round($dpp, 2),
            'tax_total' => BcMath::round($tax, 2),
            'grand_total' => BcMath::round($total, 2),
        ];
    }

    /**
     * @param  EloquentCollection<int, PurchaseOrderItem>  $poItems
     * @param  array<int, mixed>|null  $items
     * @return list<array<string, mixed>>|null
     */
    private function normalizeGrItems(EloquentCollection $poItems, ?array $items): ?array
    {
        if ($items === null) {
            return null;
        }
        if ($items === []) {
            throw ValidationException::withMessages(['items' => ['A goods receipt needs at least one item.']]);
        }

        $seen = [];
        $rows = [];
        foreach (array_values($items) as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(["items.{$index}" => ['Each item must be an object.']]);
            }
            $poItem = null;
            if (! empty($row['purchase_order_item_id'])) {
                $poItem = $poItems->get((int) $row['purchase_order_item_id']);
            } elseif (! empty($row['raw_material_id'])) {
                $poItem = $poItems->firstWhere('raw_material_id', (int) $row['raw_material_id']);
            }
            if (! $poItem instanceof PurchaseOrderItem) {
                throw ValidationException::withMessages(["items.{$index}.purchase_order_item_id" => ['The selected purchase order item is invalid.']]);
            }
            if (in_array((int) $poItem->id, $seen, true)) {
                throw ValidationException::withMessages(["items.{$index}.purchase_order_item_id" => ['Each purchase order item may only appear once.']]);
            }
            $seen[] = (int) $poItem->id;

            $received = $this->roundQty((string) ($row['received_input_qty'] ?? '0'));
            $rejected = $this->roundQty((string) ($row['rejected_input_qty'] ?? '0'));
            if (bccomp($received, '0', 4) < 0 || bccomp($rejected, '0', 4) < 0) {
                throw ValidationException::withMessages(["items.{$index}" => ['Quantities cannot be negative.']]);
            }
            $rejectReason = $this->nullableText($row['reject_reason'] ?? null);
            if ($rejectReason !== null && ! in_array($rejectReason, GoodsReceiptItem::REJECT_REASONS, true)) {
                throw ValidationException::withMessages(["items.{$index}.reject_reason" => ['The reject reason is invalid.']]);
            }
            if (bccomp($rejected, '0', 4) > 0 && $rejectReason === null) {
                throw ValidationException::withMessages(["items.{$index}.reject_reason" => ['A reject reason is required when rejected quantity is greater than zero.']]);
            }
            $factor = (string) $poItem->conversion_factor_snapshot;

            $rows[] = [
                'purchase_order_item_id' => (int) $poItem->id,
                'raw_material_id' => (int) $poItem->raw_material_id,
                'purchase_unit_id' => $poItem->purchase_unit_id,
                'base_unit_id' => $poItem->base_unit_id,
                'conversion_factor_snapshot' => $factor,
                'received_input_qty' => $received,
                'received_base_qty' => BcMath::round(bcmul($received, $factor, BcMath::SCALE), 4),
                'rejected_input_qty' => $rejected,
                'reject_reason' => $rejectReason,
                'reject_notes' => $this->nullableText($row['reject_notes'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * @param  EloquentCollection<int, RawMaterial>  $materials
     * @return EloquentCollection<int, OutletIngredient>
     */
    private function lockBalances(int $outletId, array $materialIds, EloquentCollection $materials): EloquentCollection
    {
        $balances = OutletIngredient::query()
            ->where('outlet_id', $outletId)
            ->whereIn('raw_material_id', $materialIds)
            ->orderBy('raw_material_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('raw_material_id');

        foreach ($materialIds as $materialId) {
            if (! $balances->has($materialId)) {
                $row = OutletIngredient::query()->create([
                    'outlet_id' => $outletId,
                    'raw_material_id' => $materialId,
                    'stock_qty' => '0',
                    'minimum_stock' => '0',
                    'wac_unit_cost' => '0',
                    'inventory_value' => '0',
                    'needs_cost_baseline' => false,
                ]);
                $balances->put($materialId, $row);
            }
        }

        return $balances;
    }

    private function findPostedReplay(int $receiptId, string $idempotencyKey, string $fingerprint): ?PurchasingEvent
    {
        $event = PurchasingEvent::query()
            ->where('entity_type', PurchasingEvent::ENTITY_GOODS_RECEIPT)
            ->where('entity_id', $receiptId)
            ->where('event_type', PurchasingEvent::EVENT_POSTED)
            ->orderByDesc('id')
            ->first();

        if (! $event instanceof PurchasingEvent) {
            return null;
        }
        $payload = $event->payload ?? [];
        if (($payload['idempotency_key'] ?? null) === $idempotencyKey) {
            if (($payload['request_fingerprint'] ?? null) !== $fingerprint) {
                throw IdempotencyConflictException::keyReused();
            }

            return $event;
        }

        return null;
    }

    private function nextNumber(string $table, string $prefix, Outlet $outlet, string $date): string
    {
        $businessDate = CarbonImmutable::parse($date, $outlet->timezone)->format('Y-m-d');
        $row = DB::selectOne(
            "INSERT INTO {$table} (outlet_id, business_date, last_sequence, created_at, updated_at)
             VALUES (?, ?, 1, now(), now())
             ON CONFLICT (outlet_id, business_date)
             DO UPDATE SET last_sequence = {$table}.last_sequence + 1, updated_at = now()
             RETURNING last_sequence",
            [$outlet->id, $businessDate],
        );

        return sprintf('%s-%s-%s-%04d', $prefix, $outlet->code, CarbonImmutable::parse($date)->format('Ymd'), (int) ($row->last_sequence ?? 1));
    }

    private function dateString(mixed $value, string|int $timezoneOrOutletId): string
    {
        $tz = is_int($timezoneOrOutletId)
            ? (string) Outlet::query()->whereKey($timezoneOrOutletId)->value('timezone')
            : $timezoneOrOutletId;

        if (is_string($value) && trim($value) !== '') {
            return CarbonImmutable::parse(trim($value), $tz !== '' ? $tz : 'UTC')->format('Y-m-d');
        }

        return CarbonImmutable::now($tz !== '' ? $tz : 'UTC')->format('Y-m-d');
    }

    private function moneyLikePercent(mixed $value): string
    {
        return BcMath::round((string) ($value ?? '0'), 2);
    }

    private function roundQty(string $value): string
    {
        return BcMath::round(BcMath::normalize($value), 4);
    }

    private function roundFactor(string $value): string
    {
        return BcMath::round(BcMath::normalize($value), 6);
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
     * @param  array<string, mixed>  $payload
     */
    public function recordEvent(int $outletId, string $entityType, int $entityId, string $eventType, User $actor, array $payload = []): PurchasingEvent
    {
        return PurchasingEvent::query()->create([
            'outlet_id' => $outletId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'event_type' => $eventType,
            'actor_id' => $actor->id,
            'payload' => $payload === [] ? null : $payload,
        ]);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function poRelations(): array
    {
        return [
            'supplier',
            'outlet',
            'items' => fn ($query) => $query->orderBy('id'),
            'items.rawMaterial' => fn ($query) => $query->withTrashed(),
            'items.rawMaterial.baseUnit',
            'items.purchaseUnit',
            'items.baseUnit',
            'events',
            'createdBy',
            'issuedBy',
            'closedBy',
            'cancelledBy',
        ];
    }

    /**
     * @return array<int|string, mixed>
     */
    public function grRelations(): array
    {
        return [
            'outlet',
            'supplier',
            'purchaseOrder',
            'items' => fn ($query) => $query->orderBy('id'),
            'items.purchaseOrderItem',
            'items.rawMaterial' => fn ($query) => $query->withTrashed(),
            'items.rawMaterial.baseUnit',
            'items.purchaseUnit',
            'items.baseUnit',
            'items.stockMovement',
            'events',
            'createdBy',
            'postedBy',
            'cancelledBy',
        ];
    }
}
