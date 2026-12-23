<?php

use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\Contracts\Repositories\OrderRepositoryInterface;
use App\DTOs\Order\CheckoutOrderData;
use App\Enums\Role;
use App\Exceptions\GracePeriodExhaustedException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\NoOpenShiftException;
use App\Exceptions\OrderCatalogChangedException;
use App\Exceptions\OrderInsufficientStockException;
use App\Exceptions\PaymentValidationException;
use App\Exceptions\ShiftNotOpenException;
use App\Models\CashierShift;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\Order\OrderCheckoutService;
use App\Support\OrderChannelConfigHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->cashier = User::factory()->create(['role' => Role::Cashier]);

    $this->masterShift = Shift::factory()->create([
        'start_time' => '00:00:00',
        'end_time' => '23:59:59',
    ]);

    $this->cashierShift = CashierShift::factory()->create([
        'outlet_id' => $this->outlet->id,
        'user_id' => $this->cashier->id,
        'shift_id' => $this->masterShift->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    $this->channel = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_DIRECT]);
    $this->channelConfig = OutletSalesChannel::factory()->create([
        'outlet_id' => $this->outlet->id,
        'sales_channel_id' => $this->channel->id,
    ]);

    $this->service = app(OrderCheckoutService::class);

    $this->key = fn (): string => (string) Str::uuid();

    $this->channelHash = fn (): string => OrderChannelConfigHash::make(
        $this->channelConfig->fresh(),
        $this->channel->fresh(),
    );

    $this->sellableProduct = function (array $productAttributes = [], string $channelPrice = '25000.00'): array {
        $product = Product::factory()->create(array_merge(['stock_mode' => 'none'], $productAttributes));
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'default_price' => '10000.00',
        ]);

        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'price' => $channelPrice,
            'is_available' => true,
        ]);

        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => $channelPrice,
        ]);

        return [$product, $variant];
    };

    $this->stockedMaterial = function (
        string $stock = '100.0000',
        string $wac = '5000.00',
        string $yield = '100.00',
    ): array {
        $unit = Unit::factory()->create();
        $material = RawMaterial::factory()->create([
            'base_unit_id' => $unit->id,
            'yield_percent' => $yield,
            'unit' => 'gr',
        ]);

        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => $stock,
            'wac_unit_cost' => $wac,
            'inventory_value' => bcmul($stock, $wac, 4),
            'needs_cost_baseline' => false,
        ]);

        return [$material, $unit];
    };

    $this->addRecipe = function (ProductVariant $variant, RawMaterial $material, Unit $unit, string $netQty = '10.0000'): void {
        VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
            'unit_id' => $unit->id,
            'net_qty' => $netQty,
        ]);
    };

    $this->item = fn (ProductVariant $variant, int $quantity = 1, array $overrides = []): array => array_merge([
        'variant_id' => $variant->id,
        'quantity' => $quantity,
    ], $overrides);

    $this->checkoutData = function (array $items, array $overrides = []): CheckoutOrderData {
        $payment = $overrides['payment'] ?? ['method' => 'cash', 'cash_received' => '100000.00'];
        unset($overrides['payment']);

        // Every variant in this world is priced 25000.00 on the channel.
        $total = '0';

        foreach ($items as $item) {
            $total = bcadd($total, bcmul('25000.00', (string) ($item['quantity'] ?? 1), 2), 2);
        }

        $total = (string) ($overrides['expected_grand_total'] ?? $total);

        $line = $payment['method'] === 'cash'
            ? ['payment_method' => 'cash', 'amount' => $total, 'cash_received' => $payment['cash_received'] ?? '100000.00']
            : ['payment_method' => 'external_aggregator', 'amount' => $total, 'external_reference' => $payment['external_reference'] ?? null];

        return CheckoutOrderData::fromArray(array_merge([
            'channel_id' => $this->channel->id,
            'expected_channel_config_hash' => ($this->channelHash)(),
            'expected_grand_total' => '25000.00',
            'items' => $items,
            'payments' => [$line],
        ], $overrides));
    };
});

