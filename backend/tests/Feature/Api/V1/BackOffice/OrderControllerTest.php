<?php

use App\Models\Order;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\VariantRecipe;
use App\Services\Dining\OpenBillService;
use App\Services\Dining\OpenBillSettleService;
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

    it('voids a multi-item direct order sharing one raw material and reverses every SALE_OUT row', function () {
        $secondVariant = ProductVariant::factory()->create([
            'product_id' => $this->product->id,
            'default_price' => '10000.00',
            'is_default' => false,
        ]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $secondVariant->id,
            'price' => '25000.00',
            'is_available' => true,
        ]);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $secondVariant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '25000.00',
        ]);
        VariantRecipe::factory()->create([
            'product_variant_id' => $secondVariant->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->unit->id,
            'net_qty' => '5.0000',
        ]);

        $order = $this->checkoutOrder([
            'expected_grand_total' => '50000.00',
            'items' => [
                ['variant_id' => $this->variant->id, 'quantity' => 1, 'expected_unit_price' => '25000.00'],
                ['variant_id' => $secondVariant->id, 'quantity' => 1, 'expected_unit_price' => '25000.00'],
            ],
            'payments' => [['payment_method' => 'cash', 'amount' => '50000.00', 'cash_received' => '50000.00']],
        ]);

        $sales = StockMovement::query()
            ->where('movement_type', 'SALE_OUT')
            ->where('reference_id', "order:{$order->id}")
            ->orderBy('id')
            ->get();
        expect($sales)->toHaveCount(2)
            ->and($sales->pluck('raw_material_id')->unique()->all())->toBe([$this->material->id]);

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 0,
                'reason' => 'Salah input pesanan',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        $reversals = StockMovement::query()
            ->where('movement_type', 'SALE_REVERSAL')
            ->where('reference_id', "order:{$order->id}")
            ->orderBy('id')
            ->get();

        expect($reversals)->toHaveCount(2)
            ->and($reversals->pluck('reference_movement_id')->unique()->count())->toBe(2)
            ->and($reversals->pluck('idempotency_key')->unique()->count())->toBe(2)
            ->and($reversals->every(
                fn (StockMovement $movement): bool => str_contains((string) $movement->idempotency_key, "-sale-{$movement->reference_movement_id}-reversal")
            ))->toBeTrue()
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('100.0000');
    });

    it('voids a multi-item open bill order sharing one raw material and reverses every SALE_OUT row', function () {
        $openBills = app(OpenBillService::class);
        $bill = $openBills->open($this->cashierShift, ['channel_id' => $this->channel->id], $this->cashier);

        foreach ([1, 2] as $_) {
            $openBills->addItem($this->cashierShift->fresh(), $bill->fresh(), [
                'expected_version' => $bill->fresh()->version,
                'variant_id' => $this->variant->id,
                'quantity' => 1,
                'selected_option_ids' => [],
            ], $this->cashier);
        }

        $bill = $bill->fresh();
        $openBills->fire($this->cashierShift->fresh(), $bill, $bill->version, $this->newIdempotencyKey(), $this->cashier);
        $bill->refresh();

        $order = app(OpenBillSettleService::class)->settle(
            $this->cashierShift->fresh(),
            $bill,
            $bill->version,
            '50000.00',
            'none',
            [['payment_method' => 'cash', 'amount' => '50000.00', 'cash_received' => '50000.00']],
            $this->newIdempotencyKey(),
            $this->cashier,
        );

        $sales = StockMovement::query()
            ->where('movement_type', 'SALE_OUT')
            ->where('reference_id', "order:{$order->id}")
            ->orderBy('id')
            ->get();
        expect($sales)->toHaveCount(2)
            ->and($sales->pluck('raw_material_id')->unique()->all())->toBe([$this->material->id]);

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 0,
                'reason' => 'Salah input pesanan',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        $reversals = StockMovement::query()
            ->where('movement_type', 'SALE_REVERSAL')
            ->where('reference_id', "order:{$order->id}")
            ->orderBy('id')
            ->get();

        expect($reversals)->toHaveCount(2)
            ->and($reversals->pluck('reference_movement_id')->unique()->count())->toBe(2)
            ->and($reversals->pluck('idempotency_key')->unique()->count())->toBe(2)
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('100.0000');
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
