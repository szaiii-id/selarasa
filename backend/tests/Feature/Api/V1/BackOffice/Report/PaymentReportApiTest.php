<?php

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-25 12:00:00', 'Asia/Makassar'));
    $this->setUpOrderApiWorld();
    Sanctum::actingAs($this->admin);

    $this->makeCompletedOrder = function (string $paymentMethod, string $provider, string $amount, ?string $mdr = null, array $extra = [], ?int $paymentIntentId = null): Order {
        $order = Order::factory()->create(array_merge([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $this->cashierShift->id,
            'cashier_user_id' => $this->cashier->id,
            'sales_channel_id' => $this->channel->id,
            'completed_at' => Carbon::parse('2026-12-25 10:00:00', 'Asia/Makassar'),
            'subtotal_amount' => $amount,
            'grand_total' => $amount,
        ], $extra));

        OrderPayment::factory()->create([
            'order_id' => $order->id,
            'payment_method' => $paymentMethod,
            'provider' => $provider,
            'amount' => $amount,
            'cash_received' => $paymentMethod === 'cash' ? $amount : null,
            'change_amount' => '0.00',
            'mdr_amount' => $mdr,
            'net_settlement_amount' => $mdr !== null ? bcsub($amount, $mdr, 2) : null,
            'payment_intent_id' => $paymentIntentId,
        ]);

        return $order;
    };

    $this->makeIntent = function (string $provider, string $status, string $amount, array $overrides = []): PaymentIntent {
        $uuid = (string) Str::uuid();

        return PaymentIntent::query()->create(array_merge([
            'uuid' => $uuid,
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $this->cashierShift->id,
            'created_by_user_id' => $this->cashier->id,
            'source_type' => PaymentIntent::SOURCE_DIRECT_CHECKOUT,
            'provider' => $provider,
            'credential_profile_key' => 'sandbox_default',
            'payment_method' => 'qris',
            'merchant_order_id' => 'SR-TEST-'.strtoupper(Str::random(10)),
            'external_payment_id' => 'EXT-'.Str::upper(Str::random(10)),
            'amount' => $amount,
            'captured_amount' => $amount,
            'snapshot_version' => 1,
            'pricing_snapshot' => ['snapshot_version' => 1, 'pricing' => []],
            'cart_snapshot' => ['items' => []],
            'idempotency_key' => $uuid,
            'request_fingerprint' => hash('sha256', $uuid),
            'status' => $status,
            'expires_at' => now()->addMinutes(5),
            'captured_at' => now(),
            'settled_at' => $status === PaymentIntent::STATUS_SETTLED ? now() : null,
        ], $overrides));
    };

    $this->makeRefund = function (PaymentIntent $intent, string $amount, string $status, ?int $orderId = null, array $overrides = []): PaymentRefund {
        $uuid = (string) Str::uuid();
        $succeeded = $status === PaymentRefund::STATUS_SUCCEEDED;

        return PaymentRefund::query()->create(array_merge([
            'uuid' => $uuid,
            'outlet_id' => $intent->outlet_id,
            'payment_intent_id' => $intent->id,
            'order_id' => $orderId,
            'provider' => $intent->provider,
            'refund_type' => $orderId === null ? PaymentRefund::TYPE_FULL : PaymentRefund::TYPE_PARTIAL,
            'amount' => $amount,
            'reason' => 'Report fixture refund',
            'status' => $status,
            'resolution_mode' => $succeeded ? PaymentRefund::RESOLUTION_API : null,
            'refund_key' => 'rf-'.strtolower(Str::random(16)),
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::random(32)),
            'requested_by_user_id' => $this->admin->id,
            'succeeded_at' => $succeeded ? now() : null,
        ], $overrides));
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('payment method breakdown separation', function () {

    it('separates manual QRIS from gateway QRIS and keeps other methods intact', function () {
        ($this->makeCompletedOrder)('qris', 'manual', '10000.00');
        ($this->makeCompletedOrder)('qris', 'sandbox', '25000.00', '175.00');
        ($this->makeCompletedOrder)('qris', 'midtrans', '30000.00', '210.00');
        ($this->makeCompletedOrder)('cash', 'manual', '5000.00');

        $rows = collect(
            $this->getJson('/api/v1/backoffice/reports/sales?preset=today')
                ->assertOk()
                ->json('data.by_payment_method'),
        )->keyBy('payment_method');

        expect($rows['qris_manual']['provider_group'])->toBe('manual')
            ->and($rows['qris_manual']['amount_total'])->toBe('10000.00')
            ->and($rows['qris_manual']['tender_count'])->toBe(1)
            ->and($rows['qris_gateway']['provider_group'])->toBe('gateway')
            ->and($rows['qris_gateway']['amount_total'])->toBe('55000.00')
            ->and($rows['qris_gateway']['tender_count'])->toBe(2)
            ->and($rows['cash']['amount_total'])->toBe('5000.00')
            ->and($rows['cash']['source_payment_method'])->toBe('cash');
    });
});

