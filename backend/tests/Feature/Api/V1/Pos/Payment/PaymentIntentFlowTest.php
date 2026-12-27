<?php

use App\Contracts\Payments\GatewayClientInterface;
use App\DTOs\Payment\GatewayStatusResult;
use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\OpenBillGroup;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OutletIngredient;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentEvent;
use App\Models\PaymentEventDispatch;
use App\Models\PaymentIntent;
use App\Models\PaymentMdrRate;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserOutlet;
use App\Services\Dining\OpenBillService;
use App\Services\Shift\ShiftReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

function payFlowWebhookRequest(
    $test,
    array $payload,
    ?string $secret = 'sandbox-webhook-secret',
    string $url = '/api/v1/webhooks/payments/sandbox/sandbox_default',
): TestResponse {
    $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ];

    if ($secret !== null) {
        $server['HTTP_X_SANDBOX_SIGNATURE'] = hash_hmac('sha256', $raw, $secret);
    }

    return $test->call('POST', $url, [], [], [], $server, $raw);
}

/**
 * @return array<string, mixed>
 */
function payFlowCapturedPayload(PaymentIntent $intent, array $overrides = []): array
{
    return array_merge([
        'event_id' => 'evt-'.Str::lower(Str::random(10)),
        'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
        'order_id' => $intent->merchant_order_id,
        'transaction_id' => $intent->external_payment_id ?? 'SBX-EXT-'.Str::upper(Str::random(10)),
        'gross_amount' => (string) $intent->amount,
        'status' => 'settlement',
    ], $overrides);
}

beforeEach(function () {
    $this->setUpOrderApiWorld();
    $this->cashier->update(['pin_code' => Hash::make('123456')]);

    config()->set('payments.providers.sandbox.default_webhook_profile', 'sandbox_default');
    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-webhook-secret',
    ]);

    OutletPaymentSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail()->update([
        'gateway_enabled' => true,
        'gateway_provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
        'qris_mode' => OutletPaymentSetting::QRIS_MODE_DYNAMIC_GATEWAY,
        'qris_expiry_seconds' => 300,
    ]);

    Sanctum::actingAs($this->cashier);

    $this->paymentIntentsUrl = '/api/v1/pos/payment-intents';

    $this->createDirectIntent = function (array $overrides = [], ?string $key = null) {
        $payload = array_merge([
            'source_type' => 'direct_checkout',
            'sales_channel_id' => $this->channel->id,
            'expected_grand_total' => '25000.00',
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
        ], $overrides);

        $response = $this->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->postJson($this->paymentIntentsUrl, $payload);
        $this->flushHeaders();

        return $response;
    };

    $this->createOpenBillIntent = function (OpenBill $bill, ?string $key = null) {
        $response = $this->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->postJson($this->paymentIntentsUrl, [
                'source_type' => 'open_bill',
                'open_bill_id' => $bill->id,
                'expected_bill_version' => $bill->fresh()->version,
            ]);
        $this->flushHeaders();

        return $response;
    };

    $this->makeOpenBill = function (): OpenBill {
        $service = app(OpenBillService::class);
        $bill = $service->open($this->cashierShift->fresh(), ['channel_id' => $this->channel->id], $this->cashier);
        $service->addItem($this->cashierShift->fresh(), $bill->fresh(), [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $this->variant->id,
            'quantity' => 1,
            'selected_option_ids' => [],
        ], $this->cashier);
        $service->fire(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            $bill->fresh()->version,
            (string) Str::uuid(),
            $this->cashier,
        );

        return $bill->fresh();
    };
});

