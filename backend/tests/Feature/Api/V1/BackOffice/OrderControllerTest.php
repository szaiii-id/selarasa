<?php

use App\Models\Order;
use App\Models\OutletIngredient;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(OrderApiWorld::class, RefreshDatabase::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();
});

describe('Back Office order access', function () {

    it('allows only admin and manager', function () {
        Sanctum::actingAs($this->cashier);
        $this->getJson($this->backOfficeOrdersUrl)->assertForbidden();

        Sanctum::actingAs($this->inventory);
        $this->getJson($this->backOfficeOrdersUrl)->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->getJson($this->backOfficeOrdersUrl)->assertOk();

        Sanctum::actingAs($this->manager);
        $this->getJson($this->backOfficeOrdersUrl)->assertOk();
    });

    it('forbids void for POS-only roles', function () {
        $order = $this->checkoutOrder();

        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 0,
                'reason' => 'Salah input pesanan',
            ])
            ->assertForbidden();
    });
});

describe('Back Office order monitoring', function () {

    it('lists orders with cashier and channel summaries', function () {
        $order = Order::factory()->create([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $this->cashierShift->id,
            'cashier_user_id' => $this->cashier->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson($this->backOfficeOrdersUrl)
            ->assertOk()
            ->assertJsonPath('data.0.id', $order->id)
            ->assertJsonPath('data.0.cashier.id', $this->cashier->id)
            ->assertJsonPath('data.0.channel.id', $this->channel->id);
    });

    it('filters by status', function () {
        Order::factory()->create([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $this->cashierShift->id,
            'cashier_user_id' => $this->cashier->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->getJson("{$this->backOfficeOrdersUrl}?status=voided")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });

    it('returns financials and the stock movement trail', function () {
        $order = $this->checkoutOrder();

        Sanctum::actingAs($this->admin);

        $this->getJson("{$this->backOfficeOrdersUrl}/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('data.financials.total_hpp', '20000.00')
            ->assertJsonPath('data.financials.gross_margin', '5000.00')
            ->assertJsonPath('data.financials.commission_amount', '0.00')
            ->assertJsonPath('data.items.0.hpp_status', 'complete')
            ->assertJsonPath('data.stock_movements.0.movement_type', 'SALE_OUT')
            ->assertJsonPath('data.stock_movements.0.raw_material.sku', $this->material->sku);
    });
});

describe('Back Office order void', function () {

    it('voids the order, reverses stock and replays the same key', function () {
        $order = $this->checkoutOrder();
        $key = $this->newIdempotencyKey();
        $payload = ['expected_version' => 0, 'reason' => 'Salah input pesanan'];

        Sanctum::actingAs($this->manager);

        $first = $this->withHeader('Idempotency-Key', $key)
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", $payload)
            ->assertOk()
            ->assertJsonPath('data.status', 'voided')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.void.void_reason', 'Salah input pesanan')
            ->assertJsonPath('data.stock_movements.1.movement_type', 'SALE_REVERSAL');

        expect($first->headers->get('Idempotent-Replay'))->toBeNull()
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(1)
            ->and((string) OutletIngredient::query()
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('100.0000');

        $second = $this->withHeader('Idempotency-Key', $key)
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", $payload)
            ->assertOk();

        expect($second->headers->get('Idempotent-Replay'))->toBe('true')
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(1);
    });

    it('rejects a second void with a new key', function () {
        $order = $this->checkoutOrder();

        Sanctum::actingAs($this->manager);

        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 0,
                'reason' => 'Salah input pesanan',
            ])
            ->assertOk();

        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 1,
                'reason' => 'Salah input pesanan',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'already_voided');
    });

    it('rejects a stale expected_version', function () {
        $order = $this->checkoutOrder();

        Sanctum::actingAs($this->manager);

        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 5,
                'reason' => 'Salah input pesanan',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'version_conflict');

        expect($order->fresh()->status)->toBe(Order::STATUS_COMPLETED);
    });

    it('requires the Idempotency-Key header', function () {
        $order = $this->checkoutOrder();

        Sanctum::actingAs($this->manager);

        $this->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
            'expected_version' => 0,
            'reason' => 'Salah input pesanan',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
    });
});
