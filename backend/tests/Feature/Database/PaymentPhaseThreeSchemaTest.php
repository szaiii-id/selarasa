<?php

use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentEvent;
use App\Models\PaymentEventDispatch;
use App\Models\PaymentGlobalLock;
use App\Models\PaymentIntent;
use App\Models\PaymentMdrRate;
use App\Models\PaymentRefund;
use App\Models\PaymentRefundItem;
use App\Models\PaymentSettlementBatch;
use App\Models\PaymentSettlementLine;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function assertPaymentPhaseThreeMutationRejected(callable $mutation): void
{
    try {
        DB::transaction($mutation);
    } catch (QueryException) {
        expect(true)->toBeTrue();

        return;
    }

    throw new RuntimeException('The database must reject this mutation.');
}

/**
 * @return array<string, mixed>
 */
function pay3MdrData(User $user, array $overrides = []): array
{
    return array_merge([
        'outlet_id' => null,
        'provider' => PaymentMdrRate::PROVIDER_SANDBOX,
        'payment_method' => PaymentMdrRate::METHOD_QRIS,
        'min_amount' => '0.00',
        'max_amount' => '100000.00',
        'percent_rate' => '0.0000',
        'fixed_fee' => '0.00',
        'fee_bearer' => PaymentMdrRate::FEE_BEARER_MERCHANT,
        'effective_from' => now()->subHour(),
        'effective_to' => null,
        'created_by_user_id' => $user->id,
        'notes' => null,
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function pay3IntentData(array $overrides = []): array
{
    $outletId = $overrides['outlet_id'] ?? Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');
    $outletId = (int) $outletId;
    $userId = $overrides['created_by_user_id'] ?? User::factory()->create()->id;
    $shiftId = $overrides['cashier_shift_id'] ?? CashierShift::factory()->create([
        'outlet_id' => $outletId,
        'user_id' => $userId,
    ])->id;

    return array_merge([
        'uuid' => (string) Str::uuid(),
        'outlet_id' => $outletId,
        'cashier_shift_id' => $shiftId,
        'created_by_user_id' => $userId,
        'source_type' => PaymentIntent::SOURCE_DIRECT_CHECKOUT,
        'open_bill_id' => null,
        'open_bill_version' => null,
        'settled_order_id' => null,
        'provider' => PaymentIntent::PROVIDER_SANDBOX,
        'credential_profile_key' => 'sandbox_default',
        'payment_method' => PaymentIntent::METHOD_QRIS,
        'merchant_order_id' => 'SR-TEST-'.Str::upper(Str::random(12)),
        'external_payment_id' => null,
        'qr_string' => null,
        'qr_image_url' => null,
        'amount' => '55000.00',
        'captured_amount' => null,
        'snapshot_version' => 1,
        'pricing_snapshot' => ['grand_total' => '55000.00'],
        'cart_snapshot' => ['items' => []],
        'open_bill_fingerprint' => null,
        'mdr_rate_id' => null,
        'estimated_mdr_amount' => null,
        'actual_mdr_amount' => null,
        'idempotency_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', Str::uuid()->toString()),
        'status' => PaymentIntent::STATUS_PENDING,
        'failure_reason' => null,
        'settled_after_shift_close' => false,
        'version' => 0,
        'expires_at' => now()->addMinutes(5),
        'provider_expires_at' => null,
        'captured_at' => null,
        'settled_at' => null,
        'cancelled_at' => null,
        'cancelled_by_user_id' => null,
        'last_polled_at' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function pay3CreateIntent(array $overrides = []): PaymentIntent
{
    return PaymentIntent::query()->create(pay3IntentData($overrides));
}

/**
 * @return array<string, mixed>
 */
function pay3RefundData(PaymentIntent $intent, User $user, array $overrides = []): array
{
    return array_merge([
        'uuid' => (string) Str::uuid(),
        'outlet_id' => $intent->outlet_id,
        'payment_intent_id' => $intent->id,
        'order_id' => null,
        'provider' => PaymentIntent::PROVIDER_SANDBOX,
        'refund_type' => PaymentRefund::TYPE_FULL,
        'amount' => '55000.00',
        'reason' => 'Pesanan dibatalkan',
        'status' => PaymentRefund::STATUS_REQUESTED,
        'resolution_mode' => null,
        'refund_key' => 'rf-'.Str::lower(Str::random(16)),
        'provider_refund_id' => null,
        'idempotency_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', Str::uuid()->toString()),
        'requested_by_user_id' => $user->id,
        'approved_by_user_id' => null,
        'manual_reference' => null,
        'manual_settled_at' => null,
        'manual_settled_by_user_id' => null,
        'manual_note' => null,
        'failure_code' => null,
        'failure_message' => null,
        'sync_attempts' => 0,
        'last_synced_at' => null,
        'succeeded_at' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function pay3CreateIntentWithCapture(array $overrides = []): PaymentIntent
{
    return pay3CreateIntent(array_merge([
        'status' => PaymentIntent::STATUS_SETTLED,
        'captured_amount' => '55000.00',
        'captured_at' => now(),
        'settled_at' => now(),
    ], $overrides));
}

describe('payment global locks', function () {

    it('seeds the global MDR serialization row', function () {
        $lock = PaymentGlobalLock::query()->findOrFail('mdr_rates_global');

        expect($lock->description)->toBe('Serializes global payment_mdr_rates writes');
    });
});

describe('payment MDR rates', function () {

    it('accepts adjacent inclusive tiers and half-open periods, rejects overlaps', function () {
        $user = User::factory()->create();
        $t = now()->startOfHour();

        $tierOne = PaymentMdrRate::query()->create(pay3MdrData($user, [
            'min_amount' => '0.00',
            'max_amount' => '100000.00',
            'percent_rate' => '0.0000',
            'effective_from' => $t->copy()->subHour(),
        ]));

        $tierTwo = PaymentMdrRate::query()->create(pay3MdrData($user, [
            'min_amount' => '100000.01',
            'max_amount' => null,
            'percent_rate' => '0.7000',
            'effective_from' => $t->copy()->subHour(),
        ]));

        expect($tierOne->percent_rate)->toBe('0.0000')
            ->and($tierTwo->max_amount)->toBeNull();

        // Overlapping amount tier inside the same effective period.
        assertPaymentPhaseThreeMutationRejected(
            fn () => PaymentMdrRate::query()->create(pay3MdrData($user, [
                'min_amount' => '100000.00',
                'max_amount' => '100000.00',
                'effective_from' => $t->copy()->subMinutes(10),
            ]))
        );

        // Closing the old tariff at T and opening the replacement at T is
        // adjacent under [effective_from, effective_to) and must succeed.
        DB::table('payment_mdr_rates')
            ->where('id', $tierOne->id)
            ->update(['effective_to' => $t, 'updated_at' => now()]);

        $replacement = PaymentMdrRate::query()->create(pay3MdrData($user, [
            'min_amount' => '0.00',
            'max_amount' => '100000.00',
            'percent_rate' => '0.1000',
            'effective_from' => $t,
        ]));

        expect($replacement->effective_from->getTimestamp())->toBe($t->getTimestamp());

        // Starting one second before the old period closes overlaps.
        assertPaymentPhaseThreeMutationRejected(
            fn () => PaymentMdrRate::query()->create(pay3MdrData($user, [
                'min_amount' => '0.00',
                'max_amount' => '100000.00',
                'effective_from' => $t->copy()->subSecond(),
            ]))
        );
    });

    it('is append-only and only allows closing effective_to once', function () {
        $user = User::factory()->create();
        $rate = PaymentMdrRate::query()->create(pay3MdrData($user));
        $closeAt = now()->addDay();

        DB::table('payment_mdr_rates')
            ->where('id', $rate->id)
            ->update(['effective_to' => $closeAt, 'updated_at' => now()]);

        expect($rate->fresh()->effective_to?->getTimestamp())->toBe($closeAt->getTimestamp());

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_mdr_rates')->where('id', $rate->id)->update([
                'effective_to' => now()->addDays(2),
                'updated_at' => now(),
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_mdr_rates')->where('id', $rate->id)->update([
                'percent_rate' => '1.0000',
                'updated_at' => now(),
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_mdr_rates')->where('id', $rate->id)->delete()
        );
    });

    it('enforces provider, method, amount, rate, fee and period checks', function (array $overrides) {
        $user = User::factory()->create();

        assertPaymentPhaseThreeMutationRejected(
            fn () => PaymentMdrRate::query()->create(pay3MdrData($user, $overrides))
        );
    })->with([
        'provider' => [['provider' => 'manual']],
        'method' => [['payment_method' => 'cash']],
        'negative min' => [['min_amount' => '-0.01']],
        'max below min' => [['min_amount' => '100.00', 'max_amount' => '99.99']],
        'percent over 100' => [['percent_rate' => '100.0001']],
        'negative fixed fee' => [['fixed_fee' => '-1.00']],
        'fee bearer' => [['fee_bearer' => 'customer']],
        'effective_to before from' => [['effective_to' => now()->subHours(2)]],
    ]);
});

describe('payment intents', function () {

    it('requires source-specific snapshot fields and valid lifecycle values', function () {
        $outletId = (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');

        expect(pay3CreateIntent()->status)->toBe(PaymentIntent::STATUS_PENDING);

        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent(['cart_snapshot' => null]));
        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent([
            'open_bill_id' => 1,
            'open_bill_version' => 0,
            'open_bill_fingerprint' => str_repeat('a', 64),
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent([
            'source_type' => PaymentIntent::SOURCE_OPEN_BILL,
            'cart_snapshot' => null,
            'open_bill_version' => 0,
            'open_bill_fingerprint' => str_repeat('a', 64),
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent(['amount' => '0.00']));
        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent(['provider' => 'manual']));
        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent(['payment_method' => 'cash']));
        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent(['status' => 'paid']));
        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent([
            'status' => PaymentIntent::STATUS_CAPTURED,
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent([
            'outlet_id' => $outletId,
            'snapshot_version' => 0,
        ]));
    });

    it('allows one pending intent per direct checkout shift and per open bill', function () {
        $first = pay3CreateIntent();

        assertPaymentPhaseThreeMutationRejected(
            fn () => pay3CreateIntent(['cashier_shift_id' => $first->cashier_shift_id])
        );

        DB::table('payment_intents')->where('id', $first->id)->update([
            'status' => PaymentIntent::STATUS_FAILED,
            'failure_reason' => 'provider_create_failed',
            'updated_at' => now(),
        ]);

        $next = pay3CreateIntent(['cashier_shift_id' => $first->cashier_shift_id]);
        expect($next->id)->not->toBe($first->id);

        $bill = OpenBill::factory()->create();
        $shift = CashierShift::query()->findOrFail($bill->opened_by_shift_id);

        $openBillIntent = pay3CreateIntent([
            'outlet_id' => $bill->outlet_id,
            'cashier_shift_id' => $shift->id,
            'source_type' => PaymentIntent::SOURCE_OPEN_BILL,
            'open_bill_id' => $bill->id,
            'open_bill_version' => 3,
            'open_bill_fingerprint' => str_repeat('b', 64),
            'cart_snapshot' => null,
        ]);

        assertPaymentPhaseThreeMutationRejected(fn () => pay3CreateIntent([
            'outlet_id' => $bill->outlet_id,
            'cashier_shift_id' => $shift->id,
            'source_type' => PaymentIntent::SOURCE_OPEN_BILL,
            'open_bill_id' => $bill->id,
            'open_bill_version' => 3,
            'open_bill_fingerprint' => str_repeat('b', 64),
            'cart_snapshot' => null,
        ]));

        DB::table('payment_intents')->where('id', $openBillIntent->id)->update([
            'status' => PaymentIntent::STATUS_EXPIRED,
            'updated_at' => now(),
        ]);

        $replacement = pay3CreateIntent([
            'outlet_id' => $bill->outlet_id,
            'cashier_shift_id' => $shift->id,
            'source_type' => PaymentIntent::SOURCE_OPEN_BILL,
            'open_bill_id' => $bill->id,
            'open_bill_version' => 3,
            'open_bill_fingerprint' => str_repeat('b', 64),
            'cart_snapshot' => null,
        ]);

        expect($replacement->open_bill_id)->toBe($bill->id);
    });

    it('keeps identity/snapshot immutable and allows one-time capture writes', function () {
        $intent = pay3CreateIntent();
        $orderA = Order::factory()->create();
        $orderB = Order::factory()->create();

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_intents')->where('id', $intent->id)->update([
                'amount' => '1.00',
                'updated_at' => now(),
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_intents')->where('id', $intent->id)->update([
                'expires_at' => now()->addHour(),
                'updated_at' => now(),
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_intents')->where('id', $intent->id)->delete()
        );

        DB::table('payment_intents')->where('id', $intent->id)->update([
            'status' => PaymentIntent::STATUS_CAPTURED,
            'captured_amount' => '55000.00',
            'captured_at' => now(),
            'external_payment_id' => 'SBX-EXT-1',
            'settled_order_id' => $orderA->id,
            'qr_string' => 'SANDBOX-QR',
            'updated_at' => now(),
        ]);

        expect($intent->fresh()->captured_amount)->toBe('55000.00')
            ->and($intent->fresh()->external_payment_id)->toBe('SBX-EXT-1');

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_intents')->where('id', $intent->id)->update([
                'captured_amount' => '50000.00',
                'updated_at' => now(),
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_intents')->where('id', $intent->id)->update([
                'captured_at' => now()->subMinute(),
                'updated_at' => now(),
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_intents')->where('id', $intent->id)->update([
                'external_payment_id' => 'SBX-EXT-2',
                'updated_at' => now(),
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_intents')->where('id', $intent->id)->update([
                'settled_order_id' => $orderB->id,
                'updated_at' => now(),
            ])
        );

        // Mutable runtime columns stay writable.
        DB::table('payment_intents')->where('id', $intent->id)->update([
            'qr_string' => null,
            'qr_image_url' => 'https://sandbox.local/qr.png',
            'provider_expires_at' => now()->addMinutes(3),
            'unsettled_reason' => 'amount_mismatch',
            'unsettled_detail' => 'captured 49000 vs 55000',
            'version' => 2,
            'updated_at' => now(),
        ]);

        expect($intent->fresh()->qr_string)->toBeNull()
            ->and($intent->fresh()->unsettled_reason)->toBe('amount_mismatch');
    });
});

describe('orders and order_payments phase three metadata', function () {

    it('defaults settled_after_shift_close and keeps order updates immutable', function () {
        $order = Order::factory()->create();
        expect($order->fresh()->settled_after_shift_close)->toBeFalse();

        $late = Order::factory()->create(['settled_after_shift_close' => true]);
        expect($late->fresh()->settled_after_shift_close)->toBeTrue();

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('orders')->where('id', $order->id)->update([
                'settled_after_shift_close' => true,
                'updated_at' => now(),
            ])
        );
    });

    it('accepts gateway providers and MDR metadata while staying captured-only and immutable', function () {
        $order = Order::factory()->create();
        $intent = pay3CreateIntent();
        $mdr = PaymentMdrRate::query()->create(pay3MdrData(User::factory()->create()));

        $payment = OrderPayment::query()->create([
            'order_id' => $order->id,
            'payment_method' => OrderPayment::METHOD_QRIS,
            'amount' => '55000.00',
            'cash_received' => null,
            'change_amount' => '0.00',
            'external_reference' => null,
            'provider' => OrderPayment::PROVIDER_SANDBOX,
            'payment_status' => OrderPayment::STATUS_CAPTURED,
            'paid_at' => now(),
            'payment_intent_id' => $intent->id,
            'mdr_rate_id' => $mdr->id,
            'mdr_percent_rate_snapshot' => '0.7000',
            'mdr_fixed_fee_snapshot' => '0.00',
            'mdr_amount' => '0.00',
            'fee_bearer' => 'merchant',
            'net_settlement_amount' => '55000.00',
        ]);

        expect($payment->fresh()->provider)->toBe('sandbox')
            ->and($payment->fresh()->mdr_percent_rate_snapshot)->toBe('0.7000');

        $otherOrder = Order::factory()->create();

        assertPaymentPhaseThreeMutationRejected(fn () => OrderPayment::query()->create([
            'order_id' => $otherOrder->id,
            'payment_method' => OrderPayment::METHOD_QRIS,
            'amount' => '55000.00',
            'cash_received' => null,
            'change_amount' => '0.00',
            'provider' => OrderPayment::PROVIDER_MIDTRANS,
            'payment_status' => OrderPayment::STATUS_CAPTURED,
            'paid_at' => now(),
            'payment_intent_id' => $intent->id,
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => OrderPayment::query()->create([
            'order_id' => $otherOrder->id,
            'payment_method' => OrderPayment::METHOD_QRIS,
            'amount' => '55000.00',
            'cash_received' => null,
            'change_amount' => '0.00',
            'provider' => 'xendit',
            'payment_status' => OrderPayment::STATUS_CAPTURED,
            'paid_at' => now(),
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => OrderPayment::query()->create([
            'order_id' => $otherOrder->id,
            'payment_method' => OrderPayment::METHOD_QRIS,
            'amount' => '55000.00',
            'cash_received' => null,
            'change_amount' => '0.00',
            'provider' => OrderPayment::PROVIDER_MIDTRANS,
            'payment_status' => 'pending',
            'paid_at' => now(),
        ]));

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('order_payments')->where('id', $payment->id)->update([
                'mdr_amount' => '100.00',
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('order_payments')->where('id', $payment->id)->delete()
        );
    });
});

describe('payment refunds and refund items', function () {

    it('enforces refund type, state and resolution-mode checks', function () {
        $user = User::factory()->create();
        $intent = pay3CreateIntentWithCapture();

        $requested = PaymentRefund::query()->create(pay3RefundData($intent, $user));
        expect($requested->resolution_mode)->toBeNull()
            ->and($requested->status)->toBe(PaymentRefund::STATUS_REQUESTED);

        assertPaymentPhaseThreeMutationRejected(fn () => PaymentRefund::query()->create(pay3RefundData($intent, $user, [
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'resolution_mode' => null,
            'succeeded_at' => now(),
            'amount' => '100.00',
        ])));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentRefund::query()->create(pay3RefundData($intent, $user, [
            'refund_type' => 'partial',
            'order_id' => null,
            'amount' => '100.00',
        ])));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentRefund::query()->create(pay3RefundData($intent, $user, [
            'refund_type' => 'partial',
            'order_id' => Order::factory()->create()->id,
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'resolution_mode' => PaymentRefund::RESOLUTION_MANUAL,
            'amount' => '100.00',
        ])));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentRefund::query()->create(pay3RefundData($intent, $user, [
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'resolution_mode' => PaymentRefund::RESOLUTION_API,
            'succeeded_at' => null,
            'amount' => '100.00',
        ])));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentRefund::query()->create(pay3RefundData($intent, $user, [
            'status' => 'done',
            'amount' => '100.00',
        ])));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentRefund::query()->create(pay3RefundData($intent, $user, [
            'resolution_mode' => PaymentRefund::RESOLUTION_API,
            'amount' => '100.00',
        ])));

        $order = Order::factory()->create();
        $manual = PaymentRefund::query()->create(pay3RefundData($intent, $user, [
            'refund_type' => PaymentRefund::TYPE_PARTIAL,
            'order_id' => $order->id,
            'amount' => '100.00',
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'resolution_mode' => PaymentRefund::RESOLUTION_MANUAL,
            'manual_reference' => 'MTR-RF-001',
            'manual_settled_at' => now(),
            'manual_settled_by_user_id' => $user->id,
        ]));

        expect($manual->resolution_mode)->toBe('manual');
    });

    it('keeps requested rows writable only for lifecycle fields and terminal rows frozen', function () {
        $user = User::factory()->create();
        $intent = pay3CreateIntentWithCapture();
        $refund = PaymentRefund::query()->create(pay3RefundData($intent, $user));

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_refunds')->where('id', $refund->id)->update([
                'amount' => '1.00',
                'updated_at' => now(),
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_refunds')->where('id', $refund->id)->delete()
        );

        DB::table('payment_refunds')->where('id', $refund->id)->update([
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'resolution_mode' => PaymentRefund::RESOLUTION_API,
            'succeeded_at' => now(),
            'updated_at' => now(),
        ]);

        expect($refund->fresh()->status)->toBe('succeeded');

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_refunds')->where('id', $refund->id)->update([
                'status' => PaymentRefund::STATUS_FAILED,
                'resolution_mode' => null,
                'succeeded_at' => null,
                'updated_at' => now(),
            ])
        );
    });

    it('appends refund items only and validates positive quantities and amounts', function () {
        $user = User::factory()->create();
        $item = OrderItem::factory()->create();
        $intent = pay3CreateIntentWithCapture();
        $refund = PaymentRefund::query()->create(pay3RefundData($intent, $user, [
            'refund_type' => PaymentRefund::TYPE_PARTIAL,
            'order_id' => $item->order_id,
            'amount' => '1000.00',
        ]));

        $refundItem = PaymentRefundItem::query()->create([
            'payment_refund_id' => $refund->id,
            'order_item_id' => $item->id,
            'quantity' => 1,
            'amount' => '1000.00',
        ]);

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_refund_items')->where('id', $refundItem->id)->update(['quantity' => 2])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_refund_items')->where('id', $refundItem->id)->delete()
        );
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentRefundItem::query()->create([
            'payment_refund_id' => $refund->id,
            'order_item_id' => $item->id,
            'quantity' => 0,
            'amount' => '1000.00',
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentRefundItem::query()->create([
            'payment_refund_id' => $refund->id,
            'order_item_id' => $item->id,
            'quantity' => 1,
            'amount' => '0.00',
        ]));
    });
});