describe('POS payment intent creation', function () {

    it('creates a direct QRIS intent with frozen snapshots and supports idempotent replay', function () {
        $key = (string) Str::uuid();
        $response = ($this->createDirectIntent)([], $key);

        $response->assertCreated()
            ->assertJsonPath('data.source_type', 'direct_checkout')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount', '25000.00')
            ->assertJsonPath('data.qr_string', fn ($value) => is_string($value) && $value !== '')
            ->assertHeaderMissing('Idempotent-Replay');

        $uuid = (string) $response->json('data.uuid');
        $intent = PaymentIntent::query()->where('uuid', $uuid)->firstOrFail();

        expect($intent->provider)->toBe('sandbox')
            ->and($intent->credential_profile_key)->toBe('sandbox_default')
            ->and($intent->qr_string)->not->toBeNull()
            ->and($intent->external_payment_id)->not->toBeNull()
            ->and($intent->pricing_snapshot)->toHaveKey('snapshot_version', 1)
            ->and($intent->cart_snapshot)->toHaveKey('items')
            ->and($intent->expires_at->greaterThan(now()))->toBeTrue();

        $replay = ($this->createDirectIntent)([], $key);
        $replay->assertCreated()
            ->assertJsonPath('data.uuid', $uuid)
            ->assertHeader('Idempotent-Replay', 'true');

        expect(PaymentIntent::query()->count())->toBe(1);

        // Same key, changed payload => conflict.
        ($this->createDirectIntent)(['expected_grand_total' => '24000.00'], $key)
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_conflict');
    });

    it('rejects creation when the gateway is disabled', function () {
        OutletPaymentSetting::query()->where('outlet_id', $this->outlet->id)->update([
            'gateway_enabled' => false,
        ]);

        ($this->createDirectIntent)()
            ->assertStatus(422)
            ->assertJsonPath('code', 'gateway_disabled');
    });

    it('creates dynamic QRIS intents per equal-split share and settles each share with one SALE_OUT on the last', function () {
        $bill = ($this->makeOpenBill)();
        $service = app(OpenBillService::class);
        $service->equalSplit(
            $this->cashierShift->fresh(),
            $bill,
            ['expected_version' => $bill->fresh()->version, 'parts' => 2],
            (string) Str::uuid(),
            $this->cashier,
        );
        $shares = OpenBill::query()
            ->where('equal_split_parent_bill_id', $bill->id)
            ->orderBy('equal_split_index')
            ->get();
        $parentTotal = bcadd((string) $shares[0]->equal_split_allocated_grand_total, (string) $shares[1]->equal_split_allocated_grand_total, 2);

        $created = [];
        foreach ($shares as $share) {
            $response = ($this->createOpenBillIntent)($share)->assertCreated()
                ->assertJsonPath('data.amount', (string) $share->equal_split_allocated_grand_total);
            $created[] = PaymentIntent::query()->where('uuid', $response->json('data.uuid'))->firstOrFail();
        }

        expect($created[0]->amount)->toBe($shares[0]->equal_split_allocated_grand_total)
            ->and($created[1]->amount)->toBe($shares[1]->equal_split_allocated_grand_total);

        payFlowWebhookRequest($this, payFlowCapturedPayload($created[0]))->assertOk();

        expect($shares[0]->fresh()->status)->toBe(OpenBill::STATUS_SETTLED)
            ->and($shares[1]->fresh()->status)->toBe(OpenBill::STATUS_OPEN)
            ->and(Order::query()->where('equal_split_parent_bill_id', $bill->id)->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0)
            ->and($created[0]->fresh()->status)->toBe(PaymentIntent::STATUS_SETTLED);

        payFlowWebhookRequest($this, payFlowCapturedPayload($created[1]))->assertOk();

        $shareOrders = Order::query()->where('equal_split_parent_bill_id', $bill->id)->orderBy('id')->get();
        $synthetic = $shareOrders->flatMap->items;

        expect($shares[1]->fresh()->status)->toBe(OpenBill::STATUS_SETTLED)
            ->and($shareOrders)->toHaveCount(2)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and(OpenBillGroup::query()->findOrFail($bill->fresh()->split_group_id)->closed_at)->not->toBeNull()
            ->and((float) $shareOrders->sum('grand_total'))->toBeFloat()->toEqualWithDelta((float) $parentTotal, 0.001)
            ->and($synthetic)->toHaveCount(2)
            ->and($synthetic->every(fn ($item) => $item->is_equal_split_synthetic === true && $item->product_id === null))->toBeTrue();
    });

    it('blocks manual checkout while a direct intent is pending and releases it on cancel', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $uuid = (string) $created->json('data.uuid');

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/pos/orders', $this->checkoutPayload())
            ->assertStatus(409)
            ->assertJsonPath('code', 'payment_intent_pending');
        $this->flushHeaders();

        $this->postJson("/api/v1/pos/payment-intents/{$uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.qr_string', null);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/pos/orders', $this->checkoutPayload())
            ->assertCreated();
        $this->flushHeaders();
    });

    it('creates and settles a Midtrans QRIS payment through the provider router', function () {
        config()->set('payments.providers.midtrans', [
            'default_webhook_profile' => 'midtrans_default',
            'base_url' => 'https://api.sandbox.midtrans.com',
            'is_production' => false,
        ]);
        config()->set('payments.profiles.midtrans_default', [
            'provider' => 'midtrans',
            'server_key' => 'SB-Mid-server-INTEGRATION',
            'client_key' => 'SB-Mid-client-INTEGRATION',
            'acquirer' => null,
            // Non-production fixture: this scenario signs with the server key.
            'allow_server_key_signature_fallback' => true,
        ]);
        OutletPaymentSetting::query()->where('outlet_id', $this->outlet->id)->update([
            'gateway_provider' => 'midtrans',
            'credential_profile_key' => 'midtrans_default',
        ]);

        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/v2/charge')) {
                $data = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
                $expire = now('Asia/Jakarta')->addMinutes(5)->format('Y-m-d H:i:s');

                return Http::response([
                    'status_code' => '201',
                    'status_message' => 'QRIS transaction is created',
                    'transaction_id' => 'mit-transaction-integration-1',
                    'order_id' => $data['transaction_details']['order_id'],
                    'gross_amount' => '25000.00',
                    'payment_type' => 'qris',
                    'transaction_time' => now('Asia/Jakarta')->format('Y-m-d H:i:s'),
                    'transaction_status' => 'pending',
                    'fraud_status' => 'accept',
                    'qr_string' => '000201-MIDTRANS-QRIS-FIXTURE',
                    'expire_time' => $expire,
                ], 200);
            }

            return Http::response([], 500);
        });

        $created = ($this->createDirectIntent)()->assertCreated()
            ->assertJsonPath('data.provider', 'midtrans')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.qr_string', '000201-MIDTRANS-QRIS-FIXTURE');

        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        expect($intent->provider)->toBe('midtrans')
            ->and($intent->external_payment_id)->toBe('mit-transaction-integration-1')
            ->and(strlen($intent->merchant_order_id))->toBeLessThanOrEqual(50)
            ->and($intent->merchant_order_id)->toMatch('/^[A-Za-z0-9._~-]+$/');

        $payload = [
            'order_id' => $intent->merchant_order_id,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'transaction_id' => 'mit-transaction-integration-1',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'payment_type' => 'qris',
            'transaction_time' => '2026-12-25 10:00:00',
            'settlement_time' => '2026-12-25 10:01:00',
        ];
        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'SB-Mid-server-INTEGRATION',
        );

        payFlowWebhookRequest($this, $payload, null, '/api/v1/webhooks/payments/midtrans/midtrans_default')
            ->assertOk();

        $intent->refresh();
        $order = Order::query()->findOrFail($intent->settled_order_id);

        expect($intent->status)->toBe(PaymentIntent::STATUS_SETTLED)
            ->and($order->grand_total)->toBe('25000.00')
            ->and(OrderPayment::query()->where('order_id', $order->id)->value('provider'))->toBe('midtrans');
    });

    it('does not freeze manual checkout for a direct captured_unsettled intent', function () {
        ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->firstOrFail();

        DB::table('payment_intents')->where('id', $intent->id)->update([
            'status' => PaymentIntent::STATUS_CAPTURED_UNSETTLED,
            'captured_amount' => '24000.00',
            'captured_at' => now(),
            'unsettled_reason' => 'amount_mismatch',
            'updated_at' => now(),
        ]);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/pos/orders', $this->checkoutPayload())
            ->assertCreated();
        $this->flushHeaders();
    });
});

