<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Exceptions\PaymentIntentConflictException;
use App\Models\OpenBill;
use App\Models\Order;
use App\Models\PaymentIntent;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lazy expiry + anti-double-payment blockers for pending/captured intents
 * (PRD-SR-PAY-003 §7.4, DL-PAY3-12).
 *
 * All callers hold the Open Bill / shift locks first; this service only locks
 * `payment_intents` rows, which sit after the bill items and catalog in the
 * total lock order.
 */
final class PaymentIntentBlockerService
{
    public const GRACE_SECONDS = 60;

    public function assertOpenBillClear(OpenBill $bill): void
    {
        $this->assertOpenBillsClear([$bill]);
    }

    /**
     * @param  iterable<OpenBill>  $bills
     */
    public function assertOpenBillsClear(iterable $bills): void
    {
        $ids = [];

        foreach ($bills as $bill) {
            $ids[] = (int) $bill->id;
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        if ($ids === []) {
            return;
        }

        $intents = PaymentIntent::query()
            ->whereIn('open_bill_id', $ids)
            ->where(function ($query): void {
                $query->whereIn('status', [
                    PaymentIntent::STATUS_PENDING,
                    PaymentIntent::STATUS_PENDING_REVIEW,
                    PaymentIntent::STATUS_CAPTURED,
                ])->orWhere(function ($unsettled): void {
                    $unsettled->where('status', PaymentIntent::STATUS_CAPTURED_UNSETTLED)
                        ->whereNull('unsettled_resolved_at');
                });
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->lazyExpirePending($intents);

        if ($intents->contains(fn (PaymentIntent $intent): bool => $intent->status === PaymentIntent::STATUS_PENDING_REVIEW)) {
            throw PaymentIntentConflictException::pendingReviewLocked();
        }

        if ($intents->contains(fn (PaymentIntent $intent): bool => $intent->status === PaymentIntent::STATUS_PENDING)) {
            throw PaymentIntentConflictException::pendingIntentExists();
        }

        if ($intents->isNotEmpty()) {
            throw PaymentIntentConflictException::unsettledIntentExists();
        }
    }

    public function assertDirectCheckoutClear(int $shiftId): void
    {
        $intents = PaymentIntent::query()
            ->where('cashier_shift_id', $shiftId)
            ->where('is_shift_bound', true)
            ->where('source_type', PaymentIntent::SOURCE_DIRECT_CHECKOUT)
            ->whereIn('status', [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_CAPTURED])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->lazyExpirePending($intents);

        if ($intents->contains(fn (PaymentIntent $intent): bool => $intent->status === PaymentIntent::STATUS_PENDING)) {
            throw PaymentIntentConflictException::pendingIntentExists();
        }

        if ($intents->isNotEmpty()) {
            throw PaymentIntentConflictException::unsettledIntentExists();
        }
    }

    public function assertShiftCanClose(int $shiftId): void
    {
        $partialOrders = Order::query()
            ->where('cashier_shift_id', $shiftId)
            ->where('status', Order::STATUS_PARTIALLY_PAID)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($partialOrders->isNotEmpty()) {
            throw PaymentIntentConflictException::partiallyPaidForShift(
                $partialOrders->map(static fn (Order $order): array => [
                    'id' => (int) $order->id,
                    'order_number' => (string) $order->order_number,
                    'paid_amount' => (string) $order->paid_amount,
                    'remaining_amount' => (string) $order->remaining_amount,
                    'grand_total' => (string) $order->grand_total,
                ])->all(),
            );
        }

        $intents = PaymentIntent::query()
            ->where('cashier_shift_id', $shiftId)
            ->where('is_shift_bound', true)
            ->where('status', PaymentIntent::STATUS_PENDING)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->lazyExpirePending($intents);

        $pending = $intents
            ->filter(fn (PaymentIntent $intent): bool => $intent->status === PaymentIntent::STATUS_PENDING)
            ->values();

        if ($pending->isNotEmpty()) {
            throw PaymentIntentConflictException::pendingForShift(
                $pending->map(static fn (PaymentIntent $intent): array => [
                    'uuid' => $intent->uuid,
                    'status' => $intent->status,
                    'amount' => $intent->amount,
                    'captured_amount' => $intent->captured_amount,
                    'merchant_order_id' => $intent->merchant_order_id,
                    'expires_at' => $intent->expires_at->toIso8601String(),
                ])->all(),
            );
        }
    }

    /**
     * @return Collection<int, PaymentIntent>
     */
    public function pendingForShift(int $shiftId): Collection
    {
        $intents = PaymentIntent::query()
            ->where('cashier_shift_id', $shiftId)
            ->where('is_shift_bound', true)
            ->where('status', PaymentIntent::STATUS_PENDING)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->lazyExpirePending($intents);

        return $intents
            ->filter(fn (PaymentIntent $intent): bool => $intent->status === PaymentIntent::STATUS_PENDING)
            ->values();
    }

    public function lazyExpireIntent(PaymentIntent $intent): bool
    {
        if ($intent->status !== PaymentIntent::STATUS_PENDING) {
            return false;
        }

        $effectiveExpiry = $intent->expires_at;

        if ($intent->provider_expires_at !== null && $intent->provider_expires_at->lessThan($effectiveExpiry)) {
            $effectiveExpiry = $intent->provider_expires_at;
        }

        if ($effectiveExpiry->copy()->addSeconds(self::GRACE_SECONDS)->greaterThan(now())) {
            return false;
        }

        $intent->status = PaymentIntent::STATUS_EXPIRED;
        $intent->failure_reason = 'lazy_expired';
        $intent->version = (int) $intent->version + 1;
        $intent->save();

        return true;
    }

    /**
     * @param  Collection<int, PaymentIntent>  $intents
     */
    private function lazyExpirePending(Collection $intents): void
    {
        foreach ($intents as $intent) {
            $this->lazyExpireIntent($intent);
        }
    }
}
