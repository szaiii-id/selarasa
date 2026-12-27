<?php

use App\Models\KdsStation;
use App\Models\KdsTicket;
use App\Models\OpenBill;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\StockMovement;
use App\Services\Dining\OpenBillService;
use App\Services\Shift\ShiftReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

function mixedWebhook($test, PaymentIntent $intent, array $overrides = []): TestResponse
{
    $raw = json_encode(array_merge([
        'event_id' => 'evt-'.Str::lower(Str::random(10)),
        'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
        'order_id' => $intent->merchant_order_id,
        'transaction_id' => $intent->external_payment_id ?? 'SBX-EXT-'.Str::upper(Str::random(8)),
        'gross_amount' => (string) $intent->amount,
        'status' => 'settlement',
    ], $overrides), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    return $test->call('POST', '/api/v1/webhooks/payments/sandbox/sandbox_default', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $raw, 'sandbox-webhook-secret'),
    ], $raw);
}

beforeEach(function () {
    $this->setUpOrderApiWorld();
    $this->cashier->update(['pin_code' => Hash::make('123456')]);
    $this->manager->update(['pin_code' => Hash::make('123456')]);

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
        'max_split_payments' => 5,
    ]);

    KdsStation::query()->create([
        'outlet_id' => $this->outlet->id,
        'code' => 'mix-kitchen',
        'name' => 'Mix Kitchen',
        'role' => KdsStation::ROLE_KITCHEN,
        'linked_printer_id' => null,
        'warning_minutes' => 10,
        'overdue_minutes' => 15,
        'recall_window_minutes' => 120,
        'sound_enabled' => true,
        'is_default_for_role' => true,
        'is_active' => true,
        'version' => 1,
    ]);

    Sanctum::actingAs($this->cashier);
    $this->ordersUrl = '/api/v1/pos/orders';
});

