<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\StockMovementData;
use App\Enums\Role;
use App\Exceptions\InventoryBaselineConflictException;
use App\Exceptions\RefundRestockException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\PaymentRefund;
use App\Models\Product;
use App\Models\RefundRestockEvent;
use App\Models\RefundRestockItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use App\Support\BcMath;
use App\Support\OrderStockReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Selective auto-restock on refund (PRD-SR-PAY-002 §5).
 *
 * Historical cost always comes from the original per-order-item SALE_OUT
 * rows; the closing restock uses the exact remainder so full returns end at
 * Rp0 drift. Gateway refunds are planned as pending_gateway and posted only
 * after the financial refund succeeds inside a SAVEPOINT.
 */
final class RefundRestockService
{
    private const ACTIVE_STATUSES = [
        RefundRestockItem::STATUS_PENDING_GATEWAY,
        RefundRestockItem::STATUS_POSTED,
        RefundRestockItem::STATUS_DEFERRED,
    ];

    private const ACTIVE_REFUND_STATUSES = [
        PaymentRefund::STATUS_REQUESTED,
        PaymentRefund::STATUS_PROCESSING,
        PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED,
        PaymentRefund::STATUS_SUCCEEDED,
    ];

    public function __construct(
        private readonly InventoryService $inventory,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function hasRestockRequest(array $data): bool
    {
        if (is_array($data['restock_items'] ?? null) && $data['restock_items'] !== []) {
            return true;
        }

        if (filter_var($data['restock'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        foreach ((array) ($data['items'] ?? []) as $item) {
            if (is_array($item) && filter_var($item['restock'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }
        }

        return false;
    }

    public function assertActorMayRestock(User $actor): void
    {
        if (! in_array($actor->roleValue(), [Role::Admin->value, Role::Manager->value], true)) {
            throw new AuthorizationException('Only admin or manager may request refund restock.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{order_item_id: int, restock_qty: string}>
     */
    public function parseRequests(array $data): array
    {
        $raw = [];

        if (is_array($data['restock_items'] ?? null)) {
            foreach ($data['restock_items'] as $row) {
                if (is_array($row)) {
                    $raw[] = [
                        'order_item_id' => (int) ($row['order_item_id'] ?? 0),
                        'quantity' => $row['restock_qty'] ?? $row['quantity'] ?? null,
                    ];
                }
            }
        }

        if (filter_var($data['restock'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            foreach ((array) ($data['items'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $raw[] = [
                    'order_item_id' => (int) ($row['order_item_id'] ?? 0),
                    'quantity' => $row['restock_qty'] ?? $row['quantity'] ?? null,
                ];
            }
        }

        foreach ((array) ($data['items'] ?? []) as $row) {
            if (! is_array($row) || ! filter_var($row['restock'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $raw[] = [
                'order_item_id' => (int) ($row['order_item_id'] ?? 0),
                'quantity' => $row['restock_qty'] ?? $row['quantity'] ?? null,
            ];
        }

        $parsed = [];

        foreach ($raw as $row) {
            $orderItemId = (int) $row['order_item_id'];
            $qtyRaw = $row['quantity'];

            if ($orderItemId <= 0) {
                throw ValidationException::withMessages([
                    'restock_items' => ['Each restock item requires a valid order_item_id.'],
                ]);
            }

            if ($qtyRaw === null || ! is_numeric($qtyRaw) || bccomp((string) $qtyRaw, '0', BcMath::STORAGE_SCALE) <= 0) {
                throw ValidationException::withMessages([
                    'restock_items' => ['Each restock item requires a positive quantity.'],
                ]);
            }

            if (isset($parsed[$orderItemId])) {
                throw ValidationException::withMessages([
                    'restock_items' => ['Each order_item_id may only appear once in restock_items.'],
                ]);
            }

            $parsed[$orderItemId] = [
                'order_item_id' => $orderItemId,
                'restock_qty' => BcMath::round((string) $qtyRaw, BcMath::STORAGE_SCALE),
            ];
        }

        return array_values($parsed);
    }

    /**
     * Build material-level restock plans from historical SALE_OUT rows.
     * Caller must own the transaction and hold the order lock.
     *
     * @param  list<array{order_item_id: int, restock_qty: string}>  $requests
     * @param  list<array{order_item_id: int, quantity: int, amount: string}>  $refundItems
     * @return list<array{order_item_id: int, restock_qty: string, materials: list<array{raw_material_id: int, qty_base: string, unit_cost_snapshot: string, total_cost: string, stock_movement_id: null}>}>
     */
    public function preparePlans(
        Order $order,
        array $requests,
        array $refundItems,
        ?string $refundType,
        ?string $refundAmount = null,
        int $priorActiveRefundCount = 0,
    ): array {
        if ($requests === []) {
            return [];
        }

        if ($order->inventory_deduction_status === 'deferred') {
            throw RefundRestockException::blockedOfflineDeferred();
        }

        $verifiedFullRefund = $refundType === PaymentRefund::TYPE_FULL
            && $refundAmount !== null
            && $priorActiveRefundCount === 0
            && bccomp(
                BcMath::round($refundAmount, BcMath::MONEY_SCALE),
                BcMath::round((string) $order->grand_total, BcMath::MONEY_SCALE),
                BcMath::MONEY_SCALE,
            ) === 0;

        $plans = [];
        $orderItemCount = OrderItem::query()->where('order_id', $order->id)->count();

        foreach ($requests as $request) {
            $orderItem = OrderItem::query()->find($request['order_item_id']);

            if (! $orderItem instanceof OrderItem || (int) $orderItem->order_id !== (int) $order->id) {
                throw ValidationException::withMessages([
                    'restock_items' => ['Each restock item must belong to the refunded order.'],
                ]);
            }

            $product = $orderItem->product_id !== null
                ? Product::withTrashed()->find($orderItem->product_id)
                : null;

            if (! $product instanceof Product || ! (bool) $product->allow_restock_on_refund) {
                throw RefundRestockException::productNotRestockable((int) $orderItem->id);
            }

            $existingRefundedQty = (int) DB::table('payment_refund_items as i')
                ->join('payment_refunds as r', 'r.id', '=', 'i.payment_refund_id')
                ->where('r.order_id', $order->id)
                ->where('i.order_item_id', $orderItem->id)
                ->whereIn('r.status', self::ACTIVE_REFUND_STATUSES)
                ->sum('i.quantity');

            $currentRefundQty = 0;

            foreach ($refundItems as $item) {
                if ((int) $item['order_item_id'] === (int) $orderItem->id) {
                    $currentRefundQty += (int) $item['quantity'];
                }
            }

            if ($currentRefundQty === 0) {
                if ($verifiedFullRefund && $existingRefundedQty === 0 && $refundItems === []) {
                    $refundedQty = (int) $orderItem->quantity;
                } else {
                    throw RefundRestockException::refundItemsRequiredForPartialRefund();
                }
            } else {
                $refundedQty = $existingRefundedQty + $currentRefundQty;
            }

            $existingRestocks = RefundRestockItem::query()
                ->where('order_item_id', $orderItem->id)
                ->whereIn('status', self::ACTIVE_STATUSES)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $alreadyQty = '0';

            foreach ($existingRestocks as $existing) {
                $alreadyQty = bcadd($alreadyQty, (string) $existing->restock_qty, BcMath::STORAGE_SCALE);
            }

            $requestedQty = BcMath::round($request['restock_qty'], BcMath::STORAGE_SCALE);
            $totalAfter = BcMath::round(bcadd($alreadyQty, $requestedQty, BcMath::STORAGE_SCALE), BcMath::STORAGE_SCALE);
            $allowed = BcMath::round((string) min($refundedQty, (int) $orderItem->quantity), BcMath::STORAGE_SCALE);

            if (bccomp($requestedQty, '0', BcMath::STORAGE_SCALE) <= 0
                || bccomp($totalAfter, $allowed, BcMath::STORAGE_SCALE) > 0) {
                throw RefundRestockException::exceedsRefunded($requestedQty, $allowed);
            }

            $sales = StockMovement::query()
                ->where('outlet_id', $order->outlet_id)
                ->where('movement_type', 'SALE_OUT')
                ->where('order_item_id', $orderItem->id)
                ->orderBy('raw_material_id')
                ->orderBy('id')
                ->get();

            if ($sales->isEmpty() && $orderItemCount === 1) {
                $sales = StockMovement::query()
                    ->where('outlet_id', $order->outlet_id)
                    ->where('movement_type', 'SALE_OUT')
                    ->whereNull('order_item_id')
                    ->where('reference_id', OrderStockReference::forOrder((int) $order->id))
                    ->orderBy('raw_material_id')
                    ->orderBy('id')
                    ->get();
            }

            if ($sales->isEmpty()) {
                throw RefundRestockException::missingSaleOutSnapshot((int) $orderItem->id, 0);
            }

            /** @var array<int, array{qty: string, cost: string, unit_cost: ?string}> $originals */
            $originals = [];

            foreach ($sales as $sale) {
                $rawMaterialId = (int) $sale->raw_material_id;
                $origQty = BcMath::round(BcMath::abs((string) $sale->qty_delta), BcMath::STORAGE_SCALE);
                $isValued = $sale->value_delta !== null
                    && $sale->unit_cost_snapshot !== null
                    && $sale->cost_source !== 'legacy_unvalued';
                $origCost = $isValued
                    ? BcMath::round(BcMath::abs((string) $sale->value_delta), BcMath::MONEY_SCALE)
                    : '0.00';

                if (! isset($originals[$rawMaterialId])) {
                    $originals[$rawMaterialId] = [
                        'qty' => '0',
                        'cost' => '0.00',
                        'unit_cost' => $sale->unit_cost_snapshot !== null ? (string) $sale->unit_cost_snapshot : null,
                    ];
                }

                $originals[$rawMaterialId]['qty'] = BcMath::round(
                    bcadd($originals[$rawMaterialId]['qty'], $origQty, BcMath::STORAGE_SCALE),
                    BcMath::STORAGE_SCALE,
                );
                $originals[$rawMaterialId]['cost'] = BcMath::round(
                    bcadd($originals[$rawMaterialId]['cost'], $origCost, BcMath::MONEY_SCALE),
                    BcMath::MONEY_SCALE,
                );
            }

            /** @var array<int, string> $alreadyMaterialQty */
            $alreadyMaterialQty = [];
            /** @var array<int, string> $alreadyMaterialCost */
            $alreadyMaterialCost = [];

            foreach ($existingRestocks as $existing) {
                foreach ((array) $existing->material_snapshots as $snapshot) {
                    if (! is_array($snapshot)) {
                        continue;
                    }

                    $rawMaterialId = (int) ($snapshot['raw_material_id'] ?? 0);

                    if ($rawMaterialId <= 0) {
                        continue;
                    }

                    $alreadyMaterialQty[$rawMaterialId] = BcMath::round(bcadd(
                        $alreadyMaterialQty[$rawMaterialId] ?? '0',
                        (string) ($snapshot['qty_base'] ?? '0'),
                        BcMath::STORAGE_SCALE,
                    ), BcMath::STORAGE_SCALE);
                    $alreadyMaterialCost[$rawMaterialId] = BcMath::round(bcadd(
                        $alreadyMaterialCost[$rawMaterialId] ?? '0.00',
                        (string) ($snapshot['total_cost'] ?? '0.00'),
                        BcMath::MONEY_SCALE,
                    ), BcMath::MONEY_SCALE);
                }
            }

            $isClosing = bccomp($totalAfter, (string) $orderItem->quantity, BcMath::STORAGE_SCALE) === 0;
            $materials = [];

            foreach ($originals as $rawMaterialId => $original) {
                $origQty = $original['qty'];
                $origCost = $original['cost'];

                if (bccomp($origQty, '0', BcMath::STORAGE_SCALE) <= 0) {
                    continue;
                }

                if ($isClosing) {
                    $materialQty = BcMath::round(bcsub(
                        $origQty,
                        $alreadyMaterialQty[$rawMaterialId] ?? '0',
                        BcMath::STORAGE_SCALE,
                    ), BcMath::STORAGE_SCALE);
                    $materialCost = BcMath::round(bcsub(
                        $origCost,
                        $alreadyMaterialCost[$rawMaterialId] ?? '0.00',
                        BcMath::MONEY_SCALE,
                    ), BcMath::MONEY_SCALE);
                } else {
                    $materialQty = BcMath::round(
                        bcdiv(bcmul($origQty, $requestedQty, BcMath::SCALE), (string) $orderItem->quantity, BcMath::SCALE),
                        BcMath::STORAGE_SCALE,
                    );
                    $materialCost = BcMath::round(
                        bcdiv(bcmul($origCost, $materialQty, BcMath::SCALE), $origQty, BcMath::SCALE),
                        BcMath::MONEY_SCALE,
                    );
                }

                if (bccomp($materialQty, '0', BcMath::STORAGE_SCALE) <= 0) {
                    continue;
                }

                if (bccomp($materialCost, '0', BcMath::MONEY_SCALE) < 0) {
                    $materialCost = '0.00';
                }

                $unitCost = $original['unit_cost'] !== null
                    ? BcMath::round($original['unit_cost'], 8)
                    : ($origCost !== '0.00'
                        ? BcMath::round(bcdiv($materialCost, $materialQty, BcMath::SCALE), 8)
                        : null);

                $materials[] = [
                    'raw_material_id' => (int) $rawMaterialId,
                    'qty_base' => $materialQty,
                    'unit_cost_snapshot' => $unitCost,
                    'total_cost' => $materialCost,
                    'stock_movement_id' => null,
                ];
            }

            if ($materials === []) {
                throw RefundRestockException::missingSaleOutSnapshot((int) $orderItem->id, 0);
            }

            $plans[] = [
                'order_item_id' => (int) $orderItem->id,
                'restock_qty' => $requestedQty,
                'materials' => $materials,
            ];
        }

        return $plans;
    }

    /**
     * Create pending restock rows for a refund. Sync manual callers execute
     * them inside the same transaction immediately afterwards.
     *
     * @param  list<array{order_item_id: int, restock_qty: string, materials: list<array<string, mixed>>}>  $plans
     * @return list<RefundRestockItem>
     */
    public function createItems(Order $order, array $plans, int $refundId, User $actor): array
    {
        $items = [];

        foreach ($plans as $plan) {
            $item = RefundRestockItem::query()->create([
                'outlet_id' => $order->outlet_id,
                'order_id' => $order->id,
                'order_item_id' => $plan['order_item_id'],
                'refund_id' => $refundId,
                'restock_qty' => $plan['restock_qty'],
                'status' => RefundRestockItem::STATUS_PENDING_GATEWAY,
                'deferred_reason' => null,
                'material_snapshots' => $plan['materials'],
                'requested_by' => (string) $actor->getAuthIdentifier(),
            ]);

            $this->recordEvent($item, RefundRestockEvent::EVENT_REQUESTED, $actor, [
                'restock_qty' => (string) $item->restock_qty,
                'order_item_id' => (int) $item->order_item_id,
                'material_count' => count($plan['materials']),
            ]);

            $items[] = $item;
        }

        return $items;
    }

    /**
     * Execute planned stock movements and flip the item to posted. Must run
     * inside a transaction (or nested savepoint for async refunds).
     */
    public function executePosted(RefundRestockItem $item, ?User $actor, string $eventType = RefundRestockEvent::EVENT_POSTED): RefundRestockItem
    {
        if ($item->status === RefundRestockItem::STATUS_POSTED) {
            return $item;
        }

        if ($item->status === RefundRestockItem::STATUS_CANCELLED) {
            throw RefundRestockException::invalidState((string) $item->status);
        }

        $outlet = Outlet::query()->findOrFail((int) $item->outlet_id);
        $movementActor = $actor ?? User::query()->findOrFail((string) $item->requested_by);
        $snapshots = [];

        foreach ((array) $item->material_snapshots as $snapshot) {
            if (! is_array($snapshot)) {
                continue;
            }

            $rawMaterialId = (int) ($snapshot['raw_material_id'] ?? 0);
            $qty = BcMath::round((string) ($snapshot['qty_base'] ?? '0'), BcMath::STORAGE_SCALE);
            $totalCost = BcMath::round((string) ($snapshot['total_cost'] ?? '0'), BcMath::MONEY_SCALE);

            if ($rawMaterialId <= 0 || bccomp($qty, '0', BcMath::STORAGE_SCALE) <= 0) {
                continue;
            }

            $result = $this->inventory->processStockMovement(
                new StockMovementData(
                    rawMaterialId: $rawMaterialId,
                    movementType: 'REFUND_RESTOCK',
                    quantity: null,
                    reason: "Refund restock #{$item->refund_id} item #{$item->order_item_id}",
                    referenceId: "refund_restock:{$item->id}",
                    inputQty: $qty,
                    costInputMode: 'total',
                    grossTotalCost: $totalCost,
                    orderItemId: (int) $item->order_item_id,
                ),
                $movementActor,
                "refund-restock:{$item->refund_id}:{$item->order_item_id}:{$rawMaterialId}",
                $outlet,
            );

            $snapshot['stock_movement_id'] = $result->movement?->id;
            $snapshots[] = $snapshot;
        }

        $now = now();
        $item->update([
            'status' => RefundRestockItem::STATUS_POSTED,
            'deferred_reason' => null,
            'material_snapshots' => $snapshots,
            'posted_at' => $now,
            'resolved_by' => $actor?->getAuthIdentifier(),
            'resolved_at' => $now,
        ]);

        $this->recordEvent($item, $eventType, $actor, [
            'restock_qty' => (string) $item->restock_qty,
            'order_item_id' => (int) $item->order_item_id,
            'material_count' => count($snapshots),
        ]);

        return $item->fresh();
    }

    /**
     * Post all pending restock plans for a succeeded refund. Each item runs
     * in its own SAVEPOINT; a WAC baseline rejection becomes deferred while
     * the financial refund remains succeeded.
     */
    public function postPendingForRefund(int $refundId, ?User $actor = null): void
    {
        $items = RefundRestockItem::query()
            ->where('refund_id', $refundId)
            ->where('status', RefundRestockItem::STATUS_PENDING_GATEWAY)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($items as $item) {
            try {
                DB::transaction(function () use ($item, $actor): void {
                    $locked = RefundRestockItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
                    $this->executePosted($locked, $actor, RefundRestockEvent::EVENT_POSTED);
                });
            } catch (InventoryBaselineConflictException) {
                $fresh = RefundRestockItem::query()->find($item->id);

                if ($fresh instanceof RefundRestockItem && $fresh->status === RefundRestockItem::STATUS_PENDING_GATEWAY) {
                    $this->markDeferred($fresh, 'baseline_blocked', $actor);
                }
            } catch (Throwable $exception) {
                $fresh = RefundRestockItem::query()->find($item->id);

                if ($fresh instanceof RefundRestockItem && $fresh->status === RefundRestockItem::STATUS_PENDING_GATEWAY) {
                    $this->markDeferred($fresh, $exception instanceof RefundRestockException ? $exception->code() : 'restock_failed', $actor);
                }
            }
        }
    }

    public function markDeferred(RefundRestockItem $item, string $reason, ?User $actor = null): RefundRestockItem
    {
        $item->update([
            'status' => RefundRestockItem::STATUS_DEFERRED,
            'deferred_reason' => mb_substr($reason, 0, 60),
        ]);

        $this->recordEvent($item, RefundRestockEvent::EVENT_DEFERRED, $actor, [
            'restock_qty' => (string) $item->restock_qty,
            'order_item_id' => (int) $item->order_item_id,
            'deferred_reason' => mb_substr($reason, 0, 60),
        ]);

        return $item->fresh();
    }

    public function cancelForFailedRefund(int $refundId, ?User $actor = null): void
    {
        $items = RefundRestockItem::query()
            ->where('refund_id', $refundId)
            ->where('status', RefundRestockItem::STATUS_PENDING_GATEWAY)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($items as $item) {
            $item->update([
                'status' => RefundRestockItem::STATUS_CANCELLED,
                'resolved_by' => $actor?->getAuthIdentifier(),
                'resolved_at' => now(),
                'resolution_note' => 'refund_failed',
            ]);

            $this->recordEvent($item, RefundRestockEvent::EVENT_CANCELLED, $actor, [
                'restock_qty' => (string) $item->restock_qty,
                'order_item_id' => (int) $item->order_item_id,
                'reason' => 'refund_failed',
            ]);
        }
    }

    public function retry(int $outletId, int $itemId, User $actor): RefundRestockItem
    {
        return DB::transaction(function () use ($outletId, $itemId, $actor): RefundRestockItem {
            $this->lockOrderChain($outletId, $itemId);

            $item = RefundRestockItem::query()
                ->where('outlet_id', $outletId)
                ->whereKey($itemId)
                ->lockForUpdate()
                ->first();

            if (! $item instanceof RefundRestockItem) {
                throw (new ModelNotFoundException)->setModel(RefundRestockItem::class, [$itemId]);
            }

            if ($item->status === RefundRestockItem::STATUS_POSTED) {
                return $item;
            }

            if ($item->status !== RefundRestockItem::STATUS_DEFERRED) {
                throw RefundRestockException::invalidState((string) $item->status);
            }

            $this->recordEvent($item, RefundRestockEvent::EVENT_RETRIED, $actor, [
                'restock_qty' => (string) $item->restock_qty,
                'order_item_id' => (int) $item->order_item_id,
            ]);

            return $this->executePosted($item, $actor, RefundRestockEvent::EVENT_POSTED);
        });
    }

    public function dismiss(int $outletId, int $itemId, string $note, User $actor): RefundRestockItem
    {
        $note = trim($note);

        if (mb_strlen($note) < 3 || mb_strlen($note) > 1000) {
            throw ValidationException::withMessages([
                'resolution_note' => ['A resolution note of at least 3 characters is required to dismiss a restock.'],
            ]);
        }

        return DB::transaction(function () use ($outletId, $itemId, $note, $actor): RefundRestockItem {
            $this->lockOrderChain($outletId, $itemId);

            $item = RefundRestockItem::query()
                ->where('outlet_id', $outletId)
                ->whereKey($itemId)
                ->lockForUpdate()
                ->first();

            if (! $item instanceof RefundRestockItem) {
                throw (new ModelNotFoundException)->setModel(RefundRestockItem::class, [$itemId]);
            }

            if (in_array($item->status, [RefundRestockItem::STATUS_POSTED, RefundRestockItem::STATUS_CANCELLED], true)) {
                throw RefundRestockException::invalidState((string) $item->status);
            }

            $item->update([
                'status' => RefundRestockItem::STATUS_CANCELLED,
                'resolved_by' => $actor->getAuthIdentifier(),
                'resolved_at' => now(),
                'resolution_note' => $note,
            ]);

            $this->recordEvent($item, RefundRestockEvent::EVENT_DISMISSED, $actor, [
                'restock_qty' => (string) $item->restock_qty,
                'order_item_id' => (int) $item->order_item_id,
            ]);

            return $item->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(int $outletId, array $filters, int $perPage = 15): LengthAwarePaginator
    {
        $perPage = max(1, min(100, $perPage));

        return RefundRestockItem::query()
            ->where('outlet_id', $outletId)
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn ($query) => $query->where('status', (string) $filters['status']),
            )
            ->when(
                isset($filters['order_id']) && $filters['order_id'] !== '',
                fn ($query) => $query->where('order_id', (int) $filters['order_id']),
            )
            ->with(['order:id,order_number,status', 'orderItem:id,order_id,product_name_snapshot,variant_name_snapshot', 'refund:id,uuid,status,provider'])
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function find(int $outletId, int $itemId): RefundRestockItem
    {
        $item = RefundRestockItem::query()
            ->where('outlet_id', $outletId)
            ->with(['order', 'orderItem', 'refund', 'events'])
            ->find($itemId);

        if (! $item instanceof RefundRestockItem) {
            throw (new ModelNotFoundException)->setModel(RefundRestockItem::class, [$itemId]);
        }

        return $item;
    }

    private function lockOrderChain(int $outletId, int $itemId): void
    {
        Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();

        $preview = RefundRestockItem::query()
            ->where('outlet_id', $outletId)
            ->whereKey($itemId)
            ->first();

        if (! $preview instanceof RefundRestockItem) {
            throw (new ModelNotFoundException)->setModel(RefundRestockItem::class, [$itemId]);
        }

        Order::query()->whereKey($preview->order_id)->lockForUpdate()->first();

        OrderPayment::query()
            ->where('order_id', $preview->order_id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        PaymentRefund::query()->whereKey($preview->refund_id)->lockForUpdate()->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordEvent(RefundRestockItem $item, string $eventType, ?User $actor, array $payload): void
    {
        RefundRestockEvent::query()->create([
            'outlet_id' => $item->outlet_id,
            'refund_restock_item_id' => $item->id,
            'event_type' => $eventType,
            'actor_id' => $actor?->getAuthIdentifier(),
            'payload' => $payload,
        ]);
    }
}
