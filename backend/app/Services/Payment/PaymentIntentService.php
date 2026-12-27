<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\GatewayClientInterface;
use App\DTOs\Order\CheckoutOrderItemData;
use App\DTOs\Payment\ChargeResult;
use App\DTOs\Payment\CreateChargeRequest;
use App\DTOs\Payment\CreatePaymentIntentData;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\PaymentIntentCreationResult;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PaymentGatewayValidationException;
use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\PaymentValidationException;
use App\Exceptions\ShiftNotOpenException;
use App\Exceptions\ShiftVersionConflictException;
use App\Models\CashierShift;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use App\Models\OutletSalesChannel;
use App\Models\PaymentIntent;
use App\Models\SalesChannel;
use App\Models\User;
use App\Services\Dining\EqualSplitAllocationService;
use App\Services\Dining\OpenBillConflictException;
use App\Services\Order\OrderCheckoutService;
use App\Services\Order\OrderPricingService;
use App\Support\BcMath;
use App\Support\IdempotencyKey;
use App\Support\OrderChannelConfigHash;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Dynamic QRIS payment intent lifecycle (PRD-SR-PAY-003 §7.2–§7.4):
 * TX A (short) -> provider HTTP call outside DB -> TX B (short).
 */
final class PaymentIntentService
{
    public function __construct(
        private readonly GatewayClientInterface $gateway,
        private readonly OrderCheckoutService $checkout,
        private readonly OrderPricingService $orderPricing,
        private readonly PaymentIntentSnapshotService $snapshots,
        private readonly PaymentIntentBlockerService $blocker,
        private readonly PaymentIntentCaptureService $captures,
        private readonly PaymentIntentSettlementService $settlement,
        private readonly EqualSplitAllocationService $equalSplit,
    ) {}

    public function create(
        CashierShift $shift,
        CreatePaymentIntentData $data,
        string $idempotencyKey,
        User $actor,
    ): PaymentIntentCreationResult {
        $key = IdempotencyKey::normalize($idempotencyKey);
        $actorId = (string) $actor->getAuthIdentifier();
        $outletId = (int) $shift->outlet_id;
        $fingerprint = $this->fingerprint($data, $outletId, (int) $shift->id, $actorId);

        $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

        if ($existing !== null) {
            return $this->replay($existing, $fingerprint);
        }

        try {
            $result = DB::transaction(function () use ($shift, $data, $key, $fingerprint, $actorId, $outletId): PaymentIntentCreationResult {
                $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();

                if (! $outlet instanceof Outlet) {
                    throw (new ModelNotFoundException)->setModel(Outlet::class, [$outletId]);
                }

                $lockedShift = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->first();

                if (! $lockedShift instanceof CashierShift
                    || $lockedShift->status !== CashierShift::STATUS_OPEN
                    || (string) $lockedShift->user_id !== $actorId) {
                    throw new ShiftNotOpenException;
                }

                if (! $outlet->is_active) {
                    throw new ConflictHttpException('outlet_inactive');
                }

                $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $fingerprint);
                }

                $settings = OutletPaymentSetting::query()->where('outlet_id', $outlet->id)->firstOrFail();
                [$provider, $profileKey, $expirySeconds] = $this->gatewayConfig($settings, $outlet);

                $expiresAt = now()->addSeconds($expirySeconds);
                $uuid = (string) Str::uuid();

                if ($data->sourceType === PaymentIntent::SOURCE_OPEN_BILL) {
                    $fields = $this->buildOpenBillFields($outlet, (int) $data->openBillId, (int) $data->expectedBillVersion);
                } else {
                    $fields = $this->buildDirectFields($outlet, $lockedShift, $data);
                }

                if (bccomp($fields['amount'], '0', BcMath::MONEY_SCALE) <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ['The payment intent amount must be greater than zero.'],
                    ]);
                }

                $intent = PaymentIntent::query()->create([
                    'uuid' => $uuid,
                    'outlet_id' => $outlet->id,
                    'cashier_shift_id' => $lockedShift->id,
                    'created_by_user_id' => $actorId,
                    'source_type' => $data->sourceType,
                    'is_shift_bound' => true,
                    'dispute_status' => 'none',
                    'open_bill_id' => $fields['open_bill_id'],
                    'open_bill_version' => $fields['open_bill_version'],
                    'settled_order_id' => null,
                    'provider' => $provider,
                    'credential_profile_key' => $profileKey,
                    'payment_method' => PaymentIntent::METHOD_QRIS,
                    'merchant_order_id' => $this->merchantOrderId($outlet, $uuid),
                    'amount' => $fields['amount'],
                    'captured_amount' => null,
                    'snapshot_version' => 1,
                    'pricing_snapshot' => $fields['pricing_snapshot'],
                    'cart_snapshot' => $fields['cart_snapshot'],
                    'open_bill_fingerprint' => $fields['open_bill_fingerprint'],
                    'idempotency_key' => $key,
                    'request_fingerprint' => $fingerprint,
                    'status' => PaymentIntent::STATUS_PENDING,
                    'settled_after_shift_close' => false,
                    'version' => 0,
                    'expires_at' => $expiresAt,
                ]);