describe('OrderCheckoutService happy path', function () {

    it('persists the order, snapshots and cash payment', function () {
        [$product, $variant] = ($this->sellableProduct)();

        $result = $this->service->checkout(
            ($this->checkoutData)([
                ($this->item)($variant, 2, [
                    'expected_unit_price' => '25000.00',
                    'notes' => 'Less ice',
                ]),
            ], [
                'expected_grand_total' => '50000.00',
                'customer_note' => 'Tanpa sedotan',
                'payment' => ['method' => 'cash', 'cash_received' => '100000.00'],
            ]),
            ($this->key)(),
            $this->cashier,
        );

        expect($result->replayed)->toBeFalse();

        $order = $result->order;

        expect($order->status)->toBe(Order::STATUS_COMPLETED)
            ->and($order->outlet_id)->toBe($this->outlet->id)
            ->and($order->cashier_shift_id)->toBe($this->cashierShift->id)
            ->and($order->cashier_user_id)->toBe($this->cashier->id)
            ->and($order->version)->toBe(0)
            ->and($order->completed_at)->not->toBeNull()
            ->and($order->is_grace_period_order)->toBeFalse()
            ->and($order->has_stock_warning)->toBeFalse()
            ->and($order->order_number)->toStartWith("ORD-{$this->outlet->code}-")
            ->and($order->grand_total)->toBe('50000.00')
            ->and($order->subtotal_amount)->toBe('50000.00');

        $item = $order->items->sole();

        expect($item->product_id)->toBe($product->id)
            ->and($item->product_variant_id)->toBe($variant->id)
            ->and($item->product_name_snapshot)->toBe($product->name)
            ->and($item->variant_name_snapshot)->toBe($variant->name)
            ->and($item->sku_snapshot)->toBe($variant->sku)
            ->and($item->unit_base_price)->toBe('25000.00')
            ->and($item->unit_modifiers_total)->toBe('0.00')
            ->and($item->unit_price)->toBe('25000.00')
            ->and($item->quantity)->toBe(2)
            ->and($item->line_subtotal)->toBe('50000.00')
            ->and($item->notes)->toBe('Less ice')
            ->and($item->hpp_status)->toBe('not_applicable');

        $payment = $order->payments->sole();

        expect($payment->payment_method)->toBe('cash')
            ->and($payment->amount)->toBe('50000.00')
            ->and($payment->cash_received)->toBe('100000.00')
            ->and($payment->change_amount)->toBe('50000.00')
            ->and($payment->external_reference)->toBeNull()
            ->and($payment->paid_at)->not->toBeNull();

        expect($order->customer_note)->toBe('Tanpa sedotan');
    });

    it('issues no stock movement for a product that does not track stock', function () {
        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'none']);

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        expect(StockMovement::query()->count())->toBe(0);
    });

    it('snapshots channel rates and prices tax and service charge', function () {
        $this->channelConfig->update([
            'tax_rate_percent' => '10.00',
            'service_charge_rate_percent' => '5.00',
            'commission_percent' => '20.00',
            'version' => 1,
        ]);

        [, $variant] = ($this->sellableProduct)();

        // 25000 subtotal, 1250 service charge, tax 10% of (25000 + 1250) = 2625.
        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'expected_grand_total' => '28875.00',
            ]),
            ($this->key)(),
            $this->cashier,
        );

        $order = $result->order;

        expect($order->tax_rate_percent_snapshot)->toBe('10.00')
            ->and($order->service_charge_rate_percent_snapshot)->toBe('5.00')
            ->and($order->commission_percent_snapshot)->toBe('20.00')
            ->and($order->subtotal_amount)->toBe('25000.00')
            ->and($order->service_charge_amount)->toBe('1250.00')
            ->and($order->tax_amount)->toBe('2625.00')
            ->and($order->grand_total)->toBe('28875.00')
            ->and($order->commission_amount)->toBe('5000.00')
            ->and($order->net_proceeds)->toBe('20000.00');
    });
});