describe('webhook capture and settlement', function () {

    it('settles a captured direct intent using frozen pricing, gateway payment metadata and MDR snapshot', function () {
        $rate = PaymentMdrRate::query()->create([
            'outlet_id' => null,
            'provider' => 'sandbox',
            'payment_method' => 'qris',
            'min_amount' => '0.00',
            'max_amount' => null,
            'percent_rate' => '0.7000',
            'fixed_fee' => '0.00',
            'fee_bearer' => 'merchant',
            'effective_from' => now()->subDay(),
            'effective_to' => null,
            'created_by_user_id' => $this->admin->id,
        ]);

        $created = ($this->createDirectIntent)([
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 2]],
            'expected_grand_total' => '50000.00',
        ])->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        // Catalog price changes after the intent was frozen.
        DB::table('outlet_variant_channel_prices')
            ->where('outlet_id', $this->outlet->id)
            ->where('product_variant_id', $this->variant->id)
            ->update(['price' => '35000.00']);

        $payload = payFlowCapturedPayload($intent);

        payFlowWebhookRequest($this, $payload)->assertOk()->assertJsonPath('received', true);

        $intent->refresh();
        expect($intent->status)->toBe(PaymentIntent::STATUS_SETTLED)
            ->and($intent->captured_amount)->toBe('50000.00')
            ->and($intent->settled_order_id)->not->toBeNull()
            ->and($intent->mdr_rate_id)->toBe($rate->id)
            ->and($intent->estimated_mdr_amount)->toBe('350.00')
            ->and($intent->actual_mdr_amount)->toBeNull();

        $order = Order::query()->findOrFail($intent->settled_order_id);
        $payment = OrderPayment::query()->where('order_id', $order->id)->firstOrFail();
        $item = $order->items()->firstOrFail();

        expect($order->grand_total)->toBe('50000.00')
            ->and($order->idempotency_key)->toBe('payment-intent:'.$intent->uuid)
            ->and($order->settled_after_shift_close)->toBeFalse()
            ->and($item->unit_price)->toBe('25000.00')
            ->and($item->line_subtotal)->toBe('50000.00')
            ->and($payment->payment_method)->toBe('qris')
            ->and($payment->provider)->toBe('sandbox')
            ->and($payment->payment_status)->toBe('captured')
            ->and($payment->amount)->toBe('50000.00')
            ->and($payment->payment_intent_id)->toBe($intent->id)
            ->and($payment->external_payment_id)->toBe($payload['transaction_id'])
            ->and($payment->mdr_rate_id)->toBe($rate->id)
            ->and($payment->mdr_percent_rate_snapshot)->toBe('0.7000')
            ->and($payment->mdr_amount)->toBe('350.00')
            ->and($payment->net_settlement_amount)->toBe('49650.00');

        expect((string) OutletIngredient::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->value('stock_qty'))->toBe('80.0000');

        $event = PaymentEvent::query()->firstOrFail();
        $dispatch = PaymentEventDispatch::query()->firstOrFail();

        expect($event->payment_intent_id)->toBe($intent->id)
            ->and($event->gross_amount)->toBe('50000.00')
            ->and($dispatch->status)->toBe(PaymentEventDispatch::STATUS_PROCESSED)
            ->and($dispatch->payment_intent_id)->toBe($intent->id);
    });

    it('treats duplicate events idempotently and flags mismatched duplicate captures', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();
        $payload = payFlowCapturedPayload($intent);

        payFlowWebhookRequest($this, $payload)->assertOk();
        payFlowWebhookRequest($this, $payload)->assertOk();
        expect(PaymentEvent::query()->count())->toBe(1)
            ->and(Order::query()->count())->toBe(1);

        $duplicate = payFlowCapturedPayload($intent);
        payFlowWebhookRequest($this, $duplicate)->assertOk();

        $ignored = PaymentEventDispatch::query()
            ->whereHas('paymentEvent', fn ($q) => $q->where('provider_event_id', 'sandbox:'.$duplicate['event_id']))
            ->firstOrFail();

        expect(PaymentEvent::query()->count())->toBe(2)
            ->and(Order::query()->count())->toBe(1)
            ->and($ignored->status)->toBe(PaymentEventDispatch::STATUS_IGNORED)
            ->and($ignored->last_error_code)->toBe('already_captured_or_settled');

        $anomaly = payFlowCapturedPayload($intent, ['gross_amount' => '24000.00']);
        payFlowWebhookRequest($this, $anomaly)->assertOk();

        $attention = PaymentEventDispatch::query()
            ->whereHas('paymentEvent', fn ($q) => $q->where('provider_event_id', 'sandbox:'.$anomaly['event_id']))
            ->firstOrFail();

        expect($intent->fresh()->captured_amount)->toBe('25000.00')
            ->and($attention->status)->toBe(PaymentEventDispatch::STATUS_NEEDS_ATTENTION)
            ->and($attention->last_error_code)->toBe('duplicate_capture_amount_anomaly');
    });

    it('records amount mismatch and late captures as captured_unsettled without creating an order', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        $mismatch = payFlowCapturedPayload($intent, ['gross_amount' => '24000.00']);
        payFlowWebhookRequest($this, $mismatch)->assertOk();

        $intent->refresh();
        expect($intent->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
            ->and($intent->captured_amount)->toBe('24000.00')
            ->and($intent->unsettled_reason)->toBe('amount_mismatch')
            ->and(Order::query()->count())->toBe(0);

        // Late capture after a terminal local cancel.
        $second = ($this->createDirectIntent)()->assertCreated();
        $late = PaymentIntent::query()->where('uuid', $second->json('data.uuid'))->firstOrFail();

        $this->postJson("/api/v1/pos/payment-intents/{$late->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        payFlowWebhookRequest($this, payFlowCapturedPayload($late))->assertOk();

        $late->refresh();
        expect($late->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
            ->and($late->captured_amount)->toBe('25000.00')
            ->and($late->unsettled_reason)->toBe('late_capture_after_terminal')
            ->and(Order::query()->count())->toBe(0);
    });

    it('handles unknown orders, chargebacks, pending notifications and provider terminal events', function () {
        $unknownPayload = [
            'event_id' => 'evt-unknown',
            'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
            'order_id' => 'SR-UNKNOWN-ORDER',
            'transaction_id' => 'SBX-EXT-UNKNOWN',
            'gross_amount' => '25000.00',
        ];
        payFlowWebhookRequest($this, $unknownPayload)->assertOk();

        $unknownDispatch = PaymentEventDispatch::query()
            ->whereHas('paymentEvent', fn ($q) => $q->where('provider_event_id', 'sandbox:evt-unknown'))
            ->firstOrFail();

        expect($unknownDispatch->status)->toBe(PaymentEventDispatch::STATUS_NEEDS_ATTENTION)
            ->and($unknownDispatch->last_error_code)->toBe('intent_not_found');

        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        payFlowWebhookRequest($this, [
            'event_id' => 'evt-chargeback',
            'event_type' => PaymentEvent::TYPE_PAYMENT_CHARGEBACK,
            'order_id' => $intent->merchant_order_id,
            'gross_amount' => '25000.00',
        ])->assertOk();

        payFlowWebhookRequest($this, [
            'event_id' => 'evt-pending',
            'event_type' => PaymentEvent::TYPE_PAYMENT_PENDING,
            'order_id' => $intent->merchant_order_id,
        ])->assertOk();

        expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING);

        payFlowWebhookRequest($this, [
            'event_id' => 'evt-expired',
            'event_type' => PaymentEvent::TYPE_PAYMENT_EXPIRED,
            'order_id' => $intent->merchant_order_id,
        ])->assertOk();

        expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_EXPIRED)
            ->and($intent->fresh()->failure_reason)->toBe('provider_expired');
    });

    it('blocks voiding a gateway-captured order permanently', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();
        payFlowWebhookRequest($this, payFlowCapturedPayload($intent))->assertOk();

        $order = Order::query()->findOrFail($intent->fresh()->settled_order_id);
        $movementCount = StockMovement::query()->count();

        Sanctum::actingAs($this->admin);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/void", [
                'expected_version' => $order->version,
                'reason' => 'Salah input pesanan',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'gateway_refund_required');
        $this->flushHeaders();

        expect($order->fresh()->status)->toBe(Order::STATUS_COMPLETED)
            ->and(StockMovement::query()->count())->toBe($movementCount);
    });
});

