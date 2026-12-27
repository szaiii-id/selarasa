<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\GatewayClientInterface;
use App\Contracts\Payments\RemoteChannelGatewayInterface;
use App\DTOs\Payment\PaymentRefundCreationResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PaymentGatewayValidationException;
use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\PaymentRefundConflictException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundItem;
use App\Models\User;
use App\Models\UserOutlet;
use App\Support\BcMath;
use App\Support\IdempotencyKey;
use App\Support\RequestFingerprint;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Gateway refund lifecycle and Back-Office resolution (PRD-SR-PAY-003 §5.3,
 * §5.4, §9 and §12).
 *
 * All provider HTTP calls happen outside database transactions. Lock order
 * follows §7.1: outlets -> user_outlets -> users -> payment_intents ->
 * payment_refunds.
 */
final class PaymentRefundService
{
    private const ACTIVE_REFUND_STATUSES = [
        PaymentRefund::STATUS_REQUESTED,
        PaymentRefund::STATUS_PROCESSING,
        PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED,
        PaymentRefund::STATUS_SUCCEEDED,
    ];

    public function __construct(
        private readonly GatewayClientInterface $gateway,
        private readonly RemoteChannelGatewayInterface $remoteGateway,
        private readonly RefundRestockService $restocks,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(
        int $outletId,
        string $intentUuid,
        array $data,
        string $idempotencyKey,
        User $actor,
    ): PaymentRefundCreationResult {
        $key = IdempotencyKey::normalize($idempotencyKey);
        $fingerprint = $this->fingerprint($intentUuid, $data);
        $restockRequests = [];

        if ($this->restocks->hasRestockRequest($data)) {
            $this->restocks->assertActorMayRestock($actor);
            $restockRequests = $this->restocks->parseRequests($data);
        }

        $existing = PaymentRefund::query()->where('idempotency_key', $key)->first();

        if ($existing instanceof PaymentRefund) {
            return $this->replay($existing, $fingerprint, $outletId);
        }

        try {
            $result = DB::transaction(function () use ($outletId, $intentUuid, $data, $key, $fingerprint, $actor, $restockRequests): PaymentRefundCreationResult {
                $this->lockOutletAndActor($outletId, $actor);

                $existing = PaymentRefund::query()->where('idempotency_key', $key)->first();

                if ($existing instanceof PaymentRefund) {
                    return $this->replay($existing, $fingerprint, $outletId);
                }

                if ($restockRequests !== []) {
                    $previewOrderId = PaymentIntent::query()
                        ->where('outlet_id', $outletId)
                        ->where('uuid', $intentUuid)
                        ->first(['id', 'order_id', 'settled_order_id']);

                    $orderForLock = $previewOrderId instanceof PaymentIntent
                        ? ($previewOrderId->settled_order_id ?? $previewOrderId->order_id)
                        : null;

                    if ($orderForLock !== null) {
                        Order::query()->whereKey((int) $orderForLock)->lockForUpdate()->first();
                    }
                }

                $intent = PaymentIntent::query()
                    ->where('outlet_id', $outletId)
                    ->where('uuid', $intentUuid)
                    ->lockForUpdate()
                    ->first();

                if (! $intent instanceof PaymentIntent) {
                    throw (new ModelNotFoundException)->setModel(PaymentIntent::class, [$intentUuid]);
                }

                if (! in_array($intent->status, [
                    PaymentIntent::STATUS_SETTLED,
                    PaymentIntent::STATUS_CAPTURED_UNSETTLED,
                ], true) || $intent->captured_amount === null) {
                    throw PaymentIntentConflictException::invalidIntentState();
                }

                $capturedAmount = BcMath::round((string) $intent->captured_amount, BcMath::MONEY_SCALE);
                $amount = BcMath::round((string) $data['amount'], BcMath::MONEY_SCALE);

                if (bccomp($amount, '0', BcMath::MONEY_SCALE) <= 0) {
                    throw ValidationException::withMessages([
                        'amount' => ['The refund amount must be greater than zero.'],
                    ]);
                }

                $refundType = (string) $data['refund_type'];
                $isUnsettled = $intent->status === PaymentIntent::STATUS_CAPTURED_UNSETTLED;

                if ($isUnsettled) {
                    if ($refundType === PaymentRefund::TYPE_PARTIAL) {
                        throw PaymentGatewayValidationException::partialRefundRequiresOrder();
                    }

                    if (bccomp($amount, $capturedAmount, BcMath::MONEY_SCALE) !== 0) {
                        throw PaymentGatewayValidationException::unsettledRefundMustBeFull();
                    }
                }

                $existingTotal = PaymentRefund::query()
                    ->where('payment_intent_id', $intent->id)
                    ->whereIn('status', self::ACTIVE_REFUND_STATUSES)
                    ->selectRaw('COALESCE(SUM(amount), 0) as total')
                    ->value('total');

                $existingTotal = BcMath::round((string) ($existingTotal ?? '0'), BcMath::MONEY_SCALE);

                if (bccomp(bcadd($existingTotal, $amount, BcMath::MONEY_SCALE), $capturedAmount, BcMath::MONEY_SCALE) > 0) {
                    throw PaymentRefundConflictException::exceedsAmount();
                }

                if (! $isUnsettled
                    && $refundType === PaymentRefund::TYPE_FULL
                    && bccomp(
                        $amount,
                        BcMath::round(bcsub($capturedAmount, $existingTotal, BcMath::SCALE), BcMath::MONEY_SCALE),
                        BcMath::MONEY_SCALE,
                    ) !== 0) {
                    throw PaymentGatewayValidationException::fullRefundAmountMismatch();
                }

                $orderId = $isUnsettled
                    ? null
                    : ($intent->settled_order_id !== null
                        ? (int) $intent->settled_order_id
                        : ($intent->order_id !== null ? (int) $intent->order_id : null));

                if ($refundType === PaymentRefund::TYPE_PARTIAL && $orderId === null) {
                    throw PaymentGatewayValidationException::partialRefundRequiresOrder();
                }

                $leg = OrderPayment::query()
                    ->where('payment_intent_id', $intent->id)
                    ->lockForUpdate()
                    ->first();

                if ($leg instanceof OrderPayment) {
                    $legRefunded = PaymentRefund::query()
                        ->where('order_payment_id', $leg->id)
                        ->whereIn('status', self::ACTIVE_REFUND_STATUSES)
                        ->selectRaw('COALESCE(SUM(amount), 0) as total')
                        ->value('total');
                    $legRefunded = BcMath::round((string) ($legRefunded ?? '0'), BcMath::MONEY_SCALE);
                    $cap = BcMath::round((string) ($leg->applied_amount ?: $leg->amount), BcMath::MONEY_SCALE);

                    if (bccomp(bcadd($legRefunded, $amount, BcMath::MONEY_SCALE), $cap, BcMath::MONEY_SCALE) > 0) {
                        throw PaymentRefundConflictException::exceedsAmount();
                    }
                }

                $items = $this->normalizeItems($data['items'] ?? [], $amount, $orderId, $intent);

                $orderForRefund = null;
                $effectiveRefundType = $refundType;
                $priorActiveRefundCount = 0;

                if ($restockRequests !== [] && $orderId !== null) {
                    $orderForRefund = Order::query()->whereKey($orderId)->lockForUpdate()->first();

                    if ($orderForRefund instanceof Order) {
                        $activeSummary = $this->activeRefundSummaryForOrder($orderForRefund);
                        $priorActiveRefundCount = $activeSummary['count'];
                        $effectiveRefundType = $priorActiveRefundCount === 0
                            && bccomp(
                                $amount,
                                BcMath::round((string) $orderForRefund->grand_total, BcMath::MONEY_SCALE),
                                BcMath::MONEY_SCALE,
                            ) === 0
                            ? PaymentRefund::TYPE_FULL
                            : PaymentRefund::TYPE_PARTIAL;
                    }
                }

                $uuid = (string) Str::uuid();
                $refundKey = 'RF-'.strtoupper(substr(str_replace('-', '', $uuid), 0, 28));

                $refund = PaymentRefund::query()->create([
                    'uuid' => $uuid,
                    'outlet_id' => $outletId,
                    'payment_intent_id' => $intent->id,
                    'order_payment_id' => $leg instanceof OrderPayment ? (int) $leg->id : null,
                    'order_id' => $orderId,
                    'provider' => $intent->provider,
                    'refund_type' => $refundType,
                    'amount' => $amount,
                    'reason' => trim((string) $data['reason']),
                    'status' => PaymentRefund::STATUS_REQUESTED,
                    'resolution_mode' => null,
                    'refund_key' => $refundKey,
                    'idempotency_key' => $key,
                    'request_fingerprint' => $fingerprint,
                    'requested_by_user_id' => (string) $actor->getAuthIdentifier(),
                ]);

                foreach ($items as $item) {
                    PaymentRefundItem::query()->create([
                        'payment_refund_id' => $refund->id,
                        'order_item_id' => $item['order_item_id'],
                        'quantity' => $item['quantity'],
                        'amount' => $item['amount'],
                    ]);
                }

                if ($restockRequests !== [] && $orderForRefund instanceof Order) {
                    $plans = $this->restocks->preparePlans(
                        $orderForRefund,
                        $restockRequests,
                        $items,
                        $effectiveRefundType,
                        $amount,
                        $priorActiveRefundCount,
                    );
                    $this->restocks->createItems($orderForRefund, $plans, (int) $refund->id, $actor);
                }

                return new PaymentRefundCreationResult($refund->load('items'), replayed: false);
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existing = PaymentRefund::query()->where('idempotency_key', $key)->first();

                if ($existing instanceof PaymentRefund) {
                    return $this->replay($existing, $fingerprint, $outletId);
                }
            }

            throw $exception;
        }

        if ($result->replayed || $result->refund->status !== PaymentRefund::STATUS_REQUESTED) {
            return $result;
        }

        return new PaymentRefundCreationResult($this->dispatchNewRefund($result->refund->id), replayed: false);
    }

    /**
     * Create a cross-method refund for an order with per-leg allocations
     * (PRD-SR-PAY-002 §4.4, DL-MIX1-06). Gateway (QRIS) allocations use the
     * existing async Midtrans refund flow; manual (cash/EDC) legs settle
     * synchronously as immutable manual refund records.
     *
     * @param  array<string, mixed>  $data
     * @return array{refunds: list<PaymentRefund>, replayed: bool}
     */
    public function createForOrder(
        int $outletId,
        int $orderId,
        array $data,
        string $idempotencyKey,
        User $actor,
    ): array {
        $key = IdempotencyKey::normalize($idempotencyKey);
        $fingerprint = $this->orderRequestFingerprint($orderId, $data);
        $restockRequests = [];

        if ($this->restocks->hasRestockRequest($data)) {
            $this->restocks->assertActorMayRestock($actor);
            $restockRequests = $this->restocks->parseRequests($data);
        }

        $existingRows = PaymentRefund::query()
            ->where('idempotency_key', $key)
            ->get();

        if ($existingRows->isNotEmpty()) {
            return $this->replayOrderRefunds($existingRows->all(), $fingerprint, $outletId, $orderId);
        }

        try {
            $createdIds = DB::transaction(function () use ($outletId, $orderId, $data, $key, $fingerprint, $actor, $restockRequests): array {
                $this->lockOutletAndActor($outletId, $actor);

                $order = Order::query()
                    ->where('outlet_id', $outletId)
                    ->whereKey($orderId)
                    ->lockForUpdate()
                    ->first();

                if (! $order instanceof Order) {
                    throw (new ModelNotFoundException)->setModel(Order::class, [$orderId]);
                }

                $replayRows = PaymentRefund::query()
                    ->where('order_id', $order->id)
                    ->where('request_fingerprint', $fingerprint)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($replayRows->isNotEmpty() && $replayRows->contains(fn (PaymentRefund $row): bool => (string) $row->idempotency_key === $key)) {
                    return $replayRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                }

                if ($order->status !== Order::STATUS_COMPLETED) {
                    throw PaymentRefundConflictException::invalidState();
                }

                $reason = trim((string) ($data['reason'] ?? ''));

                if ($reason === '') {
                    throw ValidationException::withMessages(['reason' => ['A refund reason is required.']]);
                }

                $amount = BcMath::round((string) ($data['amount'] ?? '0'), BcMath::MONEY_SCALE);

                if (bccomp($amount, '0', BcMath::MONEY_SCALE) <= 0) {
                    throw ValidationException::withMessages(['amount' => ['The refund amount must be greater than zero.']]);
                }

                /** @var Collection<int, OrderPayment> $payments */
                $payments = OrderPayment::query()
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $activePayments = $payments
                    ->where('status', OrderPayment::STATUS_POSTED)
                    ->values();

                if ($activePayments->isEmpty()) {
                    throw PaymentRefundConflictException::invalidState();
                }

                $orderActiveRefunds = $this->activeRefundSummaryForOrder($order);
                $existingActiveRefundTotal = $orderActiveRefunds['total'];
                $existingActiveRefundCount = $orderActiveRefunds['count'];
                $inputRefundType = (string) ($data['refund_type'] ?? PaymentRefund::TYPE_PARTIAL);
                $orderGrandTotal = BcMath::round((string) $order->grand_total, BcMath::MONEY_SCALE);
                $remainingRefundable = BcMath::round(
                    bcsub($orderGrandTotal, $existingActiveRefundTotal, BcMath::SCALE),
                    BcMath::MONEY_SCALE,
                );

                if ($inputRefundType === PaymentRefund::TYPE_FULL
                    && bccomp($amount, $remainingRefundable, BcMath::MONEY_SCALE) !== 0) {
                    throw PaymentGatewayValidationException::fullRefundAmountMismatch();
                }

                $effectiveRefundType = $existingActiveRefundCount === 0
                    && bccomp($amount, $orderGrandTotal, BcMath::MONEY_SCALE) === 0
                    ? PaymentRefund::TYPE_FULL
                    : PaymentRefund::TYPE_PARTIAL;

                $rawAllocations = is_array($data['allocations'] ?? null) ? $data['allocations'] : [];

                if ($rawAllocations === []) {
                    if ($activePayments->count() > 1) {
                        throw ValidationException::withMessages([
                            'allocations' => ['A multi-tender refund requires per-payment allocations.'],
                        ]);
                    }

                    $rawAllocations = [[
                        'payment_id' => (int) $activePayments->first()->id,
                        'amount' => $amount,
                    ]];
                }

                $allocations = [];
                $allocationSum = '0';

                foreach ($rawAllocations as $raw) {
                    if (! is_array($raw)) {
                        throw ValidationException::withMessages(['allocations' => ['Each allocation must be an object.']]);
                    }

                    $paymentId = (int) ($raw['payment_id'] ?? $raw['order_payment_id'] ?? 0);
                    $allocated = BcMath::round((string) ($raw['amount'] ?? '0'), BcMath::MONEY_SCALE);

                    if ($paymentId <= 0 || bccomp($allocated, '0', BcMath::MONEY_SCALE) <= 0) {
                        throw ValidationException::withMessages(['allocations' => ['Each allocation requires a valid payment_id and positive amount.']]);
                    }

                    if (isset($allocations[$paymentId])) {
                        throw ValidationException::withMessages(['allocations' => ['Each payment leg may only appear once per refund.']]);
                    }

                    /** @var OrderPayment|null $leg */
                    $leg = $activePayments->firstWhere('id', $paymentId);

                    if (! $leg instanceof OrderPayment) {
                        throw ValidationException::withMessages(['allocations' => ['Each allocated payment must be an active leg of this order.']]);
                    }

                    $legRefunded = PaymentRefund::query()
                        ->where('order_payment_id', $leg->id)
                        ->whereIn('status', self::ACTIVE_REFUND_STATUSES)
                        ->selectRaw('COALESCE(SUM(amount), 0) as total')
                        ->value('total');
                    $legRefunded = BcMath::round((string) ($legRefunded ?? '0'), BcMath::MONEY_SCALE);
                    $cap = BcMath::round((string) ($leg->applied_amount ?: $leg->amount), BcMath::MONEY_SCALE);

                    if (bccomp(bcadd($legRefunded, $allocated, BcMath::MONEY_SCALE), $cap, BcMath::MONEY_SCALE) > 0) {
                        throw PaymentRefundConflictException::exceedsAmount();
                    }

                    $allocations[$paymentId] = [
                        'payment' => $leg,
                        'amount' => $allocated,
                    ];
                    $allocationSum = bcadd($allocationSum, $allocated, BcMath::SCALE);
                }

                if (bccomp(BcMath::round($allocationSum, BcMath::MONEY_SCALE), $amount, BcMath::MONEY_SCALE) !== 0) {
                    throw ValidationException::withMessages([
                        'allocations' => ['The sum of allocations must equal the refund amount.'],
                    ]);
                }

                $items = $this->normalizeOrderItems($data['items'] ?? [], $amount, $order);
                $plans = $this->restocks->preparePlans(
                    $order,
                    $restockRequests,
                    $items,
                    $effectiveRefundType,
                    $amount,
                    $existingActiveRefundCount,
                );

                $createdIds = [];
                $gatewayRefundIds = [];
                $itemsAttached = false;
                $rowIndex = 0;

                foreach ($allocations as $paymentId => $allocation) {
                    /** @var OrderPayment $leg */
                    $leg = $allocation['payment'];
                    $allocated = $allocation['amount'];
                    $rowKey = $rowIndex === 0 ? $key : $this->derivedRefundIdempotencyKey($key, (int) $paymentId);
                    $rowType = bccomp($allocated, BcMath::round((string) ($leg->applied_amount ?: $leg->amount), BcMath::MONEY_SCALE), BcMath::MONEY_SCALE) === 0
                        ? PaymentRefund::TYPE_FULL
                        : PaymentRefund::TYPE_PARTIAL;
                    $uuid = (string) Str::uuid();
                    $refundKey = 'RF-'.strtoupper(substr(str_replace('-', '', $uuid), 0, 28));

                    if ($leg->payment_intent_id !== null && in_array($leg->payment_method, [
                        OrderPayment::METHOD_QRIS,
                        OrderPayment::METHOD_VA,
                        OrderPayment::METHOD_EWALLET,
                        OrderPayment::METHOD_CARD_3DS,
                    ], true)) {
                        $intent = PaymentIntent::query()->whereKey($leg->payment_intent_id)->lockForUpdate()->first();

                        if (! $intent instanceof PaymentIntent) {
                            throw PaymentIntentConflictException::invalidIntentState();
                        }

                        $refund = PaymentRefund::query()->create([
                            'uuid' => $uuid,
                            'outlet_id' => $outletId,
                            'payment_intent_id' => $intent->id,
                            'order_payment_id' => $leg->id,
                            'order_id' => $order->id,
                            'provider' => $intent->provider,
                            'refund_type' => $rowType,
                            'amount' => $allocated,
                            'reason' => $reason,
                            'status' => PaymentRefund::STATUS_REQUESTED,
                            'resolution_mode' => null,
                            'refund_key' => $refundKey,
                            'idempotency_key' => $rowKey,
                            'request_fingerprint' => $fingerprint,
                            'requested_by_user_id' => (string) $actor->getAuthIdentifier(),
                        ]);
                    } else {
                        $manualReference = trim((string) ($data['manual_reference'] ?? $data['reference'] ?? ''));
                        if ($manualReference === '') {
                            $manualReference = 'MANUAL-'.$refundKey;
                        }

                        $manualProvider = $leg->payment_method === OrderPayment::METHOD_CASH
                            ? 'manual'
                            : ($leg->provider === OrderPayment::PROVIDER_MANUAL ? 'manual' : (string) $leg->provider);

                        $refund = PaymentRefund::query()->create([
                            'uuid' => $uuid,
                            'outlet_id' => $outletId,
                            'payment_intent_id' => null,
                            'order_payment_id' => $leg->id,
                            'order_id' => $order->id,
                            'provider' => $manualProvider,
                            'refund_type' => $rowType,
                            'amount' => $allocated,
                            'reason' => $reason,
                            'status' => PaymentRefund::STATUS_SUCCEEDED,
                            'resolution_mode' => PaymentRefund::RESOLUTION_MANUAL,
                            'refund_key' => $refundKey,
                            'idempotency_key' => $rowKey,
                            'request_fingerprint' => $fingerprint,
                            'requested_by_user_id' => (string) $actor->getAuthIdentifier(),
                            'manual_reference' => mb_substr($manualReference, 0, 128),
                            'manual_settled_at' => now(),
                            'manual_settled_by_user_id' => (string) $actor->getAuthIdentifier(),
                            'manual_note' => isset($data['manual_note']) ? mb_substr(trim((string) $data['manual_note']), 0, 255) : null,
                            'succeeded_at' => now(),
                            'last_synced_at' => now(),
                        ]);
                    }

                    if ($refund->provider !== PaymentRefund::PROVIDER_MANUAL) {
                        $gatewayRefundIds[] = (int) $refund->id;
                    }

                    if (! $itemsAttached) {
                        foreach ($items as $item) {
                            PaymentRefundItem::query()->create([
                                'payment_refund_id' => $refund->id,
                                'order_item_id' => $item['order_item_id'],
                                'quantity' => $item['quantity'],
                                'amount' => $item['amount'],
                            ]);
                        }
                        $itemsAttached = true;
                    }

                    $createdIds[] = (int) $refund->id;
                    $rowIndex++;
                }

                if ($plans !== []) {
                    $targetRefundId = $gatewayRefundIds[0] ?? $createdIds[0];
                    $targetRefund = PaymentRefund::query()->findOrFail($targetRefundId);
                    $restockItems = $this->restocks->createItems($order, $plans, (int) $targetRefundId, $actor);

                    if ($targetRefund->provider === PaymentRefund::PROVIDER_MANUAL) {
                        foreach ($restockItems as $restockItem) {
                            $this->restocks->executePosted($restockItem, $actor);
                        }
                    }
                }

                return $createdIds;
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existingRows = PaymentRefund::query()->where('idempotency_key', $key)->get();

                if ($existingRows->isNotEmpty()) {
                    return $this->replayOrderRefunds($existingRows->all(), $fingerprint, $outletId, $orderId);
                }
            }

            throw $exception;
        }

        $refunds = PaymentRefund::query()->whereIn('id', $createdIds)->orderBy('id')->get()->all();
        $result = [];

        foreach ($refunds as $refund) {
            if ($refund->provider !== PaymentRefund::PROVIDER_MANUAL
                && $refund->status === PaymentRefund::STATUS_REQUESTED) {
                $refund = $this->dispatchNewRefund((int) $refund->id);
            }

            $result[] = $refund->load(['items', 'paymentIntent', 'orderPayment']);
        }

        return ['refunds' => $result, 'replayed' => false];
    }

    /**
     * Order-level item refund validation (shared by allocation batches).
     *
     * @return list<array{order_item_id: int, quantity: int, amount: string}>
     */
    private function normalizeOrderItems(mixed $rawItems, string $refundAmount, Order $order): array
    {
        if (! is_array($rawItems) || $rawItems === []) {
            return [];
        }

        $normalized = [];
        $sum = '0';
        $quantities = [];

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(['items' => ['Each refund item must be an object.']]);
            }

            $orderItemId = (int) ($item['order_item_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            $amount = BcMath::round((string) ($item['amount'] ?? '0'), BcMath::MONEY_SCALE);

            if ($orderItemId <= 0 || $quantity <= 0 || bccomp($amount, '0', BcMath::MONEY_SCALE) <= 0) {
                throw ValidationException::withMessages([
                    'items' => ['Each refund item requires a valid order_item_id, positive quantity and positive amount.'],
                ]);
            }

            if (isset($quantities[$orderItemId])) {
                throw ValidationException::withMessages(['items' => ['Each order_item_id may only appear once per refund.']]);
            }

            $quantities[$orderItemId] = $quantity;
            $normalized[] = [
                'order_item_id' => $orderItemId,
                'quantity' => $quantity,
                'amount' => $amount,
            ];
            $sum = bcadd($sum, $amount, BcMath::SCALE);
        }

        if (bccomp(BcMath::round($sum, BcMath::MONEY_SCALE), $refundAmount, BcMath::MONEY_SCALE) !== 0) {
            throw ValidationException::withMessages([
                'items' => ['The sum of refund item amounts must equal the refund amount.'],
            ]);
        }

        $orderItems = OrderItem::query()
            ->where('order_id', $order->id)
            ->whereIn('id', array_keys($quantities))
            ->get()
            ->keyBy('id');

        if ($orderItems->count() !== count($quantities)) {
            throw ValidationException::withMessages(['items' => ['Each refund item must belong to the order.']]);
        }

        $alreadyRefunded = DB::table('payment_refund_items as i')
            ->join('payment_refunds as r', 'r.id', '=', 'i.payment_refund_id')
            ->where('r.order_id', $order->id)
            ->whereIn('r.status', self::ACTIVE_REFUND_STATUSES)
            ->whereIn('i.order_item_id', array_keys($quantities))
            ->groupBy('i.order_item_id')
            ->selectRaw('i.order_item_id, SUM(i.quantity) as quantity')
            ->pluck('quantity', 'order_item_id');

        foreach ($normalized as $item) {
            /** @var OrderItem $orderItem */
            $orderItem = $orderItems->get($item['order_item_id']);
            $existingQty = (int) ($alreadyRefunded[$item['order_item_id']] ?? 0);

            if ($existingQty + $item['quantity'] > (int) $orderItem->quantity) {
                throw PaymentRefundConflictException::itemExceedsQuantity();
            }
        }

        return $normalized;
    }

    /**
     * @param  list<PaymentRefund>  $rows
     * @return array{refunds: list<PaymentRefund>, replayed: bool}
     */
    private function replayOrderRefunds(array $rows, string $fingerprint, int $outletId, int $orderId): array
    {
        $first = $rows[0];

        if ((int) $first->outlet_id !== $outletId
            || (int) $first->order_id !== $orderId
            || ! hash_equals((string) $first->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        $firstKey = (string) $first->idempotency_key;
        $expectedKeys = [$firstKey];
        $orderPayments = OrderPayment::query()->where('order_id', $orderId)->pluck('id')->all();

        foreach ($orderPayments as $paymentId) {
            $expectedKeys[] = $this->derivedRefundIdempotencyKey($firstKey, (int) $paymentId);
        }

        $all = PaymentRefund::query()
            ->whereIn('idempotency_key', $expectedKeys)
            ->where('order_id', $orderId)
            ->where('request_fingerprint', $fingerprint)
            ->orderBy('id')
            ->get()
            ->all();

        return [
            'refunds' => array_map(
                static fn (PaymentRefund $refund): PaymentRefund => $refund->load(['items', 'paymentIntent', 'orderPayment']),
                $all,
            ),
            'replayed' => true,
        ];
    }

    private function derivedRefundIdempotencyKey(string $requestKey, int $paymentId): string
    {
        $hex = md5('selarasa-refund:'.$requestKey.':'.$paymentId);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-5'.substr($hex, 13, 3)
            .'-a'.substr($hex, 17, 3).'-'.substr($hex, 20, 12);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function orderRequestFingerprint(int $orderId, array $data): string
    {
        $allocations = is_array($data['allocations'] ?? null) ? $data['allocations'] : [];
        $normalizedAllocations = [];

        foreach ($allocations as $allocation) {
            if (! is_array($allocation)) {
                continue;
            }

            $normalizedAllocations[] = [
                'payment_id' => (int) ($allocation['payment_id'] ?? $allocation['order_payment_id'] ?? 0),
                'amount' => BcMath::round((string) ($allocation['amount'] ?? '0'), BcMath::MONEY_SCALE),
            ];
        }

        usort($normalizedAllocations, static fn (array $left, array $right): int => $left['payment_id'] <=> $right['payment_id']);

        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $normalizedItems = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $normalizedItems[] = [
                'order_item_id' => (int) ($item['order_item_id'] ?? 0),
                'quantity' => (int) ($item['quantity'] ?? 0),
                'amount' => BcMath::round((string) ($item['amount'] ?? '0'), BcMath::MONEY_SCALE),
            ];
        }

        usort($normalizedItems, static fn (array $left, array $right): int => $left['order_item_id'] <=> $right['order_item_id']);

        $restockItems = is_array($data['restock_items'] ?? null) ? $data['restock_items'] : [];
        $normalizedRestock = [];

        foreach ($restockItems as $row) {
            if (! is_array($row)) {
                continue;
            }

            $normalizedRestock[] = [
                'order_item_id' => (int) ($row['order_item_id'] ?? 0),
                'quantity' => (int) ($row['quantity'] ?? $row['restock_qty'] ?? 0),
            ];
        }

        usort($normalizedRestock, static fn (array $left, array $right): int => $left['order_item_id'] <=> $right['order_item_id']);

        return RequestFingerprint::make([
            'order_id' => $orderId,
            'refund_type' => (string) ($data['refund_type'] ?? ''),
            'amount' => BcMath::round((string) ($data['amount'] ?? '0'), BcMath::MONEY_SCALE),
            'reason' => trim((string) ($data['reason'] ?? '')),
            'allocations' => $normalizedAllocations,
            'items' => $normalizedItems,
            'restock_items' => $normalizedRestock,
        ]);
    }

    public function resolveManual(
        int $outletId,
        string $refundUuid,
        array $data,
        User $actor,
    ): PaymentRefund {
        $preview = PaymentRefund::query()
            ->where('outlet_id', $outletId)
            ->where('uuid', $refundUuid)
            ->first();

        if (! $preview instanceof PaymentRefund) {
            throw (new ModelNotFoundException)->setModel(PaymentRefund::class, [$refundUuid]);
        }

        $settledAt = CarbonImmutable::parse((string) $data['manual_settled_at']);

        return DB::transaction(function () use ($outletId, $preview, $data, $actor, $settledAt): PaymentRefund {
            $this->lockOutletAndActor($outletId, $actor);

            $intent = PaymentIntent::query()
                ->whereKey($preview->payment_intent_id)
                ->lockForUpdate()
                ->firstOrFail();

            $refund = PaymentRefund::query()->whereKey($preview->id)->lockForUpdate()->firstOrFail();

            if ($refund->status !== PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED) {
                throw PaymentRefundConflictException::invalidState();
            }

            $refund->status = PaymentRefund::STATUS_SUCCEEDED;
            $refund->resolution_mode = PaymentRefund::RESOLUTION_MANUAL;
            $refund->manual_reference = trim((string) $data['manual_reference']);
            $refund->manual_settled_at = Carbon::instance($settledAt);
            $refund->manual_settled_by_user_id = (string) $actor->getAuthIdentifier();
            $refund->manual_note = isset($data['manual_note']) && trim((string) $data['manual_note']) !== ''
                ? trim((string) $data['manual_note'])
                : null;
            $refund->succeeded_at = Carbon::instance($settledAt);
            $refund->last_synced_at = now();
            $refund->save();

            $this->restocks->postPendingForRefund((int) $refund->id, $actor);

            return $refund->fresh()->load(['items', 'paymentIntent', 'orderPayment']);
        });
    }

    public function resolveUnsettled(
        int $outletId,
        string $intentUuid,
        ?string $note,
        User $actor,
    ): PaymentIntent {
        $preview = PaymentIntent::query()
            ->where('outlet_id', $outletId)
            ->where('uuid', $intentUuid)
            ->first();

        if (! $preview instanceof PaymentIntent) {
            throw (new ModelNotFoundException)->setModel(PaymentIntent::class, [$intentUuid]);
        }

        return DB::transaction(function () use ($outletId, $preview, $note, $actor): PaymentIntent {
            $this->lockOutletAndActor($outletId, $actor);

            /** @var PaymentIntent $intent */
            $intent = PaymentIntent::query()->whereKey($preview->id)->lockForUpdate()->firstOrFail();

            /** @var Collection<int, PaymentRefund> $refunds */
            $refunds = PaymentRefund::query()
                ->where('payment_intent_id', $intent->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($intent->status !== PaymentIntent::STATUS_CAPTURED_UNSETTLED
                || $intent->unsettled_resolved_at !== null) {
                throw PaymentRefundConflictException::invalidState();
            }

            $trimmedNote = $note !== null ? trim($note) : '';

            if ($this->refundStatus($intent, $refunds) !== 'refunded' && $trimmedNote === '') {
                throw PaymentRefundConflictException::invalidState();
            }

            $intent->unsettled_resolved_at = now();
            $intent->unsettled_resolved_by_user_id = (string) $actor->getAuthIdentifier();
            $intent->unsettled_resolution_note = $trimmedNote !== '' ? $trimmedNote : null;
            $intent->version = (int) $intent->version + 1;
            $intent->save();

            return $intent->fresh()->load('refunds');
        });
    }

    /**
     * Crash recovery for `payment:refunds:sync` (PRD-SR-PAY-003 §9.3, §12).
     * Returns the number of refund rows observed.
     */
    public function syncDueRefunds(): int
    {
        $staleSeconds = max(1, (int) config('payments.refunds.stale_requested_seconds', 60));
        $staleCutoff = now()->subSeconds($staleSeconds);

        $ids = PaymentRefund::query()
            ->where(function ($query) use ($staleCutoff): void {
                $query->where('status', PaymentRefund::STATUS_PROCESSING)
                    ->orWhere(function ($requested) use ($staleCutoff): void {
                        $requested->where('status', PaymentRefund::STATUS_REQUESTED)
                            ->where('updated_at', '<=', $staleCutoff);
                    });
            })
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $processed = 0;

        foreach ($ids as $id) {
            if ($this->syncOne((int) $id, $staleCutoff)) {
                $processed++;
            }
        }

        return $processed;
    }

    private function syncOne(int $refundId, Carbon $staleCutoff): bool
    {
        $preview = PaymentRefund::query()->whereKey($refundId)->first();

        if (! $preview instanceof PaymentRefund) {
            return false;
        }

        $claimed = DB::transaction(function () use ($preview, $staleCutoff): ?PaymentRefund {
            PaymentIntent::query()->whereKey($preview->payment_intent_id)->lockForUpdate()->first();

            $refund = PaymentRefund::query()->whereKey($preview->id)->lockForUpdate()->first();

            if (! $refund instanceof PaymentRefund) {
                return null;
            }

            if ($refund->status === PaymentRefund::STATUS_PROCESSING) {
                return $refund;
            }

            if ($refund->status === PaymentRefund::STATUS_REQUESTED && $refund->updated_at <= $staleCutoff) {
                $refund->status = PaymentRefund::STATUS_PROCESSING;
                $refund->save();

                return $refund->fresh();
            }

            return null;
        });

        if (! $claimed instanceof PaymentRefund) {
            return false;
        }

        $intent = PaymentIntent::query()->find($claimed->payment_intent_id);

        if (! $intent instanceof PaymentIntent) {
            return false;
        }

        $status = $this->safeFetchRefundStatus($intent, $claimed);

        if ($status->status === RefundResult::STATUS_SUCCEEDED
            || $status->status === RefundResult::STATUS_FAILED
            || $status->status === RefundResult::STATUS_MANUAL_REFUND_REQUIRED) {
            $this->applyProviderResult($claimed->id, $status, incrementSync: true);

            return true;
        }

        if ($status->status === RefundResult::STATUS_NOT_FOUND) {
            if ($this->supportsIdempotentRefundRetry($intent)) {
                $retry = $this->safeRefundRequest($intent, $claimed);
                $this->applyProviderResult($claimed->id, $retry, incrementSync: true);

                return true;
            }

            $this->applySyncObservation($claimed->id, new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                failureCode: 'refund_not_found_no_idempotent_retry',
                failureMessage: 'Refund not found at provider and idempotent retry is not supported; keep processing.',
            ));

            return true;
        }

        $this->applySyncObservation($claimed->id, $status);

        return true;
    }

    private function dispatchNewRefund(int $refundId): PaymentRefund
    {
        $refund = PaymentRefund::query()->find($refundId);

        if (! $refund instanceof PaymentRefund || $refund->status !== PaymentRefund::STATUS_REQUESTED) {
            return $refund ?? PaymentRefund::query()->findOrFail($refundId);
        }

        $intent = PaymentIntent::query()->find($refund->payment_intent_id);

        if (! $intent instanceof PaymentIntent) {
            return $refund;
        }

        if ($intent->payment_method === PaymentIntent::METHOD_VA) {
            $manual = $this->markManualRequiredWithoutCall(
                $refundId,
                'va_refund_manual',
                'Virtual Account refunds are routed to manual bank transfer by the finance team.',
            );

            $this->recordManualRefundRouted($intent, $manual);

            return $manual;
        }

        if ($intent->payment_method === PaymentIntent::METHOD_QRIS
            && $refund->refund_type === PaymentRefund::TYPE_PARTIAL
            && ! $this->gateway->supportsPartialRefundApi($intent->credential_profile_key, $this->acquirerFor($intent->credential_profile_key))) {
            return $this->markManualRequiredWithoutCall($refundId, 'partial_refund_unsupported', 'The acquirer does not support partial refunds through the API.');
        }

        $processing = $this->markProcessing($refundId);

        if (! $processing instanceof PaymentRefund) {
            return PaymentRefund::query()->findOrFail($refundId);
        }

        $result = $this->safeRefundRequest($intent, $processing);

        if ($intent->payment_method === PaymentIntent::METHOD_EWALLET) {
            $result = $this->normalizeEwalletRefundResult($result);
        }

        return $this->applyProviderResult($refundId, $result, incrementSync: false);
    }

    private function markProcessing(int $refundId): ?PaymentRefund
    {
        $preview = PaymentRefund::query()->whereKey($refundId)->first();

        if (! $preview instanceof PaymentRefund) {
            return null;
        }

        return DB::transaction(function () use ($preview): ?PaymentRefund {
            PaymentIntent::query()->whereKey($preview->payment_intent_id)->lockForUpdate()->first();

            $refund = PaymentRefund::query()->whereKey($preview->id)->lockForUpdate()->first();

            if (! $refund instanceof PaymentRefund || $refund->status !== PaymentRefund::STATUS_REQUESTED) {
                return null;
            }

            $refund->status = PaymentRefund::STATUS_PROCESSING;
            $refund->save();

            return $refund->fresh();
        });
    }

    private function markManualRequiredWithoutCall(int $refundId, string $code, string $message): PaymentRefund
    {
        $preview = PaymentRefund::query()->whereKey($refundId)->first();

        if (! $preview instanceof PaymentRefund) {
            return PaymentRefund::query()->findOrFail($refundId);
        }

        return DB::transaction(function () use ($preview, $code, $message): PaymentRefund {
            PaymentIntent::query()->whereKey($preview->payment_intent_id)->lockForUpdate()->first();

            $refund = PaymentRefund::query()->whereKey($preview->id)->lockForUpdate()->firstOrFail();

            if ($refund->status !== PaymentRefund::STATUS_REQUESTED) {
                return $refund->fresh();
            }

            $refund->status = PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED;
            $refund->resolution_mode = null;
            $refund->failure_code = $code;
            $refund->failure_message = $message;
            $refund->last_synced_at = now();
            $refund->save();

            return $refund->fresh();
        });
    }

    private function applyProviderResult(int $refundId, RefundResult $result, bool $incrementSync): PaymentRefund
    {
        $preview = PaymentRefund::query()->whereKey($refundId)->first();

        if (! $preview instanceof PaymentRefund) {
            return PaymentRefund::query()->findOrFail($refundId);
        }

        return DB::transaction(function () use ($preview, $result, $incrementSync): PaymentRefund {
            PaymentIntent::query()->whereKey($preview->payment_intent_id)->lockForUpdate()->first();

            $refund = PaymentRefund::query()->whereKey($preview->id)->lockForUpdate()->firstOrFail();

            if (! in_array($refund->status, [
                PaymentRefund::STATUS_REQUESTED,
                PaymentRefund::STATUS_PROCESSING,
            ], true)) {
                return $refund->fresh();
            }

            if ($incrementSync) {
                $refund->sync_attempts = (int) $refund->sync_attempts + 1;
                $refund->last_synced_at = now();
            }

            switch ($result->status) {
                case RefundResult::STATUS_SUCCEEDED:
                    $refund->status = PaymentRefund::STATUS_SUCCEEDED;
                    $refund->resolution_mode = PaymentRefund::RESOLUTION_API;
                    $refund->succeeded_at = now();
                    $refund->failure_code = null;
                    $refund->failure_message = null;

                    if ($refund->provider_refund_id === null
                        && $result->providerRefundId !== null
                        && $result->providerRefundId !== '') {
                        $refund->provider_refund_id = $result->providerRefundId;
                    }
                    break;

                case RefundResult::STATUS_FAILED:
                    $refund->status = PaymentRefund::STATUS_FAILED;
                    $refund->resolution_mode = null;
                    $refund->failure_code = $result->failureCode ?? 'provider_refund_failed';
                    $refund->failure_message = $result->failureMessage ?? 'The provider rejected the refund.';
                    break;

                case RefundResult::STATUS_MANUAL_REFUND_REQUIRED:
                    $refund->status = PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED;
                    $refund->resolution_mode = null;
                    $refund->failure_code = $result->failureCode ?? 'manual_refund_required';
                    $refund->failure_message = $result->failureMessage ?? 'The refund must be completed manually at the provider.';
                    break;

                default:
                    $refund->status = PaymentRefund::STATUS_PROCESSING;
                    $refund->resolution_mode = null;
                    $refund->failure_code = $result->failureCode;
                    $refund->failure_message = $result->failureMessage;

                    if ($refund->provider_refund_id === null
                        && $result->providerRefundId !== null
                        && $result->providerRefundId !== '') {
                        $refund->provider_refund_id = $result->providerRefundId;
                    }
                    break;
            }

            $refund->save();

            $manualIntent = PaymentIntent::query()->find($refund->payment_intent_id);

            if ($refund->status === PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED
                && $manualIntent instanceof PaymentIntent
                && $manualIntent->payment_method === PaymentIntent::METHOD_EWALLET) {
                $this->recordManualRefundRouted($manualIntent, $refund, 'ewallet_refund_manual');
            }

            if ($refund->status === PaymentRefund::STATUS_SUCCEEDED) {
                $this->restocks->postPendingForRefund((int) $refund->id);
            } elseif ($refund->status === PaymentRefund::STATUS_FAILED) {
                $this->restocks->cancelForFailedRefund((int) $refund->id);
            }

            return $refund->fresh();
        });
    }

    private function normalizeEwalletRefundResult(RefundResult $result): RefundResult
    {
        if ($result->status === RefundResult::STATUS_MANUAL_REFUND_REQUIRED) {
            return $result;
        }

        // Network errors and 5xx/timeout outcomes stay processing so we never
        // trigger a double refund. Only explicit non-retryable rejections map
        // to manual_refund_required for e-wallet refunds.
        if ($result->status !== RefundResult::STATUS_FAILED) {
            return $result;
        }

        return new RefundResult(
            status: RefundResult::STATUS_MANUAL_REFUND_REQUIRED,
            providerRefundId: $result->providerRefundId,
            failureCode: $result->failureCode ?? 'ewallet_refund_manual_required',
            failureMessage: $result->failureMessage ?? 'The e-wallet refund requires manual processing.',
            sanitizedRawResponse: $result->sanitizedRawResponse,
        );
    }

    private function applySyncObservation(int $refundId, RefundResult $result): PaymentRefund
    {
        $preview = PaymentRefund::query()->whereKey($refundId)->first();

        if (! $preview instanceof PaymentRefund) {
            return PaymentRefund::query()->findOrFail($refundId);
        }

        return DB::transaction(function () use ($preview, $result): PaymentRefund {
            PaymentIntent::query()->whereKey($preview->payment_intent_id)->lockForUpdate()->first();

            $refund = PaymentRefund::query()->whereKey($preview->id)->lockForUpdate()->firstOrFail();

            if ($refund->status !== PaymentRefund::STATUS_PROCESSING) {
                return $refund->fresh();
            }

            $refund->sync_attempts = (int) $refund->sync_attempts + 1;
            $refund->last_synced_at = now();

            $slaHours = (int) config('payments.refunds.processing_sla_hours', 24);

            if ($slaHours > 0
                && $refund->created_at !== null
                && $refund->created_at->lessThanOrEqualTo(now()->subHours($slaHours))) {
                $refund->status = PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED;
                $refund->resolution_mode = null;
                $refund->failure_code = 'processing_sla_exceeded';
                $refund->failure_message = 'The refund stayed unconfirmed past the processing SLA; verify it manually at the provider.';
            } else {
                $refund->failure_code = $result->failureCode;
                $refund->failure_message = $result->failureMessage;

                if ($refund->provider_refund_id === null
                    && $result->providerRefundId !== null
                    && $result->providerRefundId !== '') {
                    $refund->provider_refund_id = $result->providerRefundId;
                }
            }

            $refund->save();

            return $refund->fresh();
        });
    }

    private function safeRefundRequest(PaymentIntent $intent, PaymentRefund $refund): RefundResult
    {
        $acquirer = $this->acquirerFor($intent->credential_profile_key);

        try {
            $request = new RefundRequest(
                merchantOrderId: $intent->merchant_order_id,
                refundKey: $refund->refund_key,
                amount: (string) $refund->amount,
                reason: (string) $refund->reason,
                credentialProfileKey: $intent->credential_profile_key,
                refundType: (string) $refund->refund_type,
                acquirer: $acquirer,
            );

            return $intent->payment_method === PaymentIntent::METHOD_QRIS
                ? $this->gateway->refund($request)
                : $this->remoteGateway->refund($request);
        } catch (Throwable $exception) {
            return new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                failureCode: 'provider_exception',
                failureMessage: mb_substr($exception->getMessage(), 0, 1000),
            );
        }
    }

    private function safeFetchRefundStatus(PaymentIntent $intent, PaymentRefund $refund): RefundResult
    {
        try {
            if ($intent->payment_method !== PaymentIntent::METHOD_QRIS) {
                return $this->remoteGateway->fetchRefundStatus(
                    $intent->merchant_order_id,
                    $refund->refund_key,
                    $refund->provider_refund_id,
                    $intent->credential_profile_key,
                );
            }

            return $this->gateway->fetchRefundStatus(
                $intent->merchant_order_id,
                $refund->refund_key,
                $refund->provider_refund_id,
                $intent->credential_profile_key,
            );
        } catch (Throwable $exception) {
            return new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                failureCode: 'provider_exception',
                failureMessage: mb_substr($exception->getMessage(), 0, 1000),
            );
        }
    }

    private function supportsIdempotentRefundRetry(PaymentIntent $intent): bool
    {
        if ($intent->payment_method !== PaymentIntent::METHOD_QRIS) {
            return false;
        }

        return $this->gateway->supportsIdempotentRefundRetry($intent->credential_profile_key);
    }

    private function recordManualRefundRouted(PaymentIntent $intent, PaymentRefund $refund, string $reason = 'va_refund_manual'): void
    {
        PaymentChannelEvent::query()->create([
            'outlet_id' => $intent->outlet_id,
            'payment_intent_id' => $intent->id,
            'payment_link_id' => $intent->payment_link_id,
            'order_id' => $intent->order_id,
            'event_type' => PaymentChannelEvent::TYPE_MANUAL_REFUND_ROUTED,
            'actor_id' => null,
            'payload' => [
                'payment_refund_uuid' => $refund->uuid,
                'payment_method' => $intent->payment_method,
                'channel_provider' => $intent->channel_provider,
                'reason' => $reason,
            ],
        ]);
    }

    private function acquirerFor(string $credentialProfileKey): ?string
    {
        $profiles = config('payments.profiles');
        $profile = is_array($profiles) ? ($profiles[$credentialProfileKey] ?? null) : null;
        $acquirer = is_array($profile) ? ($profile['acquirer'] ?? null) : null;

        return is_string($acquirer) && trim($acquirer) !== '' ? trim($acquirer) : null;
    }

    private function lockOutletAndActor(int $outletId, User $actor): void
    {
        Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();

        UserOutlet::query()
            ->where('outlet_id', $outletId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Active or succeeded refunds already recorded for an order across all
     * of its payment legs/intents. Amounts are immutable and order-level
     * writers hold the order lock; read the rows without locking them so the
     * gateway's payment_intents -> payment_refunds lock order is preserved.
     *
     * @return array{total: string, count: int}
     */
    private function activeRefundSummaryForOrder(Order $order): array
    {
        $paymentIds = OrderPayment::query()
            ->where('order_id', $order->id)
            ->pluck('id')
            ->all();

        $intentIds = PaymentIntent::query()
            ->where(function ($query) use ($order): void {
                $query->where('order_id', $order->id)
                    ->orWhere('settled_order_id', $order->id);
            })
            ->pluck('id')
            ->all();

        $refunds = PaymentRefund::query()
            ->whereIn('status', self::ACTIVE_REFUND_STATUSES)
            ->where(function ($query) use ($order, $paymentIds, $intentIds): void {
                $query->where('order_id', $order->id)
                    ->orWhereIn('order_payment_id', $paymentIds)
                    ->orWhereIn('payment_intent_id', $intentIds);
            })
            ->orderBy('id')
            ->get(['id', 'amount']);

        $total = '0.00';

        foreach ($refunds as $refund) {
            $total = BcMath::round(bcadd($total, (string) $refund->amount, BcMath::SCALE), BcMath::MONEY_SCALE);
        }

        return ['total' => $total, 'count' => $refunds->count()];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fingerprint(string $intentUuid, array $data): string
    {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        $normalizedItems = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $normalizedItems[] = [
                'order_item_id' => (int) ($item['order_item_id'] ?? 0),
                'quantity' => (int) ($item['quantity'] ?? 0),
                'amount' => BcMath::round((string) ($item['amount'] ?? '0'), BcMath::MONEY_SCALE),
            ];
        }

        usort($normalizedItems, static fn (array $left, array $right): int => $left['order_item_id'] <=> $right['order_item_id']);

        return RequestFingerprint::make([
            'intent_uuid' => $intentUuid,
            'refund_type' => (string) ($data['refund_type'] ?? ''),
            'amount' => BcMath::round((string) ($data['amount'] ?? '0'), BcMath::MONEY_SCALE),
            'reason' => trim((string) ($data['reason'] ?? '')),
            'items' => $normalizedItems,
        ]);
    }

    private function replay(PaymentRefund $existing, string $fingerprint, int $outletId): PaymentRefundCreationResult
    {
        if ((int) $existing->outlet_id !== $outletId
            || ! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        return new PaymentRefundCreationResult($existing->load('items'), replayed: true);
    }

    /**
     * @return list<array{order_item_id: int, quantity: int, amount: string}>
     */
    private function normalizeItems(mixed $rawItems, string $refundAmount, ?int $orderId, PaymentIntent $intent): array
    {
        if (! is_array($rawItems) || $rawItems === []) {
            return [];
        }

        if ($orderId === null) {
            throw ValidationException::withMessages([
                'items' => ['Refund items require a settled order.'],
            ]);
        }

        $normalized = [];
        $sum = '0';
        $quantities = [];

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(['items' => ['Each refund item must be an object.']]);
            }

            $orderItemId = (int) ($item['order_item_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            $amount = BcMath::round((string) ($item['amount'] ?? '0'), BcMath::MONEY_SCALE);

            if ($orderItemId <= 0 || $quantity <= 0 || bccomp($amount, '0', BcMath::MONEY_SCALE) <= 0) {
                throw ValidationException::withMessages([
                    'items' => ['Each refund item requires a valid order_item_id, positive quantity and positive amount.'],
                ]);
            }

            if (isset($quantities[$orderItemId])) {
                throw ValidationException::withMessages([
                    'items' => ['Each order_item_id may only appear once per refund.'],
                ]);
            }

            $quantities[$orderItemId] = $quantity;
            $normalized[] = [
                'order_item_id' => $orderItemId,
                'quantity' => $quantity,
                'amount' => $amount,
            ];
            $sum = bcadd($sum, $amount, BcMath::SCALE);
        }

        if (bccomp(BcMath::round($sum, BcMath::MONEY_SCALE), $refundAmount, BcMath::MONEY_SCALE) !== 0) {
            throw ValidationException::withMessages([
                'items' => ['The sum of refund item amounts must equal the refund amount.'],
            ]);
        }

        $orderItems = OrderItem::query()
            ->where('order_id', $orderId)
            ->whereIn('id', array_keys($quantities))
            ->get()
            ->keyBy('id');

        if ($orderItems->count() !== count($quantities)) {
            throw ValidationException::withMessages([
                'items' => ['Each refund item must belong to the settled order.'],
            ]);
        }

        $alreadyRefunded = DB::table('payment_refund_items as i')
            ->join('payment_refunds as r', 'r.id', '=', 'i.payment_refund_id')
            ->where('r.payment_intent_id', $intent->id)
            ->whereIn('r.status', self::ACTIVE_REFUND_STATUSES)
            ->whereIn('i.order_item_id', array_keys($quantities))
            ->groupBy('i.order_item_id')
            ->selectRaw('i.order_item_id, SUM(i.quantity) as quantity')
            ->pluck('quantity', 'order_item_id');

        foreach ($normalized as $item) {
            /** @var OrderItem $orderItem */
            $orderItem = $orderItems->get($item['order_item_id']);
            $existingQty = (int) ($alreadyRefunded[$item['order_item_id']] ?? 0);

            if ($existingQty + $item['quantity'] > (int) $orderItem->quantity) {
                throw PaymentRefundConflictException::itemExceedsQuantity();
            }
        }

        return $normalized;
    }

    /**
     * @param  Collection<int, PaymentRefund>  $refunds
     */
    private function refundStatus(PaymentIntent $intent, Collection $refunds): string
    {
        $succeeded = '0';
        $outstanding = '0';
        $hasManual = false;

        foreach ($refunds as $refund) {
            if ($refund->status === PaymentRefund::STATUS_SUCCEEDED) {
                $succeeded = bcadd($succeeded, (string) $refund->amount, BcMath::SCALE);
            } elseif (in_array($refund->status, [
                PaymentRefund::STATUS_REQUESTED,
                PaymentRefund::STATUS_PROCESSING,
                PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED,
            ], true)) {
                $outstanding = bcadd($outstanding, (string) $refund->amount, BcMath::SCALE);
                $hasManual = $hasManual || $refund->status === PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED;
            }
        }

        $captured = $intent->captured_amount !== null
            ? BcMath::round((string) $intent->captured_amount, BcMath::MONEY_SCALE)
            : '0.00';
        $succeeded = BcMath::round($succeeded, BcMath::MONEY_SCALE);
        $outstanding = BcMath::round($outstanding, BcMath::MONEY_SCALE);

        if (bccomp($succeeded, $captured, BcMath::MONEY_SCALE) === 0
            && bccomp($captured, '0', BcMath::MONEY_SCALE) > 0) {
            return 'refunded';
        }

        if (bccomp($succeeded, '0', BcMath::MONEY_SCALE) > 0) {
            return 'partially_refunded';
        }

        if ($hasManual) {
            return 'manual_refund_required';
        }

        if (bccomp($outstanding, '0', BcMath::MONEY_SCALE) > 0) {
            return 'processing';
        }

        return 'none';
    }
}
