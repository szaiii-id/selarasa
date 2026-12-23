<?php

use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OutletPaymentSetting;
use App\Models\OutletVariantChannelPrice;
use App\Models\SalesChannel;
use App\Support\OrderChannelConfigHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(OrderApiWorld::class, RefreshDatabase::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();

    $this->channelPrice = OutletVariantChannelPrice::query()
        ->where('product_variant_id', $this->variant->id)
        ->where('sales_channel_id', $this->channel->id)
        ->firstOrFail();
    $this->channelPrice->update(['price' => '25085.00']);

    $this->paymentSetting = OutletPaymentSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail();
    $this->paymentSetting->update(['cash_rounding_mode' => 'nearest_100']);

    Sanctum::actingAs($this->cashier);

    $this->splitPayload = fn (array $payments, array $overrides = []): array => $this->checkoutPayload(array_merge([
        'expected_grand_total' => '25085.00',
        'expected_rounding_mode' => 'nearest_100',
        'items' => [['variant_id' => $this->variant->id, 'quantity' => 1, 'expected_unit_price' => '25085.00']],
        'payments' => $payments,
    ], $overrides));
});

describe('split payment', function () {

    it('rounds only the cash remainder and stores both tender rows', function () {
        $response = $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, ($this->splitPayload)([
                ['payment_method' => 'qris', 'amount' => '10000.00', 'reference_number' => 'QRIS-1'],
                ['payment_method' => 'cash', 'amount' => '15100.00', 'cash_received' => '20000.00'],
            ]))
            ->assertCreated()
            ->assertJsonPath('data.rounding_amount', '15.00')
            ->assertJsonPath('data.total_paid', '25100.00')
            ->assertJsonCount(2, 'data.payments');

        $payments = collect($response->json('data.payments'))->keyBy('payment_method');

        expect($payments['qris']['amount'])->toBe('10000.00')
            ->and($payments['cash']['amount'])->toBe('15100.00')
            ->and($payments['cash']['change_amount'])->toBe('4900.00')
            ->and($payments['qris']['provider'])->toBe('manual')
            ->and($payments['qris']['payment_status'])->toBe('captured');

        $orderId = (int) $response->json('data.id');

        expect(Order::query()->findOrFail($orderId)->rounding_amount)->toBe('15.00')
            ->and(OrderPayment::query()->where('order_id', $orderId)->count())->toBe(2)
            ->and(OrderPayment::query()->where('order_id', $orderId)->where('payment_method', 'cash')->value('cash_received'))->toBe('20000.00');
    });

    it('accepts two non-cash tenders that sum to the bill', function () {
        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, ($this->splitPayload)([
                ['payment_method' => 'qris', 'amount' => '15085.00'],
                ['payment_method' => 'qris', 'amount' => '10000.00'],
            ], ['expected_rounding_mode' => null]))
            ->assertCreated()
            ->assertJsonPath('data.rounding_amount', '0.00');
    });

    it('rejects two cash lines', function () {
        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, ($this->splitPayload)([
                ['payment_method' => 'cash', 'amount' => '15100.00', 'cash_received' => '20000.00'],
                ['payment_method' => 'cash', 'amount' => '10000.00', 'cash_received' => '10000.00'],
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'duplicate_cash_payment');
    });

    it('rejects non-cash at or above the bill when cash is present', function () {
        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, ($this->splitPayload)([
                ['payment_method' => 'qris', 'amount' => '25085.00'],
                ['payment_method' => 'cash', 'amount' => '15100.00', 'cash_received' => '20000.00'],
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'non_cash_exceeds_total');
    });

    it('rejects a stale rounding mode with 409', function () {
        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, ($this->splitPayload)([
                ['payment_method' => 'cash', 'amount' => '25100.00', 'cash_received' => '30000.00'],
            ], ['expected_rounding_mode' => 'nearest_500']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'payment_config_changed');
    });

    it('rejects a disabled method', function () {
        $this->paymentSetting->update(['enabled_payment_methods' => ['cash']]);

        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, ($this->splitPayload)([
                ['payment_method' => 'qris', 'amount' => '25085.00'],
            ], ['expected_rounding_mode' => null]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'payment_method_disabled');
    });

    it('rejects client-managed fields', function () {
        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, ($this->splitPayload)([
                ['payment_method' => 'cash', 'amount' => '25100.00', 'cash_received' => '30000.00', 'provider' => 'xendit'],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payments.0.provider']);
    });

    it('rejects split payments on aggregator channels', function () {
        $this->channel->update(['channel_type' => SalesChannel::TYPE_AGGREGATOR]);

        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, ($this->splitPayload)([
                ['payment_method' => 'qris', 'amount' => '10000.00'],
                ['payment_method' => 'cash', 'amount' => '15100.00', 'cash_received' => '20000.00'],
            ], [
                'expected_rounding_mode' => null,
                'expected_channel_config_hash' => OrderChannelConfigHash::make($this->channelConfig->fresh(), $this->channel->fresh()),
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'invalid_aggregator_payment');
    });
});
