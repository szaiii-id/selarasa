<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\DTOs\StockMovementData;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InventoryBaselineConflictException;
use App\Exceptions\OrderInsufficientStockException;
use App\Exceptions\PaymentChannelException;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillItemMaterial;
use App\Models\Order;
use App\Models\OrderPaymentEvent;
use App\Models\Outlet;
use App\Models\PaymentChannelEvent;
use App\Models\RawMaterial;
use App\Models\User;
use App\Services\Dining\DiningReservationService;
use App\Services\Dining\OpenBillGroupService;
use App\Services\Dining\OpenBillSettleService;
use App\Services\InventoryService;
use App\Services\Kds\KdsTicketService;
use App\Support\BcMath;
use App\Support\OrderStockReference;
use Illuminate\Support\Facades\DB;

/**
 * Finalizes a partially_paid order exactly once when the remaining balance
 * reaches zero (PRD-SR-PAY-002 §4.1, DL-MIX1-03):
 * - status completes and paid/remaining settle;
 * - direct checkout issues SALE_OUT from the immutable stock plan and KDS;
 * - an open bill consumes its reservations and emits one BILL_SETTLED event
 *   (KDS is never duplicated because rounds were already fired).
 */
final class OrderCompletionService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly KdsTicketService $kds,
        private readonly OpenBillSettleService $openBillSettle,
        private readonly DiningReservationService $reservations,
        private readonly OpenBillGroupService $groups,
    ) {}

    public function complete(
        Order $order,
        Outlet $outlet,
        User $actor,
        ?string $paymentIntentUuid = null,
    ): void {
        $wasPartial = $order->status === Order::STATUS_PARTIALLY_PAID;
        $wasRemote = $order->status === Order::STATUS_AWAITING_REMOTE_PAYMENT;
        $completedAt = now();

        if ($wasRemote) {
            $stockDeferred = false;
            $deferredReason = null;

            if ($order->open_bill_id !== null) {
                $this->completeOpenBill($order, $outlet, $actor, $paymentIntentUuid);
            } else {
                try {
                    DB::transaction(function () use ($order, $outlet, $actor): void {
                        $this->issueDirectSaleOut($order, $outlet, $actor);
                    });
                } catch (OrderInsufficientStockException|InventoryBaselineConflictException $exception) {
                    $stockDeferred = true;
                    $deferredReason = $exception instanceof InventoryBaselineConflictException
                        ? 'baseline_blocked'
                        : 'insufficient_stock';
                }
            }

            $order->update([
                'status' => Order::STATUS_COMPLETED,
                'paid_amount' => BcMath::round((string) $order->grand_total, BcMath::MONEY_SCALE),
                'remaining_amount' => '0.00',
                'completed_at' => $completedAt,
                'inventory_deduction_status' => $stockDeferred ? 'deferred' : 'posted',
                'sync_review_status' => $stockDeferred ? 'needs_review' : 'none',
                'version' => (int) $order->version + 1,
            ]);
            $order->refresh();

            if (! $order->suppress_kds) {
                $this->kds->createTicketsForDirectOrder($order, $actor);
            }

            if ($stockDeferred) {
                PaymentChannelEvent::query()->create([
                    'outlet_id' => $order->outlet_id,
                    'order_id' => $order->id,
                    'event_type' => PaymentChannelEvent::TYPE_STOCK_DEFERRED,
                    'actor_id' => (string) $actor->getAuthIdentifier(),
                    'payload' => ['reason' => $deferredReason],
                ]);
            }

            return;
        }

        $order->update([
            'status' => Order::STATUS_COMPLETED,
            'paid_amount' => BcMath::round((string) $order->grand_total, BcMath::MONEY_SCALE),
            'remaining_amount' => '0.00',
            'completed_at' => $completedAt,
            'version' => (int) $order->version + 1,
        ]);

        $order->refresh();

        if ($order->open_bill_id !== null) {
            $this->completeOpenBill($order, $outlet, $actor, $paymentIntentUuid);
        } else {
            $this->issueDirectSaleOut($order, $outlet, $actor);
            $this->kds->createTicketsForDirectOrder($order, $actor);
        }

        if ($wasPartial) {
            OrderPaymentEvent::query()->create([
                'outlet_id' => $outlet->id,
                'order_id' => $order->id,
                'event_type' => OrderPaymentEvent::EVENT_SESSION_COMPLETED,
                'actor_id' => (string) $actor->getAuthIdentifier(),
                'reason' => null,
                'payload' => [
                    'payment_intent_uuid' => $paymentIntentUuid,
                    'paid_amount' => (string) $order->grand_total,
                ],
            ]);
        }
    }

    public function retryRemoteStockDeduction(Order $order, Outlet $outlet, User $actor): void
    {
        if (! $order->is_remote_order
            || $order->status !== Order::STATUS_COMPLETED
            || $order->inventory_deduction_status !== 'deferred') {
            return;
        }

        try {
            DB::transaction(function () use ($order, $outlet, $actor): void {
                $this->issueDirectSaleOut($order, $outlet, $actor);
            });
        } catch (OrderInsufficientStockException|InventoryBaselineConflictException $exception) {
            throw PaymentChannelException::stockStillBlocked($exception->getMessage());
        }

        $order->update([
            'inventory_deduction_status' => 'posted',
            'sync_review_status' => 'none',
            'version' => (int) $order->version + 1,
        ]);

        PaymentChannelEvent::query()->create([
            'outlet_id' => $order->outlet_id,
            'order_id' => $order->id,
            'event_type' => PaymentChannelEvent::TYPE_STOCK_DEDUCTION_POSTED,
            'actor_id' => (string) $actor->getAuthIdentifier(),
            'payload' => [],
        ]);
    }

    public function releaseRemoteKds(Order $order, User $actor): void
    {
        if (! $order->is_remote_order
            || $order->status !== Order::STATUS_COMPLETED
            || ! $order->suppress_kds
            || $order->kds_released_at !== null) {
            return;
        }

        $order->update([
            'kds_released_at' => now(),
            'version' => (int) $order->version + 1,
        ]);
        $order->refresh();

        $this->kds->createTicketsForDirectOrder($order, $actor);

        PaymentChannelEvent::query()->create([
            'outlet_id' => $order->outlet_id,
            'order_id' => $order->id,
            'event_type' => PaymentChannelEvent::TYPE_KDS_RELEASED,
            'actor_id' => (string) $actor->getAuthIdentifier(),
            'payload' => [],
        ]);
    }

    private function completeOpenBill(
        Order $order,
        Outlet $outlet,
        User $actor,
        ?string $paymentIntentUuid,
    ): void {
        $bill = OpenBill::query()
            ->where('outlet_id', $outlet->id)
            ->whereKey((int) $order->open_bill_id)
            ->lockForUpdate()
            ->first();

        if (! $bill instanceof OpenBill || $bill->status !== OpenBill::STATUS_OPEN) {
            return;
        }

        $this->openBillSettle->issueSaleOut($order, $bill, $outlet, $actor);
        $this->reservations->releaseForBill($bill, OpenBillItemMaterial::RELEASE_BILL_SETTLED);

        $bill->update([
            'status' => OpenBill::STATUS_SETTLED,
            'settled_order_id' => $order->id,
            'settled_by_user_id' => $actor->id,
            'settled_at' => now(),
            'version' => (int) $bill->version + 1,
        ]);

        OpenBillEvent::query()->create([
            'outlet_id' => $bill->outlet_id,
            'open_bill_id' => $bill->id,
            'event_type' => OpenBillEvent::BILL_SETTLED,
            'actor_user_id' => $actor->id,
            'approved_by_user_id' => null,
            'reason' => null,
            'metadata' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'payment_intent_uuid' => $paymentIntentUuid,
                'rounding_amount' => '0.00',
                'multi_tender' => true,
            ],
            'idempotency_key' => null,
            'request_fingerprint' => null,
            'occurred_at' => now(),
        ]);

        $this->groups->closeIfNoOpenBills((int) $bill->split_group_id);
    }

    private function issueDirectSaleOut(Order $order, Outlet $outlet, User $actor): void
    {
        $plan = $order->stock_plan;

        if (! is_array($plan) || $plan === []) {
            return;
        }

        $orderItems = $order->items()->orderBy('id')->get()->values();
        $singleItem = $orderItems->count() === 1;

        foreach ($orderItems as $index => $orderItem) {
            $itemPlan = $plan[$index] ?? null;

            if (! is_array($itemPlan)) {
                continue;
            }

            foreach ($itemPlan as $row) {
                $rawMaterialId = (int) ($row['raw_material_id'] ?? 0);
                $qty = BcMath::round((string) ($row['qty'] ?? '0'), BcMath::STORAGE_SCALE);

                if ($rawMaterialId <= 0 || BcMath::isZero($qty)) {
                    continue;
                }

                try {
                    $this->inventory->processStockMovement(
                        new StockMovementData(
                            rawMaterialId: $rawMaterialId,
                            movementType: 'SALE_OUT',
                            quantity: null,
                            reason: "Order sale {$order->order_number}",
                            referenceId: OrderStockReference::forOrder((int) $order->id),
                            inputQty: $qty,
                            orderItemId: (int) $orderItem->id,
                        ),
                        $actor,
                        $singleItem
                            ? OrderStockReference::saleIdempotencyKey((int) $order->id, $rawMaterialId)
                            : "order-{$order->id}-item-{$orderItem->id}-sale-{$rawMaterialId}",
                        $outlet,
                    );
                } catch (InsufficientStockException) {
                    $material = RawMaterial::withTrashed()->find($rawMaterialId);

                    throw OrderInsufficientStockException::fromMaterials([[
                        'raw_material_name' => $material instanceof RawMaterial ? (string) $material->name : '',
                        'sku' => $material instanceof RawMaterial ? (string) $material->sku : '',
                    ]]);
                }
            }
        }
    }
}
