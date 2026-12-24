<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserOutlet;
use App\Models\VariantRecipe;
use App\Support\OrderChannelConfigHash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/**
 * Shared API world for the POS and Back Office order endpoint tests: one
 * open shift, one direct channel, one recipe product priced at 25000.00 on
 * that channel, and 100 base units of one material.
 */
trait OrderApiWorld
{
    protected Outlet $outlet;

    protected User $cashier;

    protected User $manager;

    protected User $admin;

    protected User $inventory;

    protected Shift $masterShift;

    protected CashierShift $cashierShift;

    protected SalesChannel $channel;

    protected OutletSalesChannel $channelConfig;

    protected Product $product;

    protected ProductVariant $variant;

    protected Unit $unit;

    protected RawMaterial $material;

    protected string $channelHash;

    protected string $posOrdersUrl = '/api/v1/pos/orders';

    protected string $backOfficeOrdersUrl = '/api/v1/backoffice/orders';

    protected function setUpOrderApiWorld(): void
    {
        $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

        $this->cashier = User::factory()->create(['role' => Role::Cashier->value]);
        $this->manager = User::factory()->create(['role' => Role::Manager->value]);
        $this->admin = User::factory()->create(['role' => Role::Admin->value]);
        $this->inventory = User::factory()->create(['role' => Role::Inventory->value]);

        UserOutlet::factory()->create([
            'user_id' => $this->manager->id,
            'outlet_id' => $this->outlet->id,
            'is_primary' => true,
        ]);

        $this->masterShift = Shift::factory()->create([
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
        ]);

        $this->cashierShift = $this->openShiftFor($this->cashier);

        $this->channel = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_DIRECT]);
        $this->channelConfig = OutletSalesChannel::factory()->create([
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        $this->product = Product::factory()->create([
            'stock_mode' => 'recipe',
            'is_taxable' => true,
            'is_service_chargeable' => true,
        ]);
        $this->variant = ProductVariant::factory()->create([
            'product_id' => $this->product->id,
            'default_price' => '10000.00',
        ]);

        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'price' => '25000.00',
            'is_available' => true,
        ]);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '25000.00',
        ]);

        $this->unit = Unit::factory()->create();
        $this->material = RawMaterial::factory()->create([
            'base_unit_id' => $this->unit->id,
            'yield_percent' => '100.00',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $this->material->id,
            'stock_qty' => '100.0000',
            'wac_unit_cost' => '2000.00',
            'inventory_value' => '200000.0000',
            'needs_cost_baseline' => false,
        ]);
        VariantRecipe::factory()->create([
            'product_variant_id' => $this->variant->id,
            'raw_material_id' => $this->material->id,
            'unit_id' => $this->unit->id,
            'net_qty' => '10.0000',
        ]);

        $this->channelHash = OrderChannelConfigHash::make($this->channelConfig, $this->channel);
    }

    protected function openShiftFor(User $user): CashierShift
    {
        return CashierShift::factory()->create([
            'outlet_id' => $this->outlet->id,
            'user_id' => $user->id,
            'shift_id' => $this->masterShift->id,
            'status' => CashierShift::STATUS_OPEN,
        ]);
    }

    /**
     * A second cashier with their own open shift, for isolation tests.
     */
    protected function cashierForSecondShift(): User
    {
        $cashier = User::factory()->create(['role' => Role::Cashier->value]);
        $this->openShiftFor($cashier);

        return $cashier;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function quotePayload(array $overrides = []): array
    {
        return array_merge([
            'channel_id' => $this->channel->id,
            'items' => [
                ['variant_id' => $this->variant->id, 'quantity' => 1],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function checkoutPayload(array $overrides = []): array
    {
        $payment = $overrides['payment'] ?? ['method' => 'cash', 'cash_received' => '50000.00'];
        unset($overrides['payment']);

        $line = $payment['method'] === 'cash'
            ? ['payment_method' => 'cash', 'amount' => '25000.00', 'cash_received' => $payment['cash_received'] ?? '50000.00']
            : ['payment_method' => 'external_aggregator', 'amount' => '25000.00', 'external_reference' => $payment['external_reference'] ?? null];

        return array_merge([
            'channel_id' => $this->channel->id,
            'expected_channel_config_hash' => $this->channelHash,
            'expected_grand_total' => '25000.00',
            'items' => [
                [
                    'variant_id' => $this->variant->id,
                    'quantity' => 1,
                    'expected_unit_price' => '25000.00',
                ],
            ],
            'payments' => [$line],
        ], $overrides);
    }

    protected function newIdempotencyKey(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Every key of the payload (recursively) that must never reach the POS.
     *
     * @param  list<string>  $forbidden
     * @return list<string>
     */
    protected function sensitiveKeysIn(mixed $payload, array $forbidden): array
    {
        if (! is_array($payload)) {
            return [];
        }

        $found = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array($key, $forbidden, true)) {
                $found[] = $key;
            }

            $found = [...$found, ...$this->sensitiveKeysIn($value, $forbidden)];
        }

        return array_values(array_unique($found));
    }

    /**
     * Checkout through the real POS endpoint and return the created order.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function checkoutOrder(array $overrides = [], ?User $actor = null): Order
    {
        Sanctum::actingAs($actor ?? $this->cashier);

        $response = $this->withHeader('Idempotency-Key', $this->newIdempotencyKey())
            ->postJson($this->posOrdersUrl, $this->checkoutPayload($overrides));

        // Headers persist on the test instance; do not leak the checkout key
        // into a later request of the same test.
        $this->flushHeaders();

        $response->assertCreated();

        return Order::query()->findOrFail((int) $response->json('data.id'));
    }
}
