<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\DTOs\StockMovementData;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\OrderInsufficientStockException;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillItemMaterial;
use App\Models\Order;
use App\Models\OrderPaymentEvent;
use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Models\User;
use App\Services\Dining\DiningReservationService;
use App\Services\Dining\OpenBillGroupService;
use App\Services\Dining\OpenBillSettleService;
use App\Services\InventoryService;
use App\Services\Kds\KdsTicketService;
use App\Support\BcMath;
use App\Support\OrderStockReference;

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
        $completedAt = now();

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