                return new PaymentIntentCreationResult($intent, replayed: false);
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $fingerprint);
                }
            }

            throw $exception;
        }

        if ($result->replayed) {
            return $result;
        }

        return new PaymentIntentCreationResult(
            $this->createProviderCharge($result->intent),
            replayed: false,
        );
    }

    /**
     * Create a QRIS intent for the remaining balance of a partially_paid
     * order (PRD-SR-PAY-002 §4.2, max one active intent per order).
     */
    public function createOrderPaymentIntent(
        CashierShift $shift,
        int $orderId,
        ?string $amountInput,
        string $idempotencyKey,
        User $actor,
    ): PaymentIntentCreationResult {
        $key = IdempotencyKey::normalize($idempotencyKey);
        $actorId = (string) $actor->getAuthIdentifier();
        $outletId = (int) $shift->outlet_id;
        $normalizedAmount = $amountInput !== null && trim($amountInput) !== ''
            ? BcMath::round($amountInput, BcMath::MONEY_SCALE)
            : null;
        $fingerprint = RequestFingerprint::make([
            'outlet_id' => $outletId,
            'cashier_shift_id' => (int) $shift->id,
            'actor_user_id' => $actorId,
            'order_id' => $orderId,
            'requested_amount' => $normalizedAmount,
            'source_type' => PaymentIntent::SOURCE_ORDER_PAYMENT,
        ]);

        $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

        if ($existing instanceof PaymentIntent) {
            return $this->replay($existing, $fingerprint);
        }

        try {
            $result = DB::transaction(function () use ($shift, $orderId, $normalizedAmount, $key, $fingerprint, $actorId, $outletId): PaymentIntentCreationResult {
                $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();

                if (! $outlet instanceof Outlet) {
                    throw (new ModelNotFoundException)->setModel(Outlet::class, [$outletId]);
                }

                $lockedShift = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->first();

                if (! $lockedShift instanceof CashierShift
                    || $lockedShift->status !== CashierShift::STATUS_OPEN
                    || (string) $lockedShift->user_id !== $actorId) {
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

                $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

                if ($existing instanceof PaymentIntent) {
                    return $this->replay($existing, $fingerprint);
                }

                if ($order->status !== Order::STATUS_PARTIALLY_PAID) {
                    throw PaymentIntentConflictException::orderNotPayable();
                }

                $active = PaymentIntent::query()
                    ->where('order_id', $order->id)
                    ->where(function ($query): void {
                        $query->whereIn('status', [
                            PaymentIntent::STATUS_PENDING,
                            PaymentIntent::STATUS_CAPTURED,
                        ])->orWhere(function ($unsettled): void {
                            $unsettled->where('status', PaymentIntent::STATUS_CAPTURED_UNSETTLED)
                                ->whereNull('unsettled_resolved_at');
                        });
                    })
                    ->lockForUpdate()
                    ->first();

                if ($active instanceof PaymentIntent) {
                    throw PaymentIntentConflictException::activeQrisExists();
                }

                $remaining = BcMath::round((string) $order->remaining_amount, BcMath::MONEY_SCALE);
                $amount = $normalizedAmount ?? $remaining;

                if (bccomp($amount, '0', BcMath::MONEY_SCALE) <= 0) {
                    throw PaymentValidationException::remainingRequired();
                }

                if (bccomp($amount, $remaining, BcMath::MONEY_SCALE) > 0) {
                    throw PaymentValidationException::exceedsRemaining($remaining, $amount);
                }

                $settings = OutletPaymentSetting::query()->where('outlet_id', $outlet->id)->firstOrFail();
                [$provider, $profileKey, $expirySeconds] = $this->gatewayConfig($settings, $outlet);

                $uuid = (string) Str::uuid();
                $intent = PaymentIntent::query()->create([
                    'uuid' => $uuid,
                    'outlet_id' => $outlet->id,
                    'cashier_shift_id' => $lockedShift->id,
                    'created_by_user_id' => $actorId,
                    'source_type' => PaymentIntent::SOURCE_ORDER_PAYMENT,
                    'is_shift_bound' => true,
                    'dispute_status' => 'none',
                    'order_id' => $order->id,
                    'open_bill_id' => null,
                    'open_bill_version' => null,
                    'settled_order_id' => null,
                    'provider' => $provider,
                    'credential_profile_key' => $profileKey,
                    'payment_method' => PaymentIntent::METHOD_QRIS,
                    'merchant_order_id' => $this->merchantOrderId($outlet, $uuid),
                    'amount' => $amount,
                    'captured_amount' => null,
                    'snapshot_version' => 1,
                    'pricing_snapshot' => [
                        'snapshot_version' => 1,
                        'order_id' => (int) $order->id,
                        'amount' => $amount,
                    ],
                    'cart_snapshot' => null,
                    'open_bill_fingerprint' => null,
                    'idempotency_key' => $key,
                    'request_fingerprint' => $fingerprint,
                    'status' => PaymentIntent::STATUS_PENDING,
                    'settled_after_shift_close' => false,
                    'version' => 0,
                    'expires_at' => now()->addSeconds($expirySeconds),
                ]);

                return new PaymentIntentCreationResult($intent, replayed: false);
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

                if ($existing instanceof PaymentIntent) {
                    return $this->replay($existing, $fingerprint);
                }
            }

            throw $exception;
        }

        if ($result->replayed) {
            return $result;
        }

        return new PaymentIntentCreationResult(
            $this->createProviderCharge($result->intent),
            replayed: false,
        );
    }

    public function show(CashierShift $shift, string $uuid): PaymentIntent
    {
        return DB::transaction(function () use ($shift, $uuid): PaymentIntent {
            $intent = $this->lockScopedIntent($shift, $uuid);
            $this->blocker->lazyExpireIntent($intent);
            $intent->last_polled_at = now();
            $intent->save();

            return $intent;
        });
    }

    public function refresh(CashierShift $shift, string $uuid, User $actor): PaymentIntent
    {
        $intent = $this->show($shift, $uuid);

        if ($intent->status !== PaymentIntent::STATUS_PENDING) {
            return $intent;
        }

        $result = $this->gateway->fetchStatus($intent->merchant_order_id, $intent->credential_profile_key);

        return $this->applyGatewayStatusResult((int) $intent->id, $result, (string) $actor->getAuthIdentifier());
    }

    public function cancel(CashierShift $shift, string $uuid, User $actor): PaymentIntent
    {
        $intent = $this->show($shift, $uuid);

        if ($intent->status === PaymentIntent::STATUS_CANCELLED) {
            return $intent;
        }

        if ($intent->status !== PaymentIntent::STATUS_PENDING) {
            throw PaymentIntentConflictException::invalidIntentState();
        }

        $result = $this->gateway->cancelCharge($intent->merchant_order_id, $intent->credential_profile_key);

        if ($result->status === GatewayStatusResult::STATUS_CAPTURED) {
            return $this->applyCapturedStatus(
                (int) $intent->id,
                $result->capturedAmount ?? (string) $intent->amount,
                $result->externalPaymentId,
            ) ?? $intent->fresh();
        }

        // Only a confirmed-unpaid provider response may cancel locally; a
        // pending/unknown timeout outcome must never silently cancel the QR.
        if (! in_array($result->status, [
            GatewayStatusResult::STATUS_CANCELLED,
            GatewayStatusResult::STATUS_EXPIRED,
            GatewayStatusResult::STATUS_FAILED,
        ], true)) {
            throw PaymentIntentConflictException::invalidIntentState();
        }

        $locked = DB::transaction(function () use ($intent, $actor): PaymentIntent {
            $row = PaymentIntent::query()->whereKey($intent->id)->lockForUpdate()->firstOrFail();

            if ($row->status === PaymentIntent::STATUS_PENDING) {
                $this->captures->applyProviderTerminal(
                    $row,
                    PaymentIntent::STATUS_CANCELLED,
                    null,
                    (string) $actor->getAuthIdentifier(),
                );
            }

            $row->last_polled_at = now();
            $row->save();

            return $row;
        });

        return $this->settleIfCaptured($locked);
    }

    /**
     * Apply a provider captured result from polling/recovery commands.
     */
    public function applyCapturedStatus(int $intentId, ?string $capturedAmount, ?string $externalPaymentId): ?PaymentIntent
    {
        $captured = null;

        $intent = DB::transaction(function () use ($intentId, $capturedAmount, $externalPaymentId, &$captured): ?PaymentIntent {
            $locked = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

            if (! $locked instanceof PaymentIntent) {
                return null;
            }

            $amount = $capturedAmount !== null && trim($capturedAmount) !== ''
                ? trim($capturedAmount)
                : (string) $locked->amount;

            $outcome = $this->captures->applyCapture($locked, $amount, $externalPaymentId);

            if ($outcome['action'] === PaymentIntentCaptureService::ACTION_CAPTURE) {
                $captured = $locked;
            }

            $locked->last_polled_at = now();
            $locked->save();

            return $locked;
        });

        if ($intent === null) {
            return null;
        }

        if ($captured instanceof PaymentIntent) {
            $this->settlement->settleCapturedIntent((int) $captured->id);
        }

        return PaymentIntent::query()->find($intent->id);
    }

    public function applyTerminalStatus(
        int $intentId,
        string $targetStatus,
        ?string $failureReason = null,
        ?string $cancelledByUserId = null,
    ): ?PaymentIntent {
        return DB::transaction(function () use ($intentId, $targetStatus, $failureReason, $cancelledByUserId): ?PaymentIntent {
            $locked = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

            if (! $locked instanceof PaymentIntent) {
                return null;
            }

            $this->captures->applyProviderTerminal($locked, $targetStatus, $failureReason, $cancelledByUserId);
            $locked->last_polled_at = now();
            $locked->save();

            return $locked;
        });
    }

    public function touchPolled(int $intentId): ?PaymentIntent
    {
        return DB::transaction(function () use ($intentId): ?PaymentIntent {
            $locked = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

            if (! $locked instanceof PaymentIntent) {
                return null;
            }

            $locked->last_polled_at = now();
            $locked->save();

            return $locked;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function buildOpenBillFields(Outlet $outlet, int $openBillId, int $expectedBillVersion): array
    {
        $preview = OpenBill::query()->where('outlet_id', $outlet->id)->find($openBillId);

        if (! $preview instanceof OpenBill) {
            throw (new ModelNotFoundException)->setModel(OpenBill::class, [$openBillId]);
        }

        if ($preview->dining_table_id !== null) {
            DiningTable::query()->whereKey($preview->dining_table_id)->lockForUpdate()->first();
        }

        $group = OpenBillGroup::query()->whereKey($preview->split_group_id)->lockForUpdate()->first();

        if (! $group instanceof OpenBillGroup) {
            throw (new ModelNotFoundException)->setModel(OpenBillGroup::class, [$preview->split_group_id]);
        }

        $bill = OpenBill::query()
            ->where('outlet_id', $outlet->id)
            ->whereKey($openBillId)
            ->lockForUpdate()
            ->first();

        if (! $bill instanceof OpenBill) {
            throw (new ModelNotFoundException)->setModel(OpenBill::class, [$openBillId]);
        }

        if ((int) $bill->split_group_id !== (int) $group->id) {
            throw (new ModelNotFoundException)->setModel(OpenBill::class, [$openBillId]);
        }

        if (! $bill->isOpen()) {
            throw OpenBillConflictException::notOpen();
        }

        if ((int) $bill->version !== $expectedBillVersion) {
            throw ShiftVersionConflictException::make($expectedBillVersion, (int) $bill->version);
        }

        if ($bill->equal_split_parent_bill_id !== null) {
            $parent = OpenBill::query()->whereKey((int) $bill->equal_split_parent_bill_id)->lockForUpdate()->firstOrFail();
            $this->blocker->assertOpenBillClear($bill);
            $channel = new SalesChannel([
                'code' => (string) $bill->channel_code_snapshot,
                'name' => (string) $bill->channel_name_snapshot,
                'channel_type' => (string) $bill->channel_type_snapshot,
            ]);
            $channel->id = (int) $bill->sales_channel_id;
            $channelConfig = new OutletSalesChannel([
                'outlet_id' => (int) $bill->outlet_id,
                'sales_channel_id' => (int) $bill->sales_channel_id,
                'is_active' => true,
                'commission_percent' => (string) $bill->commission_percent_snapshot,
                'tax_rate_percent' => (string) $bill->tax_percent_snapshot,
                'service_charge_rate_percent' => (string) $bill->service_charge_percent_snapshot,
                'tax_inclusive' => (bool) $bill->tax_inclusive_snapshot,
                'service_charge_taxable' => (bool) $bill->service_charge_taxable_snapshot,
                'version' => 0,
            ]);
            $pricing = $this->equalSplit->priceShare($bill, $parent);
            $hash = OrderChannelConfigHash::make($channelConfig, $channel);
            $pricingSnapshot = $this->snapshots->pricingSnapshot(
                [
                    'id' => (int) $channel->id,
                    'code' => (string) $channel->code,
                    'name' => (string) $channel->name,
                    'channel_type' => (string) $channel->channel_type,
                ],
                [
                    'outlet_id' => (int) $channelConfig->outlet_id,
                    'sales_channel_id' => (int) $channelConfig->sales_channel_id,
                    'is_active' => true,
                    'commission_percent' => BcMath::round((string) $channelConfig->commission_percent, BcMath::MONEY_SCALE),
                    'tax_rate_percent' => BcMath::round((string) $channelConfig->tax_rate_percent, BcMath::MONEY_SCALE),
                    'service_charge_rate_percent' => BcMath::round((string) $channelConfig->service_charge_rate_percent, BcMath::MONEY_SCALE),
                    'tax_inclusive' => (bool) $channelConfig->tax_inclusive,
                    'service_charge_taxable' => (bool) $channelConfig->service_charge_taxable,
                    'version' => 0,
                ],
                $hash,
                $pricing,
                [[
                    'ref' => (int) $bill->id,
                    'unit_price' => $pricing->subtotalAmount,
                    'quantity' => 1,
                    'line_subtotal' => $pricing->subtotalAmount,
                    'is_taxable' => true,
                    'is_service_chargeable' => true,
                ]],
            );

            return [
                'open_bill_id' => (int) $bill->id,
                'open_bill_version' => (int) $bill->version,
                'open_bill_fingerprint' => $this->snapshots->openBillFingerprint($bill, new Collection),
                'cart_snapshot' => null,
                'pricing_snapshot' => $pricingSnapshot,
                'amount' => $pricing->grandTotal,
            ];
        }

        $items = OpenBillItem::query()
            ->with('modifiers')
            ->where('open_bill_id', $bill->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $this->blocker->assertOpenBillClear($bill);

        if ($items->contains(fn (OpenBillItem $item): bool => $item->status === OpenBillItem::STATUS_DRAFT)) {
            throw OpenBillConflictException::hasDraftItems();
        }

        $fired = $items->where('status', OpenBillItem::STATUS_FIRED)->values();

        if ($fired->isEmpty()) {
            throw OpenBillConflictException::emptyBill();
        }

        $channel = new SalesChannel([
            'code' => (string) $bill->channel_code_snapshot,
            'name' => (string) $bill->channel_name_snapshot,
            'channel_type' => (string) $bill->channel_type_snapshot,
        ]);
        $channel->id = (int) $bill->sales_channel_id;

        $channelConfig = new OutletSalesChannel([
            'outlet_id' => (int) $bill->outlet_id,
            'sales_channel_id' => (int) $bill->sales_channel_id,
            'is_active' => true,
            'commission_percent' => (string) $bill->commission_percent_snapshot,
            'tax_rate_percent' => (string) $bill->tax_percent_snapshot,
            'service_charge_rate_percent' => (string) $bill->service_charge_percent_snapshot,
            'tax_inclusive' => (bool) $bill->tax_inclusive_snapshot,
            'service_charge_taxable' => (bool) $bill->service_charge_taxable_snapshot,
            'version' => 0,
        ]);

        $pricingLines = [];

        foreach ($fired as $item) {
            $unitPrice = BcMath::round(
                bcadd((string) $item->unit_price_snapshot, (string) $item->modifiers_unit_total_snapshot, BcMath::SCALE),
                BcMath::MONEY_SCALE,
            );

            $pricingLines[] = [
                'unit_price' => $unitPrice,
                'quantity' => (int) $item->quantity,
                'is_taxable' => true,
                'is_service_chargeable' => true,
                'unit_hpp' => null,
                'hpp_status' => 'not_applicable',
            ];
        }

        $pricing = $this->orderPricing->price($pricingLines, $channelConfig);
        $hash = OrderChannelConfigHash::make($channelConfig, $channel);
        $lines = [];

        foreach ($fired as $index => $item) {
            $line = $pricing->lines[$index];
            $lines[] = [
                'ref' => (int) $item->id,
                'unit_price' => $line->unitPrice,
                'quantity' => (int) $item->quantity,
                'line_subtotal' => $line->lineSubtotal,
                'is_taxable' => true,
                'is_service_chargeable' => true,
            ];
        }

        $pricingSnapshot = $this->snapshots->pricingSnapshot(
            [
                'id' => (int) $channel->id,
                'code' => (string) $channel->code,
                'name' => (string) $channel->name,
                'channel_type' => (string) $channel->channel_type,
            ],
            [
                'outlet_id' => (int) $channelConfig->outlet_id,
                'sales_channel_id' => (int) $channelConfig->sales_channel_id,
                'is_active' => true,
                'commission_percent' => BcMath::round((string) $channelConfig->commission_percent, BcMath::MONEY_SCALE),
                'tax_rate_percent' => BcMath::round((string) $channelConfig->tax_rate_percent, BcMath::MONEY_SCALE),
                'service_charge_rate_percent' => BcMath::round((string) $channelConfig->service_charge_rate_percent, BcMath::MONEY_SCALE),
                'tax_inclusive' => (bool) $channelConfig->tax_inclusive,
                'service_charge_taxable' => (bool) $channelConfig->service_charge_taxable,
                'version' => 0,
            ],
            $hash,
            $pricing,
            $lines,
        );

        return [
            'open_bill_id' => (int) $bill->id,
            'open_bill_version' => (int) $bill->version,
            'open_bill_fingerprint' => $this->snapshots->openBillFingerprint($bill, $fired),
            'cart_snapshot' => null,
            'pricing_snapshot' => $pricingSnapshot,
            'amount' => $pricing->grandTotal,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDirectFields(Outlet $outlet, CashierShift $shift, CreatePaymentIntentData $data): array
    {
        $cart = $this->checkout->priceGatewayDirectCart(
            (int) $data->salesChannelId,
            $data->items,
            $outlet,
            (string) $data->expectedGrandTotal,
        );

        $this->blocker->assertDirectCheckoutClear((int) $shift->id);

        /** @var SalesChannel $channel */
        $channel = $cart['channel'];
        /** @var OutletSalesChannel $config */
        $config = $cart['channel_config'];
        $pricing = $cart['pricing'];

        $cartItems = [];
        $lines = [];

        foreach ($cart['prepared_items'] as $index => $prepared) {
            /** @var CheckoutOrderItemData $itemData */
            $itemData = $prepared['item'];
            $variant = $prepared['variant'];
            $product = $prepared['product'];
            $pricedLine = $pricing->lines[$index];

            $modifiers = [];

            foreach ($prepared['selected_modifiers'] as $modifier) {
                $modifiers[] = [
                    'group_id' => (int) $modifier['group_id'],
                    'option_id' => (int) $modifier['option_id'],
                    'group_name' => (string) $modifier['group_name'],
                    'option_name' => (string) $modifier['option_name'],
                    'price_delta' => (string) $modifier['price_delta'],
                ];
            }

            $cartItems[] = [
                'variant_id' => (int) $variant->id,
                'product_id' => (int) $product->id,
                'quantity' => (int) $itemData->quantity,
                'selected_option_ids' => array_map(static fn (array $m): int => (int) $m['option_id'], $modifiers),
                'notes' => $itemData->notes,
                'product_name_snapshot' => (string) $product->name,
                'variant_name_snapshot' => (string) $variant->name,
                'sku_snapshot' => (string) $variant->sku,
                'unit_base_price' => (string) $prepared['unit_base_price'],
                'unit_modifiers_total' => (string) $prepared['unit_modifiers_total'],
                'unit_price' => (string) $prepared['unit_price'],
                'line_subtotal' => (string) $pricedLine->lineSubtotal,
                'is_taxable' => (bool) $prepared['is_taxable'],
                'is_service_chargeable' => (bool) $prepared['is_service_chargeable'],
                'modifiers' => $modifiers,
            ];

            $lines[] = [
                'ref' => $index,
                'unit_price' => (string) $prepared['unit_price'],
                'quantity' => (int) $itemData->quantity,
                'line_subtotal' => (string) $pricedLine->lineSubtotal,
                'is_taxable' => (bool) $prepared['is_taxable'],
                'is_service_chargeable' => (bool) $prepared['is_service_chargeable'],
            ];
        }

        $pricingSnapshot = $this->snapshots->pricingSnapshot(
            [
                'id' => (int) $channel->id,
                'code' => (string) $channel->code,
                'name' => (string) $channel->name,
                'channel_type' => (string) $channel->channel_type,
            ],
            [
                'outlet_id' => (int) $config->outlet_id,
                'sales_channel_id' => (int) $config->sales_channel_id,
                'is_active' => (bool) $config->is_active,
                'commission_percent' => BcMath::round((string) $config->commission_percent, BcMath::MONEY_SCALE),
                'tax_rate_percent' => BcMath::round((string) $config->tax_rate_percent, BcMath::MONEY_SCALE),
                'service_charge_rate_percent' => BcMath::round((string) $config->service_charge_rate_percent, BcMath::MONEY_SCALE),
                'tax_inclusive' => (bool) $config->tax_inclusive,
                'service_charge_taxable' => (bool) $config->service_charge_taxable,
                'version' => (int) $config->version,
            ],
            (string) $cart['channel_config_hash'],
            $pricing,
            $lines,
        );

        return [
            'open_bill_id' => null,
            'open_bill_version' => null,
            'open_bill_fingerprint' => null,
            'cart_snapshot' => [
                'customer_note' => $data->customerNote,
                'items' => $cartItems,
            ],
            'pricing_snapshot' => $pricingSnapshot,
            'amount' => $pricing->grandTotal,
        ];
    }

    private function createProviderCharge(PaymentIntent $intent): PaymentIntent
    {
        $charge = null;
        $failureReason = null;

        try {
            $charge = $this->gateway->createQrisCharge(new CreateChargeRequest(
                merchantOrderId: $intent->merchant_order_id,
                amount: (string) $intent->amount,
                credentialProfileKey: $intent->credential_profile_key,
                paymentMethod: $intent->payment_method,
                expirySeconds: max(1, (int) $intent->expires_at->getTimestamp() - now()->getTimestamp()),
            ));
        } catch (Throwable $exception) {
            try {
                $status = $this->gateway->fetchStatus($intent->merchant_order_id, $intent->credential_profile_key);
            } catch (Throwable) {
                $status = null;
            }

            if ($status !== null && $status->status === GatewayStatusResult::STATUS_CAPTURED) {
                return $this->applyCapturedStatus(
                    (int) $intent->id,
                    $status->capturedAmount ?? (string) $intent->amount,
                    $status->externalPaymentId,
                ) ?? $intent->fresh();
            }

            if ($status !== null && $status->status === GatewayStatusResult::STATUS_PENDING) {
                return $this->completeChargeTxB($intent->id, null, $status->externalPaymentId);
            }

            $failureReason = str_contains(strtolower($exception->getMessage()), 'timeout')
                ? 'provider_create_timeout'
                : 'provider_create_failed';
        }

        return $this->completeChargeTxB($intent->id, $charge, null, $failureReason);
    }

    private function completeChargeTxB(
        int $intentId,
        ?ChargeResult $charge,
        ?string $fallbackExternalPaymentId = null,
        ?string $failureReason = null,
    ): PaymentIntent {
        return DB::transaction(function () use ($intentId, $charge, $fallbackExternalPaymentId, $failureReason): PaymentIntent {
            $locked = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->firstOrFail();

            if ($failureReason !== null) {
                if ($locked->status === PaymentIntent::STATUS_PENDING) {
                    $locked->status = PaymentIntent::STATUS_FAILED;
                    $locked->failure_reason = $failureReason;
                    $locked->version = (int) $locked->version + 1;
                    $locked->save();
                }

                return $locked;
            }

            $changed = false;
            $externalId = $charge !== null ? $charge->externalPaymentId : $fallbackExternalPaymentId;

            if ($locked->external_payment_id === null && $externalId !== null && $externalId !== '') {
                $locked->external_payment_id = $externalId;
                $changed = true;
            }

            if ($charge !== null) {
                if ($locked->provider_expires_at === null && $charge->providerExpiresAt !== null) {
                    $locked->provider_expires_at = Carbon::instance($charge->providerExpiresAt)->utc();
                    $changed = true;
                }

                // Never overwrite status or QR fields once the intent is no
                // longer pending (webhook TX 1 may have won the race).
                if ($locked->status === PaymentIntent::STATUS_PENDING) {
                    if ($locked->qr_string === null && $charge->qrString !== '') {
                        $locked->qr_string = $charge->qrString;
                        $changed = true;
                    }

                    if ($locked->qr_image_url === null && $charge->qrImageUrl !== null) {
                        $locked->qr_image_url = $charge->qrImageUrl;
                        $changed = true;
                    }
                }
            }

            if ($changed) {
                $locked->version = (int) $locked->version + 1;
                $locked->save();
            }

            return $locked;
        });
    }

    private function applyGatewayStatusResult(int $intentId, GatewayStatusResult $result, string $actorId): PaymentIntent
    {
        return match ($result->status) {
            GatewayStatusResult::STATUS_CAPTURED => $this->applyCapturedStatus(
                $intentId,
                $result->capturedAmount,
                $result->externalPaymentId,
            ) ?? PaymentIntent::query()->findOrFail($intentId),
            GatewayStatusResult::STATUS_EXPIRED => $this->applyTerminalStatus($intentId, PaymentIntent::STATUS_EXPIRED, $result->failureReason ?? 'provider_expired')
                ?? PaymentIntent::query()->findOrFail($intentId),
            GatewayStatusResult::STATUS_CANCELLED => $this->applyTerminalStatus($intentId, PaymentIntent::STATUS_CANCELLED, null, $actorId)
                ?? PaymentIntent::query()->findOrFail($intentId),
            GatewayStatusResult::STATUS_FAILED => $this->applyTerminalStatus($intentId, PaymentIntent::STATUS_FAILED, $result->failureReason ?? 'provider_failed')
                ?? PaymentIntent::query()->findOrFail($intentId),
            default => $this->touchPolled($intentId) ?? PaymentIntent::query()->findOrFail($intentId),
        };
    }

    private function settleIfCaptured(PaymentIntent $intent): PaymentIntent
    {
        if ($intent->status === PaymentIntent::STATUS_CAPTURED && $intent->settled_order_id === null) {
            $this->settlement->settleCapturedIntent((int) $intent->id);

            return PaymentIntent::query()->findOrFail($intent->id);
        }

        return $intent;
    }

    private function replay(PaymentIntent $existing, string $fingerprint): PaymentIntentCreationResult
    {
        if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        return new PaymentIntentCreationResult($existing, replayed: true);
    }

    private function lockScopedIntent(CashierShift $shift, string $uuid): PaymentIntent
    {
        $intent = PaymentIntent::query()
            ->where('uuid', $uuid)
            ->where('cashier_shift_id', $shift->id)
            ->where('outlet_id', $shift->outlet_id)
            ->lockForUpdate()
            ->first();

        if (! $intent instanceof PaymentIntent) {
            throw (new ModelNotFoundException)->setModel(PaymentIntent::class, [$uuid]);
        }

        return $intent;
    }

    /**
     * @return array{0: string, 1: string, 2: int}
     */
    private function gatewayConfig(OutletPaymentSetting $settings, Outlet $outlet): array
    {
        if (! $settings->gateway_enabled
            || ! in_array($settings->qris_mode, [
                OutletPaymentSetting::QRIS_MODE_DYNAMIC_GATEWAY,
                OutletPaymentSetting::QRIS_MODE_BOTH,
            ], true)
            || ! in_array('qris', $settings->enabled_payment_methods ?? [], true)) {
            throw PaymentGatewayValidationException::gatewayDisabled();
        }

        $provider = (string) ($settings->gateway_provider ?? '');
        $profileKey = (string) ($settings->credential_profile_key ?? '');
        $profiles = config('payments.profiles');
        $profile = is_array($profiles) ? ($profiles[$profileKey] ?? null) : null;

        if ($provider === ''
            || $profileKey === ''
            || ! is_array($profile)
            || ($profile['provider'] ?? null) !== $provider) {
            throw PaymentGatewayValidationException::gatewayDisabled();
        }

        if ($provider === 'sandbox' && app()->isProduction()) {
            throw PaymentGatewayValidationException::sandboxForbiddenInProduction();
        }

        return [$provider, $profileKey, max(60, min(1800, (int) $settings->qris_expiry_seconds))];
    }

    private function merchantOrderId(Outlet $outlet, string $uuid): string
    {
        // Midtrans order_id: max 50 chars, only alphanumeric and - _ ~ .
        $short = strtoupper(substr(str_replace('-', '', $uuid), 0, 12));
        $code = preg_replace('/[^A-Za-z0-9._~-]/', '-', strtoupper((string) $outlet->code)) ?? '';
        $prefix = 'SR-'.$code.'-';
        $maxPrefixLength = max(1, 50 - strlen($short));

        return substr($prefix, 0, $maxPrefixLength).$short;
    }

    private function fingerprint(CreatePaymentIntentData $data, int $outletId, int $shiftId, string $actorId): string
    {
        $items = array_map(
            static fn (CheckoutOrderItemData $item): array => [
                'variant_id' => $item->variantId,
                'quantity' => $item->quantity,
                'selected_option_ids' => $item->selectedOptionIds,
                'notes' => $item->notes,
            ],
            $data->items,
        );

        return RequestFingerprint::make([
            'outlet_id' => $outletId,
            'cashier_shift_id' => $shiftId,
            'actor_user_id' => $actorId,
            'source_type' => $data->sourceType,
            'open_bill_id' => $data->openBillId,
            'expected_bill_version' => $data->expectedBillVersion,
            'sales_channel_id' => $data->salesChannelId,
            'expected_grand_total' => $data->expectedGrandTotal !== null
                ? BcMath::round($data->expectedGrandTotal, BcMath::MONEY_SCALE)
                : null,
            'customer_note' => $data->customerNote,
            'items' => $items,
        ]);
    }
}
