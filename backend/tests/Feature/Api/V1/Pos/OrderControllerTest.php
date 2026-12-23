<?php

use App\Models\Order;
use App\Models\OutletIngredient;
use App\Models\OutletVariantChannelPrice;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(OrderApiWorld::class, RefreshDatabase::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();
});

describe('POS order access', function () {

    it('requires authentication and a POS role', function () {
        $this->getJson($this->posOrdersUrl)->assertUnauthorized();

        Sanctum::actingAs($this->inventory);
        $this->getJson($this->posOrdersUrl)->assertForbidden();
    });

    it('requires an open shift for every POS role', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson("{$this->posOrdersUrl}/quote", $this->quotePayload())
            ->assertStatus(409)
            ->assertJsonPath('code', 'no_open_shift');
    });
});

describe('POS order quote', function () {

    it('returns the server bill without cost or commission', function () {
        Sanctum::actingAs($this->cashier);

        $response = $this->postJson("{$this->posOrdersUrl}/quote", $this->quotePayload())
            ->assertOk()
            ->assertJsonPath('data.grand_total', '25000.00')
            ->assertJsonPath('data.subtotal_amount', '25000.00')
            ->assertJsonPath('data.channel_config_hash', $this->channelHash)
            ->assertJsonPath('data.items.0.unit_price', '25000.00')
            ->assertJsonPath('data.items.0.quantity', 1);

        expect($this->sensitiveKeysIn($response->json(), [
            'hpp', 'total_hpp', 'unit_hpp', 'line_hpp', 'hpp_status',
            'commission_amount', 'commission_percent', 'net_proceeds',
            'merchant_payout_estimate', 'wac_unit_cost', 'unit_cost', 'inventory_value',
        ]))->toBe([]);
    });

    it('reports a catalog change when the channel price disappears', function () {
        Sanctum::actingAs($this->cashier);

        OutletVariantChannelPrice::query()
            ->where('product_variant_id', $this->variant->id)
            ->delete();

        $this->postJson("{$this->posOrdersUrl}/quote", $this->quotePayload())
            ->assertStatus(409)
            ->assertJsonPath('code', 'catalog_changed')
            ->assertJsonPath('changes.0.type', 'unavailable');
    });
});

describe('POS order checkout', function () {

    it('requires the Idempotency-Key header', function () {
        Sanctum::actingAs($this->cashier);

        $this->postJson($this->posOrdersUrl, $this->checkoutPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
    });

    it('creates the order and replays the same key', function () {
        Sanctum::actingAs($this->cashier);

        $key = $this->newIdempotencyKey();
        $payload = $this->checkoutPayload();

        $first = $this->withHeader('Idempotency-Key', $key)
            ->postJson($this->posOrdersUrl, $payload)
            ->assertCreated();

        expect($first->headers->get('Idempotent-Replay'))->toBeNull();

        $second = $this->withHeader('Idempotency-Key', $key)
            ->postJson($this->posOrdersUrl, $payload)
            ->assertCreated();

        expect($second->headers->get('Idempotent-Replay'))->toBe('true')
            ->and($second->json('data.id'))->toBe($first->json('data.id'))
            ->and(Order::query()->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1);
    });

    it('rejects the same key with a different payload', function () {
        Sanctum::actingAs($this->cashier);

        $key = $this->newIdempotencyKey();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson($this->posOrdersUrl, $this->checkoutPayload())
            ->assertCreated();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson($this->posOrdersUrl, $this->checkoutPayload([
                'payment' => ['method' => 'cash', 'cash_received' => '60000.00'],
            ]))
            ->assertStatus(409)
            ->assertJsonPath('code', 'idempotency_conflict');
    });

    it('rejects a stale expected price', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, $this->checkoutPayload([
                'items' => [[
                    'variant_id' => $this->variant->id,
                    'quantity' => 1,
                    'expected_unit_price' => '24000.00',
                ]],
            ]))
            ->assertStatus(409)
            ->assertJsonPath('code', 'catalog_changed')
            ->assertJsonPath('changes.0.type', 'price_changed');

        expect(Order::query()->count())->toBe(0);
    });

    it('rolls back on insufficient stock without leaking balances', function () {
        Sanctum::actingAs($this->cashier);

        OutletIngredient::query()
            ->where('raw_material_id', $this->material->id)
            ->update(['stock_qty' => '1.0000', 'inventory_value' => '5000.0000']);

        $response = $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, $this->checkoutPayload())
            ->assertStatus(409)
            ->assertJsonPath('code', 'insufficient_stock')
            ->assertJsonPath('errors.0.raw_material_name', $this->material->name)
            ->assertJsonPath('errors.0.sku', $this->material->sku);

        expect(array_keys($response->json('errors.0')))->toBe(['raw_material_name', 'sku'])
            ->and(Order::query()->count())->toBe(0)
            ->and(StockMovement::query()->count())->toBe(0);
    });
});

describe('POS order history', function () {

    it('lists only the orders of the open shift', function () {
        $own = $this->checkoutOrder();

        $otherCashier = $this->cashierForSecondShift();
        $other = $this->checkoutOrder([], $otherCashier);

        Sanctum::actingAs($this->cashier);

        $response = $this->getJson($this->posOrdersUrl)->assertOk();

        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.id'))->toBe($own->id)
            ->and($response->json('data.0.id'))->not->toBe($other->id);
    });

    it('hides an order from another shift behind a 404', function () {
        $this->checkoutOrder();

        $otherCashier = $this->cashierForSecondShift();
        $other = $this->checkoutOrder([], $otherCashier);

        Sanctum::actingAs($this->cashier);

        $this->getJson("{$this->posOrdersUrl}/{$other->id}")->assertNotFound();
    });

    it('returns the receipt of an own order', function () {
        $order = $this->checkoutOrder();

        $response = $this->getJson("{$this->posOrdersUrl}/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('data.payments.0.payment_method', 'cash')
            ->assertJsonPath('data.items.0.quantity', 1);

        expect($this->sensitiveKeysIn($response->json(), [
            'hpp', 'total_hpp', 'unit_hpp', 'line_hpp', 'hpp_status',
            'commission_amount', 'commission_percent', 'net_proceeds',
            'merchant_payout_estimate', 'wac_unit_cost', 'unit_cost', 'inventory_value',
        ]))->toBe([]);
    });
});
