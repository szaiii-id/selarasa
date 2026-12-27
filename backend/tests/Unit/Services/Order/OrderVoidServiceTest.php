<?php

use App\DTOs\Order\CheckoutOrderData;
use App\Enums\Role;
use App\Exceptions\GracePeriodExhaustedException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\OrderVoidConflictException;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\OrderVoid;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentIntent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\Order\OrderCheckoutService;
use App\Services\Order\OrderVoidService;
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
    $this->manager = User::factory()->create(['role' => Role::Manager]);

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

    $this->checkout = app(OrderCheckoutService::class);
    $this->service = app(OrderVoidService::class);

    $this->key = fn (): string => (string) Str::uuid();

    // Builds a recipe product (channel price 25000) plus one stocked material
    // and returns [variant, material, unit].
    $this->recipeProduct = function (
        string $stock = '100.0000',
        string $wac = '5000.00',
        string $netQty = '10.0000',
    ): array {
        $product = Product::factory()->create(['stock_mode' => 'recipe']);
        $variant = ProductVariant::factory()->create([
            'product_id' => $product->id,
            'default_price' => '10000.00',
        ]);

        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'price' => '25000.00',
        ]);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '25000.00',
        ]);

        $unit = Unit::factory()->create();
        $material = RawMaterial::factory()->create([
            'base_unit_id' => $unit->id,
            'yield_percent' => '100.00',
        ]);

        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => $stock,
            'wac_unit_cost' => $wac,
            'inventory_value' => bcmul($stock, $wac, 4),
            'needs_cost_baseline' => false,
        ]);

        VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
            'unit_id' => $unit->id,
            'net_qty' => $netQty,
        ]);

        return [$variant, $material, $unit];
    };

    $this->checkoutOrder = function (ProductVariant $variant, int $quantity = 1): Order {
        $data = CheckoutOrderData::fromArray([
            'channel_id' => $this->channel->id,
            'expected_channel_config_hash' => OrderChannelConfigHash::make($this->channelConfig, $this->channel),
            'expected_grand_total' => bcmul('25000.00', (string) $quantity, 2),
            'items' => [
                ['variant_id' => $variant->id, 'quantity' => $quantity],
            ],
            'payments' => [['payment_method' => 'cash', 'amount' => bcmul('25000.00', (string) $quantity, 2), 'cash_received' => '1000000.00']],
        ]);

        return $this->checkout->checkout($data, (string) Str::uuid(), $this->cashier)->order;
    };

    $this->voidOrder = fn (Order $order, int $version, string $reason, ?string $key = null) => $this->service->void(
        $order,
        $version,
        $reason,
        $key ?? (string) Str::uuid(),
        $this->manager,
    );
});