describe('Open Bill intent blockers and settlement', function () {

    it('blocks Open Bill mutations and manual settle while pending, then settles on capture', function () {
        $bill = ($this->makeOpenBill)();
        $created = ($this->createOpenBillIntent)($bill)->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.open_bill_id', $bill->id);

        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        // Second intent, add item and manual settle are all blocked.
        ($this->createOpenBillIntent)($bill)->assertStatus(409)
            ->assertJsonPath('code', 'payment_intent_pending');

        $this->postJson("/api/v1/pos/open-bills/{$bill->id}/items", [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ])->assertStatus(409)->assertJsonPath('code', 'payment_intent_pending');

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/pos/open-bills/{$bill->id}/settle", [
                'expected_version' => $bill->fresh()->version,
                'expected_grand_total' => '25000.00',
                'expected_rounding_mode' => 'none',
                'payments' => [['payment_method' => 'cash', 'amount' => '25000.00', 'cash_received' => '30000.00']],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'payment_intent_pending');
        $this->flushHeaders();

        $this->getJson("/api/v1/pos/open-bills/{$bill->id}")
            ->assertOk()
            ->assertJsonPath('data.payment_intent.uuid', $intent->uuid)
            ->assertJsonPath('data.payment_intent.status', 'pending');

        payFlowWebhookRequest($this, payFlowCapturedPayload($intent))->assertOk();

        $intent->refresh();
        $bill->refresh();

        expect($intent->status)->toBe(PaymentIntent::STATUS_SETTLED)
            ->and($bill->status)->toBe(OpenBill::STATUS_SETTLED)
            ->and($bill->settled_order_id)->toBe($intent->settled_order_id)
            ->and(OpenBillGroup::query()->findOrFail($bill->split_group_id)->closed_at)->not->toBeNull();

        $order = Order::query()->findOrFail($intent->settled_order_id);
        expect($order->grand_total)->toBe('25000.00')
            ->and(OrderPayment::query()->where('order_id', $order->id)->value('provider'))->toBe('sandbox');
    });

    it('records captured_unsettled when a product variant becomes inactive before settlement', function () {
        $bill = ($this->makeOpenBill)();
        $created = ($this->createOpenBillIntent)($bill)->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        DB::table('product_variants')->where('id', $this->variant->id)->update(['is_active' => false]);

        payFlowWebhookRequest($this, payFlowCapturedPayload($intent))->assertOk();

        $intent->refresh();
        expect($intent->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
            ->and($intent->captured_amount)->toBe('25000.00')
            ->and($intent->unsettled_reason)->toBe('product_inactive')
            ->and($bill->fresh()->status)->toBe(OpenBill::STATUS_OPEN)
            ->and(Order::query()->count())->toBe(0);
    });

    it('records captured_unsettled on insufficient stock for a captured intent', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        OutletIngredient::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->update(['stock_qty' => '0.0000']);

        payFlowWebhookRequest($this, payFlowCapturedPayload($intent))->assertOk();

        $intent->refresh();
        expect($intent->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
            ->and($intent->unsettled_reason)->toBe('insufficient_stock')
            ->and(Order::query()->count())->toBe(0);
    });

    it('keeps Open Bill mutations blocked while a captured_unsettled intent is unresolved', function () {
        $bill = ($this->makeOpenBill)();
        $created = ($this->createOpenBillIntent)($bill)->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        payFlowWebhookRequest($this, payFlowCapturedPayload($intent, ['gross_amount' => '24000.00']))
            ->assertOk();

        expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
            ->and($intent->fresh()->unsettled_resolved_at)->toBeNull();

        $this->postJson("/api/v1/pos/open-bills/{$bill->id}/items", [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'payment_unsettled_exists');
    });

    it('lazily expires a pending intent and releases the Open Bill blocker', function () {
        $bill = ($this->makeOpenBill)();
        $created = ($this->createOpenBillIntent)($bill)->assertCreated();
        $uuid = (string) $created->json('data.uuid');

        $this->travel(10)->minutes();

        $this->getJson("/api/v1/pos/payment-intents/{$uuid}")
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.qr_string', null);

        $intent = PaymentIntent::query()->where('uuid', $uuid)->firstOrFail();
        expect($intent->failure_reason)->toBe('lazy_expired');

        $this->postJson("/api/v1/pos/open-bills/{$bill->id}/items", [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ])->assertCreated();

        $this->travelBack();
    });
});

describe('shift close guard and post-close settlement', function () {

    it('blocks cashier close while pending and allows it after lazy expiry', function () {
        ($this->createDirectIntent)()->assertCreated();
        $shift = $this->cashierShift->fresh();

        $this->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/pos/shifts/{$shift->id}/close", [
                'expected_version' => $shift->version,
                'closing_balance' => '500000.00',
                'pin_code' => '123456',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'pending_payment_intents')
            ->assertJsonPath('payment_intents.0.status', 'pending');
        $this->flushHeaders();

        $this->travel(10)->minutes();

        $this->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/pos/shifts/{$shift->id}/close", [
                'expected_version' => $shift->fresh()->version,
                'closing_balance' => '500000.00',
                'pin_code' => '123456',
            ])
            ->assertOk();
        $this->flushHeaders();

        expect(PaymentIntent::query()->firstOrFail()->status)->toBe(PaymentIntent::STATUS_EXPIRED)
            ->and($shift->fresh()->status)->toBe(CashierShift::STATUS_CLOSED);

        $this->travelBack();
    });

    it('allows cashier close when only a direct captured_unsettled intent exists', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        payFlowWebhookRequest($this, payFlowCapturedPayload($intent, ['gross_amount' => '24000.00']))
            ->assertOk();

        $intent->refresh();
        expect($intent->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
            ->and($intent->unsettled_reason)->toBe('amount_mismatch');

        $shift = $this->cashierShift->fresh();

        $this->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/pos/shifts/{$shift->id}/close", [
                'expected_version' => $shift->version,
                'closing_balance' => '500000.00',
                'pin_code' => '123456',
            ])
            ->assertOk();
        $this->flushHeaders();

        expect($shift->fresh()->status)->toBe(CashierShift::STATUS_CLOSED)
            ->and($intent->fresh()->cashier_shift_id)->toBe($shift->id);
    });

    it('keeps a pending intent on the same shift across handover and lets the receiver read and cancel it', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();
        $receiver = User::factory()->create([
            'role' => Role::Cashier->value,
            'is_active' => true,
            'pin_code' => Hash::make('123456'),
        ]);
        UserOutlet::factory()->create([
            'user_id' => $receiver->id,
            'outlet_id' => $this->outlet->id,
            'is_primary' => true,
        ]);

        $shift = $this->cashierShift->fresh();

        $this->postJson("/api/v1/pos/shifts/{$shift->id}/handover", [
            'to_user_id' => $receiver->id,
            'pin_code' => '123456',
            'to_user_pin' => '123456',
            'amount_counted' => '500000.00',
            'notes' => 'Handover with pending payment intent',
        ])->assertOk();

        expect($shift->fresh()->user_id)->toBe($receiver->id)
            ->and($intent->fresh()->cashier_shift_id)->toBe($shift->id)
            ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING);

        Sanctum::actingAs($receiver);

        $this->getJson("/api/v1/pos/payment-intents/{$intent->uuid}")
            ->assertOk()
            ->assertJsonPath('data.uuid', $intent->uuid)
            ->assertJsonPath('data.status', 'pending');

        $this->postJson("/api/v1/pos/payment-intents/{$intent->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        expect($intent->fresh()->cashier_shift_id)->toBe($shift->id)
            ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED);
    });

    it('settles after shift close with settled_after_shift_close and excludes it from Z-report', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        $this->cashierShift->update([
            'status' => CashierShift::STATUS_CLOSED,
            'ended_at' => now(),
            'version' => (int) $this->cashierShift->version + 1,
        ]);

        payFlowWebhookRequest($this, payFlowCapturedPayload($intent))->assertOk();

        $intent->refresh();
        $order = Order::query()->findOrFail($intent->settled_order_id);

        expect($intent->status)->toBe(PaymentIntent::STATUS_SETTLED)
            ->and($intent->settled_after_shift_close)->toBeTrue()
            ->and($order->settled_after_shift_close)->toBeTrue();

        $summary = app(ShiftReconciliationService::class)->summarise($this->cashierShift->fresh(), now()->addMinute());
        expect($summary->orderCountCompleted)->toBe(0);
    });
});