describe('OrderCheckoutService idempotency', function () {

    it('replays the original order for the same key and payload', function () {
        [, $variant] = ($this->sellableProduct)();
        $key = ($this->key)();
        $data = ($this->checkoutData)([($this->item)($variant)]);

        $first = $this->service->checkout($data, $key, $this->cashier);
        $second = $this->service->checkout($data, $key, $this->cashier);

        expect($second->replayed)->toBeTrue()
            ->and($second->order->id)->toBe($first->order->id)
            ->and(Order::query()->count())->toBe(1);
    });

    it('does not deduct stock twice on replay', function () {
        [$material, $unit] = ($this->stockedMaterial)();
        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);
        ($this->addRecipe)($variant, $material, $unit, '10.0000');

        $key = ($this->key)();
        $data = ($this->checkoutData)([($this->item)($variant)]);

        $this->service->checkout($data, $key, $this->cashier);
        $this->service->checkout($data, $key, $this->cashier);

        expect(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and((string) OutletIngredient::query()
                ->where('raw_material_id', $material->id)
                ->value('stock_qty'))->toBe('90.0000');
    });

    it('rejects the same key with a different payload', function () {
        [, $variant] = ($this->sellableProduct)();
        $key = ($this->key)();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            $key,
            $this->cashier,
        );

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'payment' => ['method' => 'cash', 'cash_received' => '90000.00'],
            ]),
            $key,
            $this->cashier,
        );
    })->throws(IdempotencyConflictException::class);

    it('requires a UUID v4 idempotency key', function () {
        [, $variant] = ($this->sellableProduct)();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            'not-a-uuid',
            $this->cashier,
        );
    })->throws(ValidationException::class);
});

describe('OrderCheckoutService idempotency collision', function () {

    it('replays the winning order when the unique key is hit during insert', function () {
        [$material, $unit] = ($this->stockedMaterial)();
        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);
        ($this->addRecipe)($variant, $material, $unit, '1.0000');

        $key = ($this->key)();
        $data = ($this->checkoutData)([($this->item)($variant)]);
        $winner = $this->service->checkout($data, $key, $this->cashier);

        $repository = Mockery::mock(OrderRepositoryInterface::class);

        // Fast path, in-transaction check, then the 23505 handler: only the
        // third lookup sees the winner, so the insert really hits the unique
        // index instead of replaying early.
        $repository->shouldReceive('findByIdempotencyKey')
            ->times(3)
            ->andReturn(null, null, $winner->order);

        $this->app->instance(OrderRepositoryInterface::class, $repository);

        $result = app(OrderCheckoutService::class)->checkout($data, $key, $this->cashier);

        expect($result->replayed)->toBeTrue()
            ->and($result->order->id)->toBe($winner->order->id)
            ->and(Order::query()->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1);
    });

    it('returns a conflict when the colliding key carried another payload', function () {
        [$material, $unit] = ($this->stockedMaterial)();
        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);
        ($this->addRecipe)($variant, $material, $unit, '1.0000');

        $key = ($this->key)();
        $winner = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            $key,
            $this->cashier,
        );

        $repository = Mockery::mock(OrderRepositoryInterface::class);
        $repository->shouldReceive('findByIdempotencyKey')->times(3)->andReturn(null, null, $winner->order);
        $this->app->instance(OrderRepositoryInterface::class, $repository);

        $conflicting = ($this->checkoutData)([($this->item)($variant)], [
            'payment' => ['method' => 'cash', 'cash_received' => '60000.00'],
        ]);

        expect(fn () => app(OrderCheckoutService::class)->checkout($conflicting, $key, $this->cashier))
            ->toThrow(IdempotencyConflictException::class);

        // The failed attempt rolled back completely: no second order, no
        // extra SALE_OUT, and the sequence still points at the winner.
        expect(Order::query()->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and(DB::table('outlet_order_sequences')->count())->toBe(1)
            ->and((int) DB::table('outlet_order_sequences')->value('last_value'))->toBe(1);
    });
});