describe('OrderVoidService', function () {

    it('voids an order and reverses its SALE_OUT rows', function () {
        [$variant, $material] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);

        $sale = StockMovement::query()->where('movement_type', 'SALE_OUT')->sole();

        $result = ($this->voidOrder)($order, 0, 'Salah input pesanan');

        expect($result->replayed)->toBeFalse();

        $voided = $result->order;

        expect($voided->status)->toBe(Order::STATUS_VOIDED)
            ->and($voided->version)->toBe(1)
            ->and($voided->voided_at)->not->toBeNull()
            ->and($voided->voided_by)->toBe($this->manager->id)
            ->and($voided->void_reason)->toBe('Salah input pesanan');

        $reversal = StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->sole();

        expect($reversal->reference_movement_id)->toBe($sale->id)
            ->and($reversal->raw_material_id)->toBe($material->id)
            ->and($reversal->qty_delta)->toBe('10.0000')
            ->and($reversal->unit_cost_snapshot)->toBe($sale->unit_cost_snapshot)
            ->and((string) OutletIngredient::query()
                ->where('raw_material_id', $material->id)
                ->value('stock_qty'))->toBe('100.0000')
            ->and((string) OutletIngredient::query()
                ->where('raw_material_id', $material->id)
                ->value('wac_unit_cost'))->toBe('5000.0000');
    });

    it('voids an order that produced no stock movement', function () {
        $product = Product::factory()->create(['stock_mode' => 'none']);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'price' => '25000.00',
        ]);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '25000.00',
        ]);

        $order = ($this->checkoutOrder)($variant);

        $result = ($this->voidOrder)($order, 0, 'Pelanggan membatalkan');

        expect($result->order->status)->toBe(Order::STATUS_VOIDED)
            ->and(StockMovement::query()->count())->toBe(0);
    });

    it('reverses multiple materials in ascending material id order', function () {
        [$variant, $first, $firstUnit] = ($this->recipeProduct)();

        $second = RawMaterial::factory()->create([
            'base_unit_id' => $firstUnit->id,
            'yield_percent' => '100.00',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $second->id,
            'stock_qty' => '50.0000',
            'wac_unit_cost' => '2000.00',
            'inventory_value' => '100000.0000',
            'needs_cost_baseline' => false,
        ]);
        VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $second->id,
            'unit_id' => $firstUnit->id,
            'net_qty' => '5.0000',
        ]);

        $order = ($this->checkoutOrder)($variant);

        ($this->voidOrder)($order, 0, 'Salah input pesanan');

        $sales = StockMovement::query()
            ->where('movement_type', 'SALE_OUT')
            ->orderBy('raw_material_id')
            ->get();
        $reversals = StockMovement::query()
            ->where('movement_type', 'SALE_REVERSAL')
            ->orderBy('id')
            ->get();
        $reversalsBySale = $reversals->keyBy('reference_movement_id');

        expect($reversals)->toHaveCount(2)
            ->and($reversals->pluck('raw_material_id')->all())->toBe([$first->id, $second->id])
            ->and($reversalsBySale[$sales[0]->id]->idempotency_key)
            ->toBe("order-{$order->id}-sale-{$sales[0]->id}-reversal")
            ->and($reversalsBySale[$sales[1]->id]->idempotency_key)
            ->toBe("order-{$order->id}-sale-{$sales[1]->id}-reversal");
    });

    it('keeps the legacy reversal key for historical SALE_OUT rows without an order item', function () {
        [$variant, $material] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);
        $sale = StockMovement::query()->where('movement_type', 'SALE_OUT')->sole();

        DB::transaction(function () use ($sale): void {
            DB::statement('SET LOCAL session_replication_role = replica');
            DB::table('stock_movements')->where('id', $sale->id)->update(['order_item_id' => null]);
        });

        ($this->voidOrder)($order, 0, 'Salah input pesanan');

        $reversal = StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->sole();

        expect($reversal->idempotency_key)->toBe("order-{$order->id}-reversal-{$material->id}")
            ->and($reversal->reference_movement_id)->toBe($sale->id)
            ->and((string) OutletIngredient::query()
                ->where('raw_material_id', $material->id)
                ->value('stock_qty'))->toBe('100.0000');
    });

    it('replays the void for the same key and payload', function () {
        [$variant] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);
        $key = ($this->key)();

        $first = ($this->voidOrder)($order, 0, 'Salah input pesanan', $key);
        $second = ($this->voidOrder)($order, 0, 'Salah input pesanan', $key);

        expect($second->replayed)->toBeTrue()
            ->and($second->order->id)->toBe($first->order->id)
            ->and($second->order->version)->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(1)
            ->and(OrderVoid::query()->count())->toBe(1);
    });

    it('rejects the same key with a different payload', function () {
        [$variant] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);
        $key = ($this->key)();

        ($this->voidOrder)($order, 0, 'Salah input pesanan', $key);

        ($this->voidOrder)($order, 0, 'Alasan yang berbeda', $key);
    })->throws(IdempotencyConflictException::class);

    it('rejects a second void with a new key', function () {
        [$variant] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);

        ($this->voidOrder)($order, 0, 'Salah input pesanan');

        try {
            ($this->voidOrder)($order->fresh(), 1, 'Salah input pesanan');
        } catch (OrderVoidConflictException $exception) {
            expect($exception->code())->toBe(OrderVoidConflictException::CODE_ALREADY_VOIDED);

            return;
        }

        $this->fail('Expected OrderVoidConflictException.');
    });

    it('rejects a stale expected_version without reversing anything', function () {
        [$variant] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);

        try {
            ($this->voidOrder)($order, 3, 'Salah input pesanan');
        } catch (OrderVoidConflictException $exception) {
            expect($exception->code())->toBe(OrderVoidConflictException::CODE_VERSION_CONFLICT);
        }

        expect($order->fresh()->status)->toBe(Order::STATUS_COMPLETED)
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(0)
            ->and(OrderVoid::query()->count())->toBe(0);
    });

    it('validates reason length', function (string $reason) {
        [$variant] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);

        ($this->voidOrder)($order, 0, $reason);
    })->with(['ab', str_repeat('a', 256)])->throws(ValidationException::class);

    it('requires a UUID v4 idempotency key', function () {
        [$variant] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);

        ($this->voidOrder)($order, 0, 'Salah input pesanan', 'not-a-uuid');
    })->throws(ValidationException::class);

    it('allows void after the shift is closed without touching its snapshot', function () {
        [$variant] = ($this->recipeProduct)();
        $order = ($this->checkoutOrder)($variant);

        $this->cashierShift->update([
            'status' => CashierShift::STATUS_CLOSED,
            'expected_balance' => '123.45',
            'closing_balance' => '120.00',
            'variance' => '-3.45',
            'ended_at' => now(),
        ]);

        $shiftUpdatedAt = $this->cashierShift->fresh()->updated_at->toDateTimeString();

        $result = ($this->voidOrder)($order, 0, 'Koreksi setelah shift tutup');

        $shift = $this->cashierShift->fresh();

        // A post-close void is a correction row for reconciliation; the
        // closed shift's cash snapshot (Z-report) must never move.
        expect($result->order->status)->toBe(Order::STATUS_VOIDED)
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(1)
            ->and($shift->status)->toBe(CashierShift::STATUS_CLOSED)
            ->and($shift->expected_balance)->toBe('123.45')
            ->and($shift->closing_balance)->toBe('120.00')
            ->and($shift->variance)->toBe('-3.45')
            ->and($shift->updated_at->toDateTimeString())->toBe($shiftUpdatedAt);
    });

    it('keeps the grace-period slot occupied after the void', function () {
        $this->masterShift->update(['start_time' => '08:00:00', 'end_time' => '17:00:00']);
        $this->travelTo(now($this->outlet->timezone)->setTime(18, 0));

        [$variant] = ($this->recipeProduct)();

        $order = ($this->checkoutOrder)($variant);

        expect($order->is_grace_period_order)->toBeTrue();

        ($this->voidOrder)($order, 0, 'Salah input pesanan');

        $data = CheckoutOrderData::fromArray([
            'channel_id' => $this->channel->id,
            'expected_channel_config_hash' => OrderChannelConfigHash::make($this->channelConfig, $this->channel),
            'expected_grand_total' => '25000.00',
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
            'payments' => [['payment_method' => 'cash', 'amount' => '25000.00', 'cash_received' => '100000.00']],
        ]);

        $this->checkout->checkout($data, (string) Str::uuid(), $this->cashier);
    })->throws(GracePeriodExhaustedException::class);

    it('rejects void when the order has a pending_review intent or open dispute', function () {
        [$variant] = ($this->recipeProduct)();
        $pendingReviewOrder = ($this->checkoutOrder)($variant);
        $disputedOrder = ($this->checkoutOrder)($variant);

        $makeIntent = function (Order $order, array $overrides): PaymentIntent {
            $uuid = (string) Str::uuid();

            return PaymentIntent::query()->create(array_merge([
                'uuid' => $uuid,
                'outlet_id' => $order->outlet_id,
                'cashier_shift_id' => $order->cashier_shift_id,
                'created_by_user_id' => $this->cashier->id,
                'source_type' => PaymentIntent::SOURCE_DIRECT_CHECKOUT,
                'order_id' => $order->id,
                'is_shift_bound' => true,
                'provider' => 'sandbox',
                'credential_profile_key' => 'sandbox_default',
                'payment_method' => PaymentIntent::METHOD_QRIS,
                'merchant_order_id' => 'SR-VOID-'.strtoupper(Str::random(12)),
                'amount' => '25000.00',
                'snapshot_version' => 1,
                'pricing_snapshot' => ['snapshot_version' => 1],
                'cart_snapshot' => ['items' => []],
                'idempotency_key' => $uuid,
                'request_fingerprint' => hash('sha256', $uuid),
                'status' => PaymentIntent::STATUS_PENDING_REVIEW,
                'expires_at' => now()->addMinutes(5),
            ], $overrides));
        };

        $makeIntent($pendingReviewOrder, [
            'status' => PaymentIntent::STATUS_PENDING_REVIEW,
            'fraud_status' => 'challenge',
        ]);
        $makeIntent($disputedOrder, [
            'status' => PaymentIntent::STATUS_SETTLED,
            'settled_order_id' => $disputedOrder->id,
            'captured_amount' => '25000.00',
            'captured_at' => now(),
            'settled_at' => now(),
            'dispute_status' => 'open',
        ]);

        foreach ([$pendingReviewOrder, $disputedOrder] as $order) {
            try {
                ($this->voidOrder)($order, 0, 'Tidak boleh void');
                $this->fail('Expected OrderVoidConflictException.');
            } catch (OrderVoidConflictException $exception) {
                expect($exception->code())->toBe(OrderVoidConflictException::CODE_HAS_PENDING_REVIEW_OR_DISPUTE);
            }
        }

        expect($pendingReviewOrder->fresh()->status)->toBe(Order::STATUS_COMPLETED)
            ->and($disputedOrder->fresh()->status)->toBe(Order::STATUS_COMPLETED)
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(0)
            ->and(OrderVoid::query()->count())->toBe(0);
    });
});