describe('payment events, dispatches and settlements', function () {

    it('keeps payment events append-only and deduplicated per provider event', function () {
        $user = User::factory()->create();
        $intent = pay3CreateIntentWithCapture();
        $refund = PaymentRefund::query()->create(pay3RefundData($intent, $user));

        $event = PaymentEvent::query()->create([
            'provider' => 'sandbox',
            'provider_event_id' => 'sandbox:evt-1',
            'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
            'payment_intent_id' => $intent->id,
            'payment_refund_id' => $refund->id,
            'merchant_order_id' => $intent->merchant_order_id,
            'external_payment_id' => 'SBX-EXT-1',
            'gross_amount' => '55000.00',
            'payload_sha256' => hash('sha256', 'payload'),
            'sanitized_payload' => ['event_type' => 'payment.captured'],
            'received_at' => now(),
        ]);

        assertPaymentPhaseThreeMutationRejected(fn () => PaymentEvent::query()->create([
            'provider' => 'sandbox',
            'provider_event_id' => 'sandbox:evt-1',
            'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
            'payload_sha256' => hash('sha256', 'payload'),
            'sanitized_payload' => [],
            'received_at' => now(),
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentEvent::query()->create([
            'provider' => 'sandbox',
            'provider_event_id' => 'sandbox:evt-2',
            'event_type' => 'payment.unknown',
            'payload_sha256' => hash('sha256', 'payload'),
            'sanitized_payload' => [],
            'received_at' => now(),
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentEvent::query()->create([
            'provider' => 'sandbox',
            'provider_event_id' => 'sandbox:evt-3',
            'event_type' => PaymentEvent::TYPE_PAYMENT_FAILED,
            'gross_amount' => '0.00',
            'payload_sha256' => hash('sha256', 'payload'),
            'sanitized_payload' => [],
            'received_at' => now(),
        ]));
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_events')->where('id', $event->id)->update([
                'event_type' => PaymentEvent::TYPE_UNKNOWN,
            ])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('payment_events')->where('id', $event->id)->delete()
        );
    });

    it('validates dispatch statuses/attempts and unique event linkage', function () {
        $event = PaymentEvent::query()->create([
            'provider' => 'sandbox',
            'provider_event_id' => 'sandbox:dispatch-1',
            'event_type' => PaymentEvent::TYPE_PAYMENT_PENDING,
            'payload_sha256' => hash('sha256', 'payload'),
            'sanitized_payload' => [],
            'received_at' => now(),
        ]);

        $dispatch = PaymentEventDispatch::query()->create([
            'payment_event_id' => $event->id,
            'status' => PaymentEventDispatch::STATUS_PENDING,
            'attempts' => 0,
        ]);

        expect($dispatch->status)->toBe('pending');

        assertPaymentPhaseThreeMutationRejected(fn () => PaymentEventDispatch::query()->create([
            'payment_event_id' => $event->id,
            'status' => PaymentEventDispatch::STATUS_PENDING,
            'attempts' => 0,
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentEventDispatch::query()->create([
            'payment_event_id' => PaymentEvent::query()->create([
                'provider' => 'sandbox',
                'provider_event_id' => 'sandbox:dispatch-2',
                'event_type' => PaymentEvent::TYPE_UNKNOWN,
                'payload_sha256' => hash('sha256', 'payload'),
                'sanitized_payload' => [],
                'received_at' => now(),
            ])->id,
            'status' => 'queued',
            'attempts' => 0,
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentEventDispatch::query()->create([
            'payment_event_id' => PaymentEvent::query()->create([
                'provider' => 'sandbox',
                'provider_event_id' => 'sandbox:dispatch-3',
                'event_type' => PaymentEvent::TYPE_UNKNOWN,
                'payload_sha256' => hash('sha256', 'payload'),
                'sanitized_payload' => [],
                'received_at' => now(),
            ])->id,
            'status' => PaymentEventDispatch::STATUS_PENDING,
            'attempts' => -1,
        ]));
    });

    it('validates settlement batches and line statuses', function () {
        $user = User::factory()->create();
        $batch = PaymentSettlementBatch::query()->create([
            'outlet_id' => null,
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'source_filename' => 'settlement-2026-12-25.csv',
            'file_sha256' => hash('sha256', 'settlement-csv'),
            'provider_gross_total' => '55000.00',
            'provider_mdr_total' => '0.00',
            'provider_net_total' => '55000.00',
            'matched_count' => 1,
            'mismatch_count' => 0,
            'uploaded_by_user_id' => $user->id,
        ]);

        $line = PaymentSettlementLine::query()->create([
            'batch_id' => $batch->id,
            'merchant_order_id' => 'SR-TEST-1',
            'provider_gross_amount' => '55000.00',
            'provider_mdr_amount' => '0.00',
            'provider_net_amount' => '55000.00',
            'match_status' => PaymentSettlementLine::MATCH_MATCHED,
        ]);

        expect($line->batch_id)->toBe($batch->id)
            ->and($line->match_status)->toBe('matched');

        assertPaymentPhaseThreeMutationRejected(fn () => PaymentSettlementBatch::query()->create([
            'outlet_id' => null,
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'source_filename' => 'duplicate.csv',
            'file_sha256' => hash('sha256', 'settlement-csv'),
            'provider_gross_total' => '55000.00',
            'provider_mdr_total' => '0.00',
            'provider_net_total' => '55000.00',
            'matched_count' => 0,
            'mismatch_count' => 0,
            'uploaded_by_user_id' => $user->id,
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentSettlementBatch::query()->create([
            'outlet_id' => null,
            'provider' => 'sandbox',
            'settlement_date' => '2026-12-25',
            'source_filename' => 'negative-mismatch.csv',
            'file_sha256' => hash('sha256', 'settlement-csv-2'),
            'provider_gross_total' => '55000.00',
            'provider_mdr_total' => '0.00',
            'provider_net_total' => '55000.00',
            'matched_count' => 0,
            'mismatch_count' => -1,
            'uploaded_by_user_id' => $user->id,
        ]));
        assertPaymentPhaseThreeMutationRejected(fn () => PaymentSettlementLine::query()->create([
            'batch_id' => $batch->id,
            'merchant_order_id' => 'SR-TEST-2',
            'provider_gross_amount' => '55000.00',
            'provider_mdr_amount' => '0.00',
            'provider_net_amount' => '55000.00',
            'match_status' => 'unknown_status',
        ]));
    });
});

describe('outlet payment settings phase three columns', function () {

    it('defaults gateway fields to manual static and validates boundaries', function () {
        $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
        $settings = OutletPaymentSetting::query()->where('outlet_id', $outlet->id)->firstOrFail();

        expect($settings->gateway_enabled)->toBeFalse()
            ->and($settings->gateway_provider)->toBeNull()
            ->and($settings->credential_profile_key)->toBeNull()
            ->and($settings->qris_mode)->toBe(OutletPaymentSetting::QRIS_MODE_MANUAL_STATIC)
            ->and($settings->qris_expiry_seconds)->toBe(300);

        DB::table('outlet_payment_settings')->where('id', $settings->id)->update([
            'gateway_enabled' => true,
            'gateway_provider' => 'midtrans',
            'credential_profile_key' => 'midtrans_default',
            'qris_mode' => 'both',
            'qris_expiry_seconds' => 60,
            'updated_at' => now(),
        ]);

        expect($settings->fresh()->gateway_provider)->toBe('midtrans')
            ->and($settings->fresh()->qris_mode)->toBe('both');

        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['gateway_provider' => 'manual'])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['qris_mode' => 'dynamic'])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['qris_expiry_seconds' => 59])
        );
        assertPaymentPhaseThreeMutationRejected(
            fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['qris_expiry_seconds' => 1801])
        );
    });
});
