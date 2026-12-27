<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Payment\PaymentLineData;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\PaymentValidationException;
use App\Exceptions\ShiftNotOpenException;
use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderPaymentEvent;
use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Order\OrderCompletionService;
use App\Support\BcMath;
use App\Support\IdempotencyKey;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Multi-leg payment session for a partially_paid order (PRD-SR-PAY-002 §4).
 *
 * Lock order: outlets -> cashier_shifts -> orders -> payments ->
 * payment_intents -> raw_materials -> outlet_ingredients (when completing).
 */
final class MixedPaymentService
{
    public function __construct(
        private readonly TenderProcessor $tenders,
        private readonly OrderCompletionService $completion,
        private readonly PaymentIntentService $intents,
    ) {}

    /**
     * Add a cash/EDC leg or create a dynamic QRIS intent for the remaining
     * balance.
     *
     * @param  array<string, mixed>  $data
     * @return array{order: Order, payments: Collection<int, OrderPayment>, active_payment_intent: ?PaymentIntent, open_drawer: bool, replayed: bool}
     */
    public function addPayment(
        CashierShift $shift,
        int $orderId,
        array $data,
        string $idempotencyKey,
        User $actor,
    ): array {
        $method = TenderProcessor::normalizeMethod((string) ($data['payment_method'] ?? $data['method'] ?? ''));

        if ($method === 'qris_dynamic') {
            $amount = $data['amount'] ?? $data['requested_amount'] ?? null;
            $result = $this->intents->createOrderPaymentIntent(
                $shift,
                $orderId,
                $amount !== null ? (string) $amount : null,
                $idempotencyKey,
                $actor,
            );
            $order = $this->loadOrder($result->intent->order_id !== null ? (int) $result->intent->order_id : $orderId);

            return [
                'order' => $order,
                'payments' => $order->payments->where('status', OrderPayment::STATUS_POSTED)->values(),
                'active_payment_intent' => $order->activePaymentIntent,
                'open_drawer' => false,
                'replayed' => $result->replayed,
            ];
        }

        $key = IdempotencyKey::normalize($idempotencyKey);
        $fingerprint = RequestFingerprint::make([
            'order_id' => $orderId,
            'shift_id' => (int) $shift->id,
            'actor_user_id' => (string) $actor->getAuthIdentifier(),
            'leg' => $this->canonicalLeg($method, $data),
        ]);

        $existing = OrderPayment::query()->where('idempotency_key', $key)->first();

        if ($existing instanceof OrderPayment) {
            if ((int) $existing->order_id !== $orderId
                || ! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                throw IdempotencyConflictException::keyReused();
            }

            $order = $this->loadOrder($orderId);

            return [
                'order' => $order,
                'payments' => $order->payments->where('status', OrderPayment::STATUS_POSTED)->values(),
                'active_payment_intent' => $order->activePaymentIntent,
                'open_drawer' => false,
                'replayed' => true,
            ];
        }

        try {
            $result = DB::transaction(function () use ($shift, $orderId, $data, $method, $key, $fingerprint, $actor): array {
                $outlet = Outlet::query()->whereKey($shift->outlet_id)->lockForUpdate()->first();

                if (! $outlet instanceof Outlet) {
                    throw (new ModelNotFoundException)->setModel(Outlet::class, [$shift->outlet_id]);
                }

                $lockedShift = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->first();

                if (! $lockedShift instanceof CashierShift
                    || $lockedShift->status !== CashierShift::STATUS_OPEN
                    || (string) $lockedShift->user_id !== (string) $actor->getAuthIdentifier()) {
                    throw new ShiftNotOpenException;
                }

                if (! $outlet->is_active) {
                    throw new ConflictHttpException('outlet_inactive');
                }

                $order = Order::query()
                    ->where('outlet_id', $outlet->id)
                    ->where('cashier_shift_id', $lockedShift->id)
                    ->whereKey($orderId)
                    ->lockForUpdate()
                    ->first();

                if (! $order instanceof Order) {
                    throw (new ModelNotFoundException)->setModel(Order::class, [$orderId]);
                }

                $existing = OrderPayment::query()->where('idempotency_key', $key)->lockForUpdate()->first();

                if ($existing instanceof OrderPayment) {
                    if ((int) $existing->order_id !== $orderId
                        || ! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                        throw IdempotencyConflictException::keyReused();
                    }

                    $order = $this->loadOrder($orderId);

                    return [
                        'order' => $order,
                        'open_drawer' => false,
                        'replayed' => true,
                    ];
                }

                if ($order->status !== Order::STATUS_PARTIALLY_PAID) {
                    throw PaymentIntentConflictException::orderNotPayable();
                }

                if ($order->open_bill_id !== null) {
                    $bill = OpenBill::query()->whereKey((int) $order->open_bill_id)->lockForUpdate()->first();

                    if (! $bill instanceof OpenBill || $bill->status !== OpenBill::STATUS_OPEN) {
                        throw PaymentIntentConflictException::orderNotPayable();
                    }
                }

                $settings = OutletPaymentSetting::query()->where('outlet_id', $outlet->id)->firstOrFail();
                $line = $this->paymentLineData($method, $data);
                $processed = $this->tenders->processPartial([$line], (string) $order->remaining_amount, $settings);
                $processedLine = $processed->lines[0];

                $payment = OrderPayment::query()->create([
                    'order_id' => $order->id,
                    'payment_method' => $processedLine->paymentMethod,
                    'provider' => $processedLine->provider,
                    'payment_status' => $processedLine->paymentStatus,
                    'amount' => $processedLine->amount,
                    'applied_amount' => $processedLine->amount,
                    'tendered_amount' => $processedLine->cashReceived ?? $processedLine->amount,
                    'status' => OrderPayment::STATUS_POSTED,
                    'cash_received' => $processedLine->cashReceived,
                    'change_amount' => $processedLine->changeAmount,
                    'external_reference' => $processedLine->externalReference,
                    'reference_number' => $processedLine->referenceNumber,
                    'issuer_label' => $processedLine->issuerLabel,
                    'card_last4' => $processedLine->cardLast4,
                    'recorded_by_user_id' => $actor->getAuthIdentifier(),
                    'paid_at' => now(),
                    'idempotency_key' => $key,
                    'request_fingerprint' => $fingerprint,
                ]);

                $newPaid = BcMath::round(bcadd((string) $order->paid_amount, $processedLine->amount, BcMath::SCALE), BcMath::MONEY_SCALE);
                $newRemaining = BcMath::round(bcsub((string) $order->remaining_amount, $processedLine->amount, BcMath::SCALE), BcMath::MONEY_SCALE);

                if (bccomp($newRemaining, '0', BcMath::MONEY_SCALE) < 0) {
                    throw PaymentValidationException::exceedsRemaining((string) $order->remaining_amount, $processedLine->amount);
                }

                $order->update([
                    'paid_amount' => $newPaid,
                    'remaining_amount' => $newRemaining,
                    'version' => (int) $order->version + 1,
                ]);

                $openDrawer = $processedLine->paymentMethod === OrderPayment::METHOD_CASH;
                $order->refresh();

                OrderPaymentEvent::query()->create([
                    'outlet_id' => $outlet->id,
                    'order_id' => $order->id,
                    'event_type' => OrderPaymentEvent::EVENT_PAYMENT_ADDED,
                    'actor_id' => (string) $actor->getAuthIdentifier(),
                    'reason' => null,
                    'payload' => [
                        'payment_id' => (int) $payment->id,
                        'payment_method' => (string) $payment->payment_method,
                        'applied_amount' => (string) $payment->applied_amount,
                        'change_amount' => (string) $payment->change_amount,
                        'open_drawer' => $openDrawer,
                        'remaining_amount' => $newRemaining,
                    ],
                ]);

                if (bccomp($newRemaining, '0', BcMath::MONEY_SCALE) === 0) {
                    $this->completion->complete($order, $outlet, $actor);
                }

                return [
                    'order' => $this->loadOrder($order->id),
                    'open_drawer' => $openDrawer,
                    'replayed' => false,
                ];
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existing = OrderPayment::query()->where('idempotency_key', $key)->first();

                if ($existing instanceof OrderPayment && (int) $existing->order_id === $orderId
                    && hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    $order = $this->loadOrder($orderId);

                    return [
                        'order' => $order,
                        'payments' => $order->payments->where('status', OrderPayment::STATUS_POSTED)->values(),
                        'active_payment_intent' => $order->activePaymentIntent,
                        'open_drawer' => false,
                        'replayed' => true,
                    ];
                }
            }

            throw $exception;
        }

        $order = $result['order'];

        return [
            'order' => $order,
            'payments' => $order->payments->where('status', OrderPayment::STATUS_POSTED)->values(),
            'active_payment_intent' => $order->activePaymentIntent,
            'open_drawer' => (bool) $result['open_drawer'],
            'replayed' => (bool) $result['replayed'],
        ];
    }

    /**
     * Cancel an unpaid partially_paid session: voids every posted leg and
     * returns the direct order to cancelled / the open bill to open.
     *
     * @param  array<string, mixed>  $data
     * @return array{order: Order, voided_payment_ids: list<int>}
     */
    public function cancelSession(
        CashierShift $shift,
        int $orderId,
        array $data,
        User $actor,
    ): array {
        $reason = trim((string) ($data['reason'] ?? ''));

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages([
                'reason' => ['The cancellation reason must be between 5 and 255 characters.'],
            ]);
        }

        return DB::transaction(function () use ($shift, $orderId, $data, $actor, $reason): array {
            $outlet = Outlet::query()->whereKey($shift->outlet_id)->lockForUpdate()->first();

            if (! $outlet instanceof Outlet) {
                throw (new ModelNotFoundException)->setModel(Outlet::class, [$shift->outlet_id]);
            }

            $lockedShift = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->first();

            if (! $lockedShift instanceof CashierShift
                || $lockedShift->status !== CashierShift::STATUS_OPEN
                || (string) $lockedShift->user_id !== (string) $actor->getAuthIdentifier()) {
                throw new ShiftNotOpenException;
            }

            $order = Order::query()
                ->where('outlet_id', $outlet->id)
                ->where('cashier_shift_id', $lockedShift->id)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->first();

            if (! $order instanceof Order) {
                throw (new ModelNotFoundException)->setModel(Order::class, [$orderId]);
            }

            if ($order->status !== Order::STATUS_PARTIALLY_PAID) {
                throw PaymentIntentConflictException::orderNotPayable();
            }

            $pending = PaymentIntent::query()
                ->where('order_id', $order->id)
                ->where('status', PaymentIntent::STATUS_PENDING)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($pending->isNotEmpty()) {
                throw PaymentIntentConflictException::pendingIntentExists();
            }

            $payments = OrderPayment::query()
                ->where('order_id', $order->id)
                ->where('status', OrderPayment::STATUS_POSTED)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $hasEdc = $payments->contains(
                fn (OrderPayment $payment): bool => in_array($payment->payment_method, [
                    OrderPayment::METHOD_EDC_DEBIT,
                    OrderPayment::METHOD_EDC_CREDIT,
                ], true)
            );
            $voidReference = isset($data['void_reference']) ? trim((string) $data['void_reference']) : '';
            $edcConfirmed = filter_var($data['edc_void_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($hasEdc && $voidReference === '' && ! $edcConfirmed) {
                throw PaymentValidationException::edcVoidReferenceRequired();
            }

            $voidedIds = [];

            foreach ($payments as $payment) {
                $payment->update([
                    'status' => OrderPayment::STATUS_VOIDED,
                    'voided_by' => (string) $actor->getAuthIdentifier(),
                    'voided_at' => now(),
                    'void_reason' => $reason,
                    'void_reference' => $voidReference !== '' ? $voidReference : null,
                ]);
                $voidedIds[] = (int) $payment->id;
            }

            $order->update([
                'status' => Order::STATUS_CANCELLED,
                'paid_amount' => '0.00',
                'remaining_amount' => $order->grand_total,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'version' => (int) $order->version + 1,
            ]);

            OrderPaymentEvent::query()->create([
                'outlet_id' => $outlet->id,
                'order_id' => $order->id,
                'event_type' => OrderPaymentEvent::EVENT_SESSION_CANCELLED,
                'actor_id' => (string) $actor->getAuthIdentifier(),
                'reason' => $reason,
                'payload' => [
                    'voided_payment_ids' => $voidedIds,
                    'void_reference' => $voidReference !== '' ? $voidReference : null,
                    'open_bill_id' => $order->open_bill_id,
                ],
            ]);

            return [
                'order' => $this->loadOrder($order->id),
                'voided_payment_ids' => $voidedIds,
            ];
        });
    }

    /**
     * @return Collection<int, Order>
     */
    public function partiallyPaidForShift(CashierShift $shift): Collection
    {
        return Order::query()
            ->where('outlet_id', $shift->outlet_id)
            ->where('cashier_shift_id', $shift->id)
            ->where('status', Order::STATUS_PARTIALLY_PAID)
            ->with(['items.modifiers', 'payments', 'activePaymentIntent'])
            ->orderByDesc('id')
            ->get();
    }

    private function loadOrder(int $orderId): Order
    {
        return Order::query()
            ->with(['items.modifiers', 'payments', 'salesChannel', 'activePaymentIntent'])
            ->findOrFail($orderId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function paymentLineData(string $method, array $data): PaymentLineData
    {
        $amount = $data['amount'] ?? $data['applied_amount'] ?? $data['tendered_amount'] ?? $data['cash_received'] ?? null;

        if ($amount === null || trim((string) $amount) === '') {
            throw PaymentValidationException::remainingRequired();
        }

        $tendered = $data['tendered_amount'] ?? $data['cash_received'] ?? null;
        $reference = $data['reference_number'] ?? $data['reference_code'] ?? $data['approval_code'] ?? null;

        return new PaymentLineData(
            paymentMethod: $method,
            amount: trim((string) $amount),
            cashReceived: $tendered !== null && trim((string) $tendered) !== '' ? trim((string) $tendered) : null,
            externalReference: isset($data['external_reference']) ? trim((string) $data['external_reference']) : null,
            referenceNumber: $reference !== null && trim((string) $reference) !== '' ? trim((string) $reference) : null,
            issuerLabel: isset($data['issuer_label']) ? trim((string) $data['issuer_label']) : null,
            cardLast4: isset($data['card_last4']) ? trim((string) $data['card_last4']) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function canonicalLeg(string $method, array $data): array
    {
        return [
            'payment_method' => $method,
            'amount' => isset($data['amount']) ? BcMath::round((string) $data['amount'], BcMath::MONEY_SCALE) : null,
            'applied_amount' => isset($data['applied_amount']) ? BcMath::round((string) $data['applied_amount'], BcMath::MONEY_SCALE) : null,
            'tendered_amount' => isset($data['tendered_amount'])
                ? BcMath::round((string) $data['tendered_amount'], BcMath::MONEY_SCALE)
                : (isset($data['cash_received']) ? BcMath::round((string) $data['cash_received'], BcMath::MONEY_SCALE) : null),
            'reference_number' => $data['reference_number'] ?? $data['reference_code'] ?? $data['approval_code'] ?? null,
            'issuer_label' => $data['issuer_label'] ?? null,
            'card_last4' => $data['card_last4'] ?? null,
        ];
    }
}
