<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\DTOs\Order\VoidOrderResult;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\OrderVoidConflictException;
use App\Exceptions\PaymentIntentConflictException;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderVoid;
use App\Models\Outlet;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Models\RefundRestockItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\Kds\KdsTicketService;
use App\Support\IdempotencyKey;
use App\Support\OrderStockReference;
use App\Support\RequestFingerprint;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Voids a completed order (PRD-SR-ORD-001, FR-ORD-14 / DL-ORD-06).
 *
 * Lock order: `orders` first, then each paired `SALE_OUT` is reversed in
 * ascending `raw_material_id` order (the reversal locks the movement and its
 * raw material), matching the PRD total lock order.
 *
 * The order row is never deleted and the grace-period slot stays occupied:
 * voiding only flips the status and bumps the version.
 */
final class OrderVoidService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly KdsTicketService $kds,
    ) {}

    public function void(
        Order $order,
        int $expectedVersion,
        string $reason,
        string $idempotencyKey,
        User $actor,
    ): VoidOrderResult {
        $key = IdempotencyKey::normalize($idempotencyKey);
        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages([
                'reason' => ['The void reason must be between 5 and 255 characters.'],
            ]);
        }

        if ($expectedVersion < 0) {
            throw ValidationException::withMessages([
                'expected_version' => ['The expected version must be a non-negative integer.'],
            ]);
        }

        $actorId = (string) $actor->getAuthIdentifier();
        $fingerprint = RequestFingerprint::make([
            'order_id' => (int) $order->getKey(),
            'voided_by' => $actorId,
            'expected_version' => $expectedVersion,
            'reason' => $reason,
        ]);

        // Fast replay path: an identical retry never locks the order.
        $existing = OrderVoid::query()->where('idempotency_key', $key)->first();

        if ($existing !== null) {
            return $this->replay($existing, $fingerprint);
        }

        try {
            return DB::transaction(function () use ($order, $expectedVersion, $reason, $key, $fingerprint, $actor, $actorId): VoidOrderResult {
                // Lock in global order: outlets -> cashier_shifts -> orders ->
                // order_payments -> payment_refunds -> refund_restock_items.
                Outlet::query()
                    ->whereKey($order->outlet_id)
                    ->lockForUpdate()
                    ->first();

                // Serialize with shift close/handover before touching the
                // order: the shift row is locked before the order, so a void
                // can never land in the gap between the close timestamp and
                // its commit while escaping the Z-Report.
                CashierShift::query()
                    ->whereKey($order->cashier_shift_id)
                    ->lockForUpdate()
                    ->first();

                $locked = Order::query()
                    ->whereKey($order->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $voidedAt = now();

                // A concurrent void with the same key may have committed
                // while we waited for the order lock.
                $existing = OrderVoid::query()->where('idempotency_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $fingerprint);
                }

                if ($locked->status === Order::STATUS_VOIDED) {
                    throw OrderVoidConflictException::alreadyVoided();
                }

                if ($locked->status !== Order::STATUS_COMPLETED) {
                    throw OrderVoidConflictException::orderNotVoidable();
                }

                if ((int) $locked->version !== $expectedVersion) {
                    throw OrderVoidConflictException::versionConflict($expectedVersion, (int) $locked->version);
                }

                $orderPayments = OrderPayment::query()
                    ->where('order_id', $locked->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $intentRows = PaymentIntent::query()
                    ->where(function ($query) use ($locked): void {
                        $query->where('order_id', $locked->id)
                            ->orWhere('settled_order_id', $locked->id);
                    })
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($intentRows->contains(
                    static fn (PaymentIntent $intent): bool => $intent->status === PaymentIntent::STATUS_PENDING_REVIEW
                        || $intent->dispute_status === 'open',
                )) {
                    throw OrderVoidConflictException::hasPendingReviewOrOpenDispute();
                }

                $intentIds = $intentRows->pluck('id')->all();

                $activeRefunds = PaymentRefund::query()
                    ->whereIn('status', [
                        PaymentRefund::STATUS_REQUESTED,
                        PaymentRefund::STATUS_PROCESSING,
                        PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED,
                        PaymentRefund::STATUS_SUCCEEDED,
                    ])
                    ->where(function ($query) use ($locked, $orderPayments, $intentIds): void {
                        $query->where('order_id', $locked->id)
                            ->orWhereIn('order_payment_id', $orderPayments->pluck('id')->all())
                            ->orWhereIn('payment_intent_id', $intentIds);
                    })
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $activeRestocks = RefundRestockItem::query()
                    ->where('order_id', $locked->id)
                    ->whereIn('status', [
                        RefundRestockItem::STATUS_PENDING_GATEWAY,
                        RefundRestockItem::STATUS_POSTED,
                        RefundRestockItem::STATUS_DEFERRED,
                    ])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($activeRestocks->isNotEmpty()) {
                    throw OrderVoidConflictException::hasRefundRestock();
                }

                if ($activeRefunds->isNotEmpty()) {
                    throw OrderVoidConflictException::hasActiveOrSucceededRefund();
                }

                // Gateway-captured orders are permanently protected from void:
                // the money must be refunded in the Back Office (no auto-restock).
                if ($orderPayments->contains(
                    fn (OrderPayment $payment): bool => $payment->provider !== OrderPayment::PROVIDER_MANUAL
                )) {
                    throw PaymentIntentConflictException::gatewayRefundRequired();
                }

                $this->reverseSales($locked, $actor, $reason);

                $locked->update([
                    'status' => Order::STATUS_VOIDED,
                    'voided_at' => $voidedAt,
                    'voided_by' => $actorId,
                    'void_reason' => $reason,
                    'version' => (int) $locked->version + 1,
                ]);

                OrderVoid::query()->create([
                    'order_id' => $locked->id,
                    'idempotency_key' => $key,
                    'request_fingerprint' => $fingerprint,
                    'voided_by' => $actorId,
                    'reason' => $reason,
                    'expected_version' => $expectedVersion,
                ]);

                $this->kds->markDirectOrderVoided($locked, $reason, $actor);

                return new VoidOrderResult($this->loadOrder($locked->refresh()), replayed: false);
            });
        } catch (QueryException $exception) {
            // The unique key may be won by a concurrent retry between our
            // lookup and insert; resolve it as replay/conflict after rollback.
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existing = OrderVoid::query()->where('idempotency_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $fingerprint);
                }
            }

            throw $exception;
        }
    }

    /**
     * One SALE_REVERSAL per SALE_OUT row, in ascending raw material order so
     * concurrent voids can never deadlock on the material locks.
     */
    private function reverseSales(Order $order, User $actor, string $reason): void
    {
        $reason = mb_substr("Void order {$order->order_number}: {$reason}", 0, 255);

        $sales = StockMovement::query()
            ->where('movement_type', 'SALE_OUT')
            ->where('reference_id', OrderStockReference::forOrder((int) $order->id))
            ->orderBy('raw_material_id')
            ->orderBy('id')
            ->get();

        foreach ($sales as $sale) {
            $this->inventory->reverseOrderSaleMovement(
                (int) $sale->id,
                $actor,
                $reason,
                OrderStockReference::reversalIdempotencyKey(
                    (int) $order->id,
                    (int) $sale->raw_material_id,
                    $sale->order_item_id !== null ? (int) $sale->order_item_id : null,
                    (int) $sale->id,
                ),
            );
        }
    }

    private function replay(OrderVoid $existing, string $fingerprint): VoidOrderResult
    {
        if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        $order = $existing->order()->firstOrFail();

        return new VoidOrderResult($this->loadOrder($order), replayed: true);
    }

    private function loadOrder(Order $order): Order
    {
        return $order->load([
            'items.modifiers',
            'payments',
            'salesChannel',
        ]);
    }
}