describe('two payment perspectives', function () {

    it('computes order/revenue and gateway cashflow views without negative net collected', function () {
        ($this->makeCompletedOrder)('qris', 'manual', '10000.00');
        $settled = ($this->makeIntent)('sandbox', PaymentIntent::STATUS_CAPTURED, '25000.00', [
            'actual_mdr_amount' => '175.00',
            'estimated_mdr_amount' => '175.00',
        ]);
        $gatewayOrder = ($this->makeCompletedOrder)('qris', 'sandbox', '25000.00', '175.00', [], $settled->id);
        ($this->makeCompletedOrder)('cash', 'manual', '5000.00');

        $settled->status = PaymentIntent::STATUS_SETTLED;
        $settled->settled_order_id = $gatewayOrder->id;
        $settled->settled_at = now();
        $settled->save();

        $unsettled = ($this->makeIntent)('sandbox', PaymentIntent::STATUS_CAPTURED_UNSETTLED, '55000.00', [
            'unsettled_reason' => 'amount_mismatch',
        ]);

        // Refunds: one order-linked partial success + one outstanding request,
        // and a full refund of the captured_unsettled intent.
        ($this->makeRefund)($settled, '5000.00', PaymentRefund::STATUS_SUCCEEDED, $gatewayOrder->id);
        ($this->makeRefund)($settled, '3000.00', PaymentRefund::STATUS_REQUESTED, $gatewayOrder->id);
        ($this->makeRefund)($unsettled, '55000.00', PaymentRefund::STATUS_SUCCEEDED, null);

        $data = $this->getJson('/api/v1/backoffice/reports/sales?preset=today')->assertOk()->json('data');
        $revenue = $data['payment_views']['order_revenue'];
        $cashflow = $data['payment_views']['gateway_cashflow'];

        expect($revenue['order_gross_captured'])->toBe('40000.00')
            ->and($revenue['order_refund_succeeded_total'])->toBe('5000.00')
            ->and($revenue['order_refund_outstanding_total'])->toBe('3000.00')
            ->and($revenue['order_net_collected'])->toBe('35000.00')
            ->and($revenue['mdr_estimated_total'])->toBe('175.00')
            ->and($revenue['net_after_estimated_mdr'])->toBe('34825.00')
            ->and($revenue['reconciled_actual_mdr_total'])->toBe('175.00');

        expect($cashflow['intent_gross_captured'])->toBe('80000.00')
            ->and($cashflow['captured_in_flight_total'])->toBe('0.00')
            ->and($cashflow['unsettled_captured_total'])->toBe('55000.00')
            ->and($cashflow['intent_refund_succeeded_total'])->toBe('60000.00')
            ->and($cashflow['intent_refund_outstanding_total'])->toBe('3000.00')
            ->and($cashflow['intent_net_collected'])->toBe('20000.00')
            ->and($cashflow['unsettled_net_holding_total'])->toBe('0.00')
            ->and($data['payment_views']['period_refund_succeeded_total'])->toBe('60000.00');

        // Revenue view omits non-captured intent cohorts and never subtracts
        // captured_unsettled refunds from order payments.
        expect(bccomp($cashflow['intent_net_collected'], '0', 2))->toBeGreaterThanOrEqual(0);
    });

    it('returns null reconciled actual MDR when no reconciled intents exist', function () {
        ($this->makeCompletedOrder)('qris', 'manual', '10000.00');

        $views = $this->getJson('/api/v1/backoffice/reports/sales?preset=today')
            ->assertOk()
            ->json('data.payment_views');

        expect($views['order_revenue']['reconciled_actual_mdr_total'])->toBeNull()
            ->and($views['order_revenue']['order_refund_succeeded_total'])->toBe('0.00')
            ->and($views['gateway_cashflow']['intent_gross_captured'])->toBe('0.00')
            ->and($views['period_refund_succeeded_total'])->toBe('0.00');
    });

    it('excludes voided orders from revenue view and includes post-shift-close settled orders in reports', function () {
        $lateOrder = ($this->makeCompletedOrder)('qris', 'sandbox', '25000.00', '175.00', [
            'settled_after_shift_close' => true,
            'completed_at' => Carbon::parse('2026-12-25 11:00:00', 'Asia/Makassar'),
        ]);
        ($this->makeCompletedOrder)('cash', 'manual', '7000.00', null, [
            'status' => Order::STATUS_VOIDED,
            'voided_at' => now(),
        ]);

        $view = $this->getJson('/api/v1/backoffice/reports/sales?preset=today')
            ->assertOk()
            ->json('data.payment_views.order_revenue');

        expect($view['order_gross_captured'])->toBe('25000.00')
            ->and($view['mdr_estimated_total'])->toBe('175.00')
            ->and($lateOrder->settled_after_shift_close)->toBeTrue();
    });
});