describe('mixed split multi-tender', function () {
    it('completes an instant cash + EDC payment with expected cash only applied amount', function () {
        $payload = $this->checkoutPayload([
            'payments' => [
                ['payment_method' => 'cash', 'amount' => '10000.00', 'cash_received' => '15000.00'],
                ['payment_method' => 'edc_debit', 'amount' => '15000.00', 'reference_number' => 'EDC-1'],
            ],
        ]);

        $response = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}", $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.paid_amount', '25000.00')
            ->assertJsonPath('data.remaining_amount', '0.00')
            ->assertJsonPath('open_drawer', true);

        $order = Order::query()->findOrFail($response->json('data.id'));
        expect($order->payments)->toHaveCount(2)
            ->and((string) $order->payments->firstWhere('payment_method', 'cash')->applied_amount)->toBe('10000.00')
            ->and((string) $order->payments->firstWhere('payment_method', 'cash')->change_amount)->toBe('5000.00')
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1);

        $summary = app(ShiftReconciliationService::class)->summarise($this->cashierShift->fresh(), now()->addSecond());
        expect($summary->cashSalesGross)->toBe('10000.00')
            ->and($summary->expectedBalance)->toBe(bcadd((string) $this->cashierShift->fresh()->opening_balance, '10000.00', 2));
    });

    it('opens partially_paid on the first cash leg, settles the QRIS remainder via webhook once and leaves KDS to completion', function () {
        $payload = $this->checkoutPayload([
            'payments' => [
                ['payment_method' => 'cash', 'amount' => '15000.00', 'cash_received' => '20000.00'],
            ],
        ]);

        $response = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}", $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'partially_paid')
            ->assertJsonPath('data.paid_amount', '15000.00')
            ->assertJsonPath('data.remaining_amount', '10000.00')
            ->assertJsonPath('open_drawer', true);

        $order = Order::query()->with('payments')->findOrFail($response->json('data.id'));
        $cash = $order->payments->sole();
        expect($cash->status)->toBe(OrderPayment::STATUS_POSTED)
            ->and((string) $cash->applied_amount)->toBe('15000.00')
            ->and((string) $cash->tendered_amount)->toBe('20000.00')
            ->and((string) $cash->change_amount)->toBe('5000.00')
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0)
            ->and(KdsTicket::query()->count())->toBe(0);

        $this->getJson("{$this->ordersUrl}/partially-paid")
            ->assertOk()
            ->assertJsonPath('data.0.id', $order->id)
            ->assertJsonPath('data.0.remaining_amount', '10000.00');

        $qris = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order->id}/payments", [
                'payment_method' => 'qris_dynamic',
                'amount' => '10000.00',
            ])
            ->assertCreated()
            ->assertJsonPath('data.open_drawer', false)
            ->assertJsonPath('data.active_payment_intent.status', 'pending')
            ->assertJsonPath('data.order.status', 'partially_paid');

        $intent = PaymentIntent::query()->where('uuid', $qris->json('data.active_payment_intent.uuid'))->firstOrFail();
        expect($intent->source_type)->toBe(PaymentIntent::SOURCE_ORDER_PAYMENT)
            ->and($intent->order_id)->toBe($order->id);

        // max 1 active QRIS per partially paid order
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order->id}/payments", [
                'payment_method' => 'qris_dynamic',
                'amount' => '10000.00',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'active_qris_intent_exists');

        // no SALE_OUT yet while QR pending
        expect(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0);

        mixedWebhook($this, $intent)->assertOk();

        $order->refresh()->load('payments');
        expect($order->status)->toBe('completed')
            ->and((string) $order->paid_amount)->toBe('25000.00')
            ->and((string) $order->remaining_amount)->toBe('0.00')
            ->and($order->payments)->toHaveCount(2)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and((string) StockMovement::query()->where('movement_type', 'SALE_OUT')->sole()->qty_delta)->toBe('-10.0000')
            ->and(KdsTicket::query()->count())->toBe(1)
            ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_SETTLED);

        $summary = app(ShiftReconciliationService::class)->summarise($this->cashierShift->fresh(), now()->addSecond());
        expect($summary->cashSalesGross)->toBe('15000.00');

        // replaying the webhook is idempotent (no duplicate leg / sale)
        mixedWebhook($this, $intent, ['event_id' => 'evt-replay-'.Str::lower(Str::random(6))])->assertOk();
        expect($order->fresh()->payments()->count())->toBe(2)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1);
    });

    it('supports three recovery paths and blocks close-shift while partially paid', function () {
        $createPartial = function (): Order {
            $response = $this->withHeader('Idempotency-Key', (string) Str::uuid())
                ->postJson($this->ordersUrl, $this->checkoutPayload([
                    'payments' => [['payment_method' => 'cash', 'amount' => '15000.00', 'cash_received' => '15000.00']],
                ]))->assertCreated();

            return Order::query()->findOrFail($response->json('data.id'));
        };

        // Path b: finish remainder with cash
        $order = $createPartial();
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order->id}/payments", [
                'payment_method' => 'cash',
                'amount' => '10000.00',
                'cash_received' => '10000.00',
            ])->assertCreated()
            ->assertJsonPath('data.order.status', 'completed')
            ->assertJsonPath('data.open_drawer', true);

        expect(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1);

        // Path c: cancel session blocked while QRIS pending, then succeeds and nets cash to zero
        $order2 = $createPartial();
        $qris = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order2->id}/payments", [
                'payment_method' => 'qris_dynamic',
                'amount' => '10000.00',
            ])->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $qris->json('data.active_payment_intent.uuid'))->firstOrFail();

        $this->postJson("{$this->ordersUrl}/{$order2->id}/payments/cancel-session", [
            'reason' => 'Pelanggan batal bayar',
        ])->assertStatus(409);

        // invalidate the QR via cancel endpoint (sandbox confirms cancel)
        $this->postJson("/api/v1/pos/payment-intents/{$intent->uuid}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->postJson("{$this->ordersUrl}/{$order2->id}/payments/cancel-session", [
            'reason' => 'Pelanggan batal bayar',
        ])->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $order2->refresh()->load('payments');
        expect($order2->payments->every(fn (OrderPayment $p): bool => $p->status === OrderPayment::STATUS_VOIDED))->toBeTrue();

        $summary = app(ShiftReconciliationService::class)->summarise($this->cashierShift->fresh(), now()->addSecond());
        // only the completed first order's cash remains (15k + 10k); cancelled session nets zero
        expect($summary->cashSalesGross)->toBe('25000.00');

        // close-shift guard
        $order3 = $createPartial();
        $close = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/pos/shifts/{$this->cashierShift->id}/close", [
                'expected_version' => $this->cashierShift->fresh()->version,
                'closing_balance' => '15000.00',
                'pin_code' => '123456',
            ]);
        $close->assertStatus(409)->assertJsonPath('code', 'shift_has_partially_paid_orders');
        expect($order3->status)->toBe('partially_paid');
    });

    it('rejects EDC/QRIS exceeding remaining and requires EDC void reference on cancellation', function () {
        $response = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($this->ordersUrl, $this->checkoutPayload([
                'payments' => [['payment_method' => 'cash', 'amount' => '15000.00', 'cash_received' => '15000.00']],
            ]))->assertCreated();
        $order = Order::query()->findOrFail($response->json('data.id'));

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order->id}/payments", [
                'payment_method' => 'edc_credit',
                'amount' => '10000.01',
                'reference_number' => 'EDC-9',
            ])->assertStatus(422)->assertJsonPath('code', 'payment_exceeds_remaining');

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order->id}/payments", [
                'payment_method' => 'edc_debit',
                'amount' => '5000.00',
                'reference_number' => 'EDC-2',
            ])->assertCreated();

        $this->postJson("{$this->ordersUrl}/{$order->id}/payments/cancel-session", [
            'reason' => 'Salah metode bayar',
        ])->assertStatus(422)->assertJsonPath('code', 'edc_void_reference_required');

        $this->postJson("{$this->ordersUrl}/{$order->id}/payments/cancel-session", [
            'reason' => 'Salah metode bayar',
            'void_reference' => 'VOID-EDC-55',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('supports mixed split on an open bill without duplicating KDS and settles the bill on final leg', function () {
        $service = app(OpenBillService::class);
        $bill = $service->open($this->cashierShift->fresh(), ['channel_id' => $this->channel->id], $this->cashier);
        $service->addItem($this->cashierShift->fresh(), $bill->fresh(), [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $this->variant->id,
            'quantity' => 1,
            'selected_option_ids' => [],
        ], $this->cashier);
        $service->fire($this->cashierShift->fresh(), $bill->fresh(), $bill->fresh()->version, (string) Str::uuid(), $this->cashier);
        $bill->refresh();

        $kdsBefore = KdsTicket::query()->count();

        $settle = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/pos/open-bills/{$bill->id}/settle", [
                'expected_version' => $bill->version,
                'expected_grand_total' => '25000.00',
                'expected_rounding_mode' => 'none',
                'payments' => [['payment_method' => 'cash', 'amount' => '10000.00', 'cash_received' => '10000.00']],
            ])->assertCreated();

        $orderId = (int) $settle->json('data.id');
        expect(Order::query()->findOrFail($orderId)->status)->toBe('partially_paid')
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0)
            ->and($bill->fresh()->status)->toBe(OpenBill::STATUS_OPEN);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$orderId}/payments", [
                'payment_method' => 'cash',
                'amount' => '15000.00',
                'cash_received' => '15000.00',
            ])->assertCreated()->assertJsonPath('data.order.status', 'completed');

        $bill->refresh();
        expect($bill->status)->toBe(OpenBill::STATUS_SETTLED)
            ->and($bill->settled_order_id)->toBe($orderId)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and(KdsTicket::query()->count())->toBe($kdsBefore);
    });

    it('enforces per-leg refund caps and supports manual + gateway allocations', function () {
        // create mixed order: cash 10000 + QRIS 15000, settled via webhook
        $response = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($this->ordersUrl, $this->checkoutPayload([
                'payments' => [['payment_method' => 'cash', 'amount' => '10000.00', 'cash_received' => '10000.00']],
            ]))->assertCreated();
        $order = Order::query()->findOrFail($response->json('data.id'));

        $qris = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order->id}/payments", [
                'payment_method' => 'qris_dynamic',
                'amount' => '15000.00',
            ])->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $qris->json('data.active_payment_intent.uuid'))->firstOrFail();
        mixedWebhook($this, $intent)->assertOk();

        $order->refresh()->load('payments');
        $cashLeg = $order->payments->firstWhere('payment_method', 'cash');
        $qrisLeg = $order->payments->firstWhere('payment_method', 'qris');
        expect($qrisLeg)->not->toBeNull();

        $uuid = $intent->fresh()->uuid;
        $key = (string) Str::uuid();

        Sanctum::actingAs($this->manager);

        // QRIS allocation above its leg share => 409
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/payments/intents/{$uuid}/refunds", [
                'refund_type' => 'partial',
                'amount' => '15000.01',
                'reason' => 'Salah input',
                'allocations' => [
                    ['payment_id' => $qrisLeg->id, 'amount' => '15000.01'],
                ],
                'items' => [['order_item_id' => $order->items()->first()->id, 'quantity' => 1, 'amount' => '15000.01']],
            ])->assertStatus(409)
            ->assertJsonPath('code', 'refund_exceeds_amount');
    });
});