describe('refresh, cancel and recovery commands', function () {

    it('refreshes a pending intent from the provider and settles when captured', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        $gateway = Mockery::mock(GatewayClientInterface::class);
        $gateway->shouldReceive('fetchStatus')
            ->once()
            ->with($intent->merchant_order_id, 'sandbox_default')
            ->andReturn(new GatewayStatusResult(
                status: GatewayStatusResult::STATUS_CAPTURED,
                capturedAmount: '25000.00',
                externalPaymentId: 'MOCK-EXT-REFRESH',
            ));
        $this->app->instance(GatewayClientInterface::class, $gateway);

        $this->postJson("/api/v1/pos/payment-intents/{$intent->uuid}/refresh")
            ->assertOk()
            ->assertJsonPath('data.status', 'settled');

        expect($intent->fresh()->settled_order_id)->not->toBeNull()
            ->and(Order::query()->count())->toBe(1);
    });

    it('does not cancel locally when the provider reports the charge was captured', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        $gateway = Mockery::mock(GatewayClientInterface::class);
        $gateway->shouldReceive('cancelCharge')
            ->once()
            ->with($intent->merchant_order_id, 'sandbox_default')
            ->andReturn(new GatewayStatusResult(
                status: GatewayStatusResult::STATUS_CAPTURED,
                capturedAmount: '25000.00',
                externalPaymentId: 'MOCK-EXT-CANCEL',
            ));
        $this->app->instance(GatewayClientInterface::class, $gateway);

        $this->postJson("/api/v1/pos/payment-intents/{$intent->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'settled');

        expect(Order::query()->count())->toBe(1);
    });

    it('expires due and stale qr-less pending intents via payment:intents:expire', function () {
        $first = ($this->createDirectIntent)()->assertCreated();
        $firstIntent = PaymentIntent::query()->where('uuid', $first->json('data.uuid'))->firstOrFail();

        $bill = ($this->makeOpenBill)();
        $second = ($this->createOpenBillIntent)($bill)->assertCreated();
        $secondIntent = PaymentIntent::query()->where('uuid', $second->json('data.uuid'))->firstOrFail();

        DB::table('payment_intents')
            ->where('id', $secondIntent->id)
            ->update(['qr_string' => null, 'updated_at' => now()]);

        $this->travel(2)->minutes();
        $this->artisan('payment:intents:expire')->assertSuccessful();

        expect($secondIntent->fresh()->status)->toBe(PaymentIntent::STATUS_EXPIRED)
            ->and($secondIntent->fresh()->failure_reason)->toBe('charge_creation_incomplete')
            ->and($firstIntent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING);

        $this->travel(10)->minutes();
        $this->artisan('payment:intents:expire')->assertSuccessful();

        expect($firstIntent->fresh()->status)->toBe(PaymentIntent::STATUS_EXPIRED)
            ->and($firstIntent->fresh()->failure_reason)->toBe('lazy_expired');

        $this->travelBack();
    });

    it('recovers captured intents without an order via payment:intents:retry-settlement', function () {
        $created = ($this->createDirectIntent)()->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $created->json('data.uuid'))->firstOrFail();

        DB::table('payment_intents')->where('id', $intent->id)->update([
            'status' => PaymentIntent::STATUS_CAPTURED,
            'captured_amount' => '25000.00',
            'captured_at' => now()->subMinutes(2),
            'updated_at' => now()->subMinutes(2),
        ]);

        $event = PaymentEvent::query()->create([
            'provider' => 'sandbox',
            'provider_event_id' => 'sandbox:evt-crash-1',
            'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
            'payment_intent_id' => $intent->id,
            'merchant_order_id' => $intent->merchant_order_id,
            'gross_amount' => '25000.00',
            'payload_sha256' => hash('sha256', 'crash'),
            'sanitized_payload' => ['event_id' => 'evt-crash-1'],
            'received_at' => now()->subMinutes(2),
        ]);
        $dispatch = PaymentEventDispatch::query()->create([
            'payment_event_id' => $event->id,
            'payment_intent_id' => $intent->id,
            'status' => PaymentEventDispatch::STATUS_PENDING,
            'attempts' => 0,
        ]);
        DB::table('payment_event_dispatches')->where('id', $dispatch->id)->update([
            'updated_at' => now()->subMinutes(2),
        ]);

        $this->artisan('payment:intents:retry-settlement')->assertSuccessful();

        expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_SETTLED)
            ->and($intent->fresh()->settled_order_id)->not->toBeNull()
            ->and(Order::query()->count())->toBe(1)
            ->and($dispatch->fresh()->status)->toBe(PaymentEventDispatch::STATUS_PROCESSED);
    });
});