describe('OrderCheckoutService shift guards', function () {

    it('requires an open cashier shift', function () {
        $other = User::factory()->create(['role' => Role::Cashier]);
        [, $variant] = ($this->sellableProduct)();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $other,
        );
    })->throws(NoOpenShiftException::class);

    it('allows exactly one grace-period order on an overtime shift', function () {
        $this->masterShift->update(['start_time' => '08:00:00', 'end_time' => '17:00:00']);
        $this->travelTo(now($this->outlet->timezone)->setTime(18, 0));

        [, $variant] = ($this->sellableProduct)();

        $first = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        expect($first->order->is_grace_period_order)->toBeTrue();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(GracePeriodExhaustedException::class);

    it('does not mark a checkout inside shift hours as grace period', function () {
        $this->masterShift->update(['start_time' => '08:00:00', 'end_time' => '17:00:00']);
        $this->travelTo(now($this->outlet->timezone)->setTime(12, 0));

        [, $variant] = ($this->sellableProduct)();

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        expect($result->order->is_grace_period_order)->toBeFalse();
    });

    it('keeps the grace slot occupied after the order is voided', function () {
        $this->masterShift->update(['start_time' => '08:00:00', 'end_time' => '17:00:00']);
        $this->travelTo(now($this->outlet->timezone)->setTime(18, 0));

        [, $variant] = ($this->sellableProduct)();

        $first = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        DB::table('orders')->where('id', $first->order->id)->update([
            'status' => Order::STATUS_VOIDED,
            'voided_at' => now(),
            'voided_by' => $this->cashier->id,
            'void_reason' => 'Salah input',
            'version' => 1,
            'updated_at' => now(),
        ]);

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(GracePeriodExhaustedException::class);
});

describe('OrderCheckoutService shift lock', function () {

    it('rejects a shift that closed between lookup and lock', function () {
        [, $variant] = ($this->sellableProduct)();

        $staleShift = $this->cashierShift;
        $staleShift->update(['status' => CashierShift::STATUS_CLOSED]);

        $repository = Mockery::mock(CashierShiftRepositoryInterface::class);
        $repository->shouldReceive('findOpenShiftByUser')->once()->andReturn($staleShift);
        $this->app->instance(CashierShiftRepositoryInterface::class, $repository);

        app(OrderCheckoutService::class)->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(ShiftNotOpenException::class);
});

describe('OrderCheckoutService catalog revalidation', function () {

    it('rejects a stale channel config hash', function () {
        [, $variant] = ($this->sellableProduct)();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'expected_channel_config_hash' => 'sha256:stale',
            ]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(OrderCatalogChangedException::class);

    it('reports the channel config change', function () {
        [, $variant] = ($this->sellableProduct)();

        try {
            $this->service->checkout(
                ($this->checkoutData)([($this->item)($variant)], [
                    'expected_channel_config_hash' => 'sha256:stale',
                ]),
                ($this->key)(),
                $this->cashier,
            );
        } catch (OrderCatalogChangedException $exception) {
            expect($exception->changes())->toHaveCount(1)
                ->and($exception->changes()[0]['type'])->toBe('channel_config_changed');

            return;
        }

        $this->fail('Expected OrderCatalogChangedException.');
    });

    it('rejects a changed unit price', function () {
        [, $variant] = ($this->sellableProduct)();

        $this->service->checkout(
            ($this->checkoutData)([
                ($this->item)($variant, 1, ['expected_unit_price' => '24000.00']),
            ]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(OrderCatalogChangedException::class);

    it('rejects a changed grand total', function () {
        [, $variant] = ($this->sellableProduct)();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'expected_grand_total' => '24000.00',
            ]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(OrderCatalogChangedException::class);

    it('rejects a variant without an explicit channel price', function () {
        [, $variant] = ($this->sellableProduct)();

        OutletVariantChannelPrice::query()->where('product_variant_id', $variant->id)->delete();

        try {
            $this->service->checkout(
                ($this->checkoutData)([($this->item)($variant)]),
                ($this->key)(),
                $this->cashier,
            );
        } catch (OrderCatalogChangedException $exception) {
            expect($exception->changes()[0])->toMatchArray([
                'variant_id' => $variant->id,
                'type' => 'unavailable',
                'reason' => 'channel_price_missing',
            ]);

            return;
        }

        $this->fail('Expected OrderCatalogChangedException.');
    });

    it('rejects a variant that is sold out at the outlet', function () {
        [, $variant] = ($this->sellableProduct)();

        OutletProductVariant::query()->where('product_variant_id', $variant->id)->update([
            'is_available' => false,
            'unavailable_reason' => 'Habis',
        ]);

        try {
            $this->service->checkout(
                ($this->checkoutData)([($this->item)($variant)]),
                ($this->key)(),
                $this->cashier,
            );
        } catch (OrderCatalogChangedException $exception) {
            expect($exception->changes()[0])->toMatchArray([
                'variant_id' => $variant->id,
                'type' => 'unavailable',
                'reason' => 'outlet_sold_out',
            ]);

            return;
        }

        $this->fail('Expected OrderCatalogChangedException.');
    });
});

describe('OrderCheckoutService modifier validation', function () {

    beforeEach(function () {
        $this->modifierGroup = ModifierGroup::factory()->create([
            'selection_type' => 'single',
            'min_select' => 0,
            'max_select' => 1,
        ]);
        $this->modifierOption = ModifierOption::factory()->create([
            'modifier_group_id' => $this->modifierGroup->id,
            'default_price_delta' => '0.00',
        ]);

        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->modifierOption->id,
            'price_delta' => '1000.00',
        ]);
        OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->modifierOption->id,
            'sales_channel_id' => $this->channel->id,
            'price_delta' => '3000.00',
        ]);
    });

    it('snapshots modifiers at the explicit channel price', function () {
        [$product, $variant] = ($this->sellableProduct)();

        ProductModifierGroup::factory()->create([
            'product_id' => $product->id,
            'modifier_group_id' => $this->modifierGroup->id,
        ]);

        $result = $this->service->checkout(
            ($this->checkoutData)([
                ($this->item)($variant, 1, [
                    'selected_option_ids' => [$this->modifierOption->id],
                    'expected_unit_price' => '28000.00',
                    'expected_modifier_price_deltas' => [(string) $this->modifierOption->id => '3000.00'],
                ]),
            ], [
                'expected_grand_total' => '28000.00',
            ]),
            ($this->key)(),
            $this->cashier,
        );

        $item = $result->order->items->sole();
        $modifier = $item->modifiers->sole();

        expect($item->unit_base_price)->toBe('25000.00')
            ->and($item->unit_modifiers_total)->toBe('3000.00')
            ->and($item->unit_price)->toBe('28000.00')
            ->and($modifier->modifier_group_id)->toBe($this->modifierGroup->id)
            ->and($modifier->modifier_option_id)->toBe($this->modifierOption->id)
            ->and($modifier->group_name_snapshot)->toBe($this->modifierGroup->name)
            ->and($modifier->option_name_snapshot)->toBe($this->modifierOption->name)
            ->and($modifier->price_delta_snapshot)->toBe('3000.00');
    });

    it('rejects a changed modifier price delta', function () {
        [$product, $variant] = ($this->sellableProduct)();

        ProductModifierGroup::factory()->create([
            'product_id' => $product->id,
            'modifier_group_id' => $this->modifierGroup->id,
        ]);

        $this->service->checkout(
            ($this->checkoutData)([
                ($this->item)($variant, 1, [
                    'selected_option_ids' => [$this->modifierOption->id],
                    'expected_modifier_price_deltas' => [(string) $this->modifierOption->id => '2000.00'],
                ]),
            ], [
                'expected_grand_total' => '28000.00',
            ]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(OrderCatalogChangedException::class);

    it('rejects a missing required modifier group', function () {
        $this->modifierGroup->update(['min_select' => 1]);
        [$product, $variant] = ($this->sellableProduct)();

        ProductModifierGroup::factory()->create([
            'product_id' => $product->id,
            'modifier_group_id' => $this->modifierGroup->id,
        ]);

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(ValidationException::class);

    it('rejects more than one option in a single-select group', function () {
        $second = ModifierOption::factory()->create([
            'modifier_group_id' => $this->modifierGroup->id,
        ]);
        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $second->id,
        ]);
        OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $second->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        [$product, $variant] = ($this->sellableProduct)();

        ProductModifierGroup::factory()->create([
            'product_id' => $product->id,
            'modifier_group_id' => $this->modifierGroup->id,
        ]);

        $this->service->checkout(
            ($this->checkoutData)([
                ($this->item)($variant, 1, [
                    'selected_option_ids' => [$this->modifierOption->id, $second->id],
                ]),
            ], [
                'expected_grand_total' => '31000.00',
            ]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(ValidationException::class);
});

describe('OrderCheckoutService payment rules', function () {

    it('rejects an aggregator payment method on a direct channel', function () {
        [, $variant] = ($this->sellableProduct)();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'payment' => ['method' => 'external_aggregator', 'external_reference' => 'AGG-1'],
            ]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(PaymentValidationException::class);

    it('rejects cash below the grand total', function () {
        [, $variant] = ($this->sellableProduct)();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'payment' => ['method' => 'cash', 'cash_received' => '10000.00'],
            ]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(PaymentValidationException::class);

    it('records an aggregator payment with an external reference', function () {
        $this->channel->update(['channel_type' => SalesChannel::TYPE_AGGREGATOR]);
        [, $variant] = ($this->sellableProduct)();

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'payment' => ['method' => 'external_aggregator', 'external_reference' => 'GOFOOD-123'],
            ]),
            ($this->key)(),
            $this->cashier,
        );

        $payment = $result->order->payments->sole();

        expect($payment->payment_method)->toBe('external_aggregator')
            ->and($payment->amount)->toBe('25000.00')
            ->and($payment->cash_received)->toBeNull()
            ->and($payment->change_amount)->toBe('0.00')
            ->and($payment->external_reference)->toBe('GOFOOD-123');
    });

    it('requires an external reference for aggregator payments', function () {
        $this->channel->update(['channel_type' => SalesChannel::TYPE_AGGREGATOR]);
        [, $variant] = ($this->sellableProduct)();

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'payment' => ['method' => 'external_aggregator'],
            ]),
            ($this->key)(),
            $this->cashier,
        );
    })->throws(PaymentValidationException::class);
});

describe('OrderCheckoutService stock deduction', function () {

    it('writes one SALE_OUT per material in ascending id order', function () {
        [$first, $firstUnit] = ($this->stockedMaterial)('100.0000', '2000.00');
        [$second, $secondUnit] = ($this->stockedMaterial)('50.0000', '5000.00');

        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);
        ($this->addRecipe)($variant, $second, $secondUnit, '5.0000');
        ($this->addRecipe)($variant, $first, $firstUnit, '10.0000');

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant, 2)], [
                'expected_grand_total' => '50000.00',
            ]),
            ($this->key)(),
            $this->cashier,
        );

        $movements = StockMovement::query()
            ->where('movement_type', 'SALE_OUT')
            ->orderBy('id')
            ->get();

        expect($movements)->toHaveCount(2)
            ->and($movements[0]->raw_material_id)->toBe($first->id)
            ->and($movements[0]->qty_delta)->toBe('-20.0000')
            ->and($movements[0]->outlet_id)->toBe($this->outlet->id)
            ->and($movements[0]->reference_id)->toBe('order:'.$result->order->id)
            ->and($movements[0]->idempotency_key)->toBe('order-'.$result->order->id.'-sale-'.$first->id)
            ->and($movements[1]->raw_material_id)->toBe($second->id)
            ->and($movements[1]->qty_delta)->toBe('-10.0000')
            ->and($movements[1]->idempotency_key)->toBe('order-'.$result->order->id.'-sale-'.$second->id);

        expect((string) OutletIngredient::query()
            ->where('raw_material_id', $first->id)
            ->value('stock_qty'))->toBe('80.0000')
            ->and((string) OutletIngredient::query()
                ->where('raw_material_id', $second->id)
                ->value('stock_qty'))->toBe('40.0000');
    });

    it('deducts the gross quantity when the material has a yield loss', function () {
        [$material, $unit] = ($this->stockedMaterial)('100.0000', '1000.00', '80.00');

        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);
        ($this->addRecipe)($variant, $material, $unit, '8.0000');

        $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        // net 8 / 80% yield = gross 10.
        expect((string) OutletIngredient::query()
            ->where('raw_material_id', $material->id)
            ->value('stock_qty'))->toBe('90.0000');
    });

    it('snapshots HPP and stock warning status', function () {
        [$material, $unit] = ($this->stockedMaterial)('100.0000', '5000.00');

        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);
        ($this->addRecipe)($variant, $material, $unit, '2.0000');

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant, 2)], [
                'expected_grand_total' => '50000.00',
            ]),
            ($this->key)(),
            $this->cashier,
        );

        $order = $result->order;
        $item = $order->items->sole();

        expect($item->hpp_status)->toBe('complete')
            ->and($item->unit_hpp_snapshot)->toBe('10000.00')
            ->and($item->line_hpp_snapshot)->toBe('20000.00')
            ->and($order->hpp_status)->toBe('complete')
            ->and($order->total_hpp_snapshot)->toBe('20000.00')
            ->and($order->has_stock_warning)->toBeFalse();
    });

    it('still sells a recipe product with a missing recipe and flags it', function () {
        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        $item = $result->order->items->sole();

        expect($item->hpp_status)->toBe('missing_recipe')
            ->and($item->unit_hpp_snapshot)->toBeNull()
            ->and($result->order->hpp_status)->toBe('missing_recipe')
            ->and($result->order->total_hpp_snapshot)->toBeNull()
            ->and($result->order->has_stock_warning)->toBeTrue()
            ->and(StockMovement::query()->count())->toBe(0);
    });

    it('deducts stock and records HPP for a direct-stock product with a recipe line', function () {
        [$material, $unit] = ($this->stockedMaterial)();

        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'direct']);
        ($this->addRecipe)($variant, $material, $unit, '2.0000');

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        expect(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and($result->order->items->sole()->hpp_status)->toBe('complete')
            ->and($result->order->has_stock_warning)->toBeFalse();
    });

    it('pins missing_recipe for a direct-stock product without a recipe', function () {
        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'direct']);

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        // Contract until finished-goods stock exists: a direct product with
        // no recipe line is an incomplete HPP, never silently "not applicable".
        expect(StockMovement::query()->count())->toBe(0)
            ->and($result->order->items->sole()->hpp_status)->toBe('missing_recipe')
            ->and($result->order->total_hpp_snapshot)->toBeNull()
            ->and($result->order->has_stock_warning)->toBeTrue();
    });

    it('rolls the whole checkout back when stock is insufficient', function () {
        [$material, $unit] = ($this->stockedMaterial)('1.0000', '5000.00');

        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);
        ($this->addRecipe)($variant, $material, $unit, '10.0000');

        try {
            $this->service->checkout(
                ($this->checkoutData)([($this->item)($variant)]),
                ($this->key)(),
                $this->cashier,
            );

            $this->fail('Expected OrderInsufficientStockException.');
        } catch (OrderInsufficientStockException $exception) {
            $errors = $exception->errors();

            expect($errors)->toHaveCount(1)
                ->and($errors[0]['raw_material_name'])->toBe($material->name)
                ->and($errors[0]['sku'])->toBe($material->sku)
                ->and(array_keys($errors[0]))->toBe(['raw_material_name', 'sku']);
        }

        expect(Order::query()->count())->toBe(0)
            ->and(StockMovement::query()->count())->toBe(0)
            ->and(DB::table('outlet_order_sequences')->count())->toBe(0)
            ->and((string) OutletIngredient::query()
                ->where('raw_material_id', $material->id)
                ->value('stock_qty'))->toBe('1.0000');
    });

    it('reuses the rolled-back order number after a failed checkout', function () {
        [$material, $unit] = ($this->stockedMaterial)('1.0000', '5000.00');

        [, $variant] = ($this->sellableProduct)(['stock_mode' => 'recipe']);
        ($this->addRecipe)($variant, $material, $unit, '10.0000');

        try {
            $this->service->checkout(
                ($this->checkoutData)([($this->item)($variant)]),
                ($this->key)(),
                $this->cashier,
            );
        } catch (OrderInsufficientStockException) {
            // expected
        }

        OutletIngredient::query()
            ->where('raw_material_id', $material->id)
            ->update(['stock_qty' => '100.0000', 'inventory_value' => '500000.0000']);

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)]),
            ($this->key)(),
            $this->cashier,
        );

        expect($result->order->order_number)->toEndWith('-0001');
    });

    it('uses the outlet of the cashier shift, not the configured default', function () {
        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-77', 'timezone' => 'Asia/Makassar']);

        $this->cashierShift->update(['outlet_id' => $otherOutlet->id]);
        OutletSalesChannel::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        $product = Product::factory()->create(['stock_mode' => 'recipe']);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        OutletProductVariant::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'product_variant_id' => $variant->id,
            'price' => '30000.00',
        ]);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'product_variant_id' => $variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '30000.00',
        ]);

        $unit = Unit::factory()->create();
        $material = RawMaterial::factory()->create([
            'base_unit_id' => $unit->id,
            'yield_percent' => '100.00',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => '10.0000',
            'wac_unit_cost' => '1000.00',
            'inventory_value' => '10000.0000',
            'needs_cost_baseline' => false,
        ]);
        VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
            'unit_id' => $unit->id,
            'net_qty' => '2.0000',
        ]);

        $result = $this->service->checkout(
            ($this->checkoutData)([($this->item)($variant)], [
                'expected_grand_total' => '30000.00',
                'expected_channel_config_hash' => OrderChannelConfigHash::make(
                    OutletSalesChannel::query()
                        ->where('outlet_id', $otherOutlet->id)
                        ->where('sales_channel_id', $this->channel->id)
                        ->firstOrFail(),
                    $this->channel,
                ),
            ]),
            ($this->key)(),
            $this->cashier,
        );

        expect($result->order->outlet_id)->toBe($otherOutlet->id)
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $otherOutlet->id)
                ->where('raw_material_id', $material->id)
                ->value('stock_qty'))->toBe('8.0000')
            ->and(OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $material->id)
                ->exists())->toBeFalse();

        $movement = StockMovement::query()->where('movement_type', 'SALE_OUT')->sole();

        expect($movement->outlet_id)->toBe($otherOutlet->id)
            ->and($movement->qty_delta)->toBe('-2.0000');
    });
});
