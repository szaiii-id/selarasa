<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = User::factory()->create(['role' => Role::Manager->value]);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value]);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value]);

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->shiftMaster = Shift::factory()->create(['is_active' => true]);

    $this->openShift = fn (User $user) => CashierShift::factory()->create([
        'user_id' => $user->id,
        'outlet_id' => $this->outlet->id,
        'shift_id' => $this->shiftMaster->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    ($this->openShift)($this->cashier);

    $this->channel = SalesChannel::factory()->create(['code' => 'gofood_cat']);
    OutletSalesChannel::factory()->create([
        'outlet_id' => $this->outlet->id,
        'sales_channel_id' => $this->channel->id,
        'is_active' => true,
    ]);

    $this->category = ProductCategory::factory()->create();
    $this->product = Product::factory()->create([
        'category_id' => $this->category->id,
        'is_active' => true,
    ]);
    $this->variant = ProductVariant::factory()->create([
        'product_id' => $this->product->id,
        'is_active' => true,
        'default_price' => '10000.00',
    ]);
    $this->outletVariant = OutletProductVariant::factory()->create([
        'outlet_id' => $this->outlet->id,
        'product_variant_id' => $this->variant->id,
        'price' => '10000.00',
        'is_available' => true,
    ]);
    OutletVariantChannelPrice::factory()->create([
        'outlet_id' => $this->outlet->id,
        'product_variant_id' => $this->variant->id,
        'sales_channel_id' => $this->channel->id,
        'price' => '11000.00',
        'is_available_on_channel' => true,
    ]);

    $this->url = '/api/v1/pos/catalog';
});

describe('access', function () {
    it('serves the catalog to POS roles and denies inventory and guests', function () {
        $this->getJson($this->url)->assertUnauthorized();

        Sanctum::actingAs($this->cashier);
        $this->getJson($this->url)->assertOk();

        Sanctum::actingAs($this->inventory);
        $this->getJson($this->url)->assertForbidden();
    });

    it('requires an open shift for every POS role', function () {
        // The admin has no open shift in this test: outlet cannot be resolved.
        Sanctum::actingAs($this->admin);

        $this->getJson($this->url)
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'no_open_shift');
    });
});

describe('channel resolution', function () {
    it('defaults to the outlet default channel and rejects an inactive one', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('meta.channel.code', 'dine_in');

        $closed = SalesChannel::factory()->create();
        OutletSalesChannel::factory()->create([
            'outlet_id' => $this->outlet->id,
            'sales_channel_id' => $closed->id,
            'is_active' => false,
        ]);

        $this->getJson("{$this->url}?channel_id={$closed->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['channel_id']);
    });
});

describe('visibility and prices', function () {
    it('hides channel-unavailable and unpriced variants but shows sold-out ones', function () {
        Sanctum::actingAs($this->cashier);

        // No channel price -> hidden.
        $unpriced = ProductVariant::factory()->create(['product_id' => $this->product->id, 'is_active' => true, 'is_default' => false]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $unpriced->id,
        ]);

        // Outlet sold out but priced on the channel -> visible disabled.
        $soldOut = ProductVariant::factory()->create(['product_id' => $this->product->id, 'is_active' => true, 'is_default' => false]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $soldOut->id,
            'is_available' => false,
            'unavailable_reason' => 'Out of stock',
        ]);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $soldOut->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '12000.00',
            'is_available_on_channel' => true,
        ]);

        // Channel unavailable -> hidden.
        $channelClosed = ProductVariant::factory()->create(['product_id' => $this->product->id, 'is_active' => true, 'is_default' => false]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $channelClosed->id,
        ]);
        OutletVariantChannelPrice::factory()->unavailable()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $channelClosed->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        $variants = collect(
            $this->getJson("{$this->url}?channel_id={$this->channel->id}")->assertOk()->json('data.0.variants')
        )->keyBy('id');

        expect($variants)->toHaveCount(2)
            ->and($variants[$this->variant->id]['price'])->toBe('11000.00')
            ->and($variants[$this->variant->id]['status'])->toBe('available')
            ->and($variants[$soldOut->id]['status'])->toBe('outlet_sold_out');
    });

    it('omits a product without visible variants', function () {
        Sanctum::actingAs($this->cashier);
        $empty = Product::factory()->create(['is_active' => true]);
        $variant = ProductVariant::factory()->create(['product_id' => $empty->id, 'is_active' => true]);
        OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
        ]);

        $ids = collect($this->getJson("{$this->url}?channel_id={$this->channel->id}")->assertOk()->json('data'))->pluck('id');

        expect($ids)->toContain($this->product->id)
            ->and($ids)->not->toContain($empty->id);
    });

    it('serializes no cost or template fields', function () {
        Sanctum::actingAs($this->cashier);

        $response = $this->getJson($this->url)->assertOk();

        $response->assertJsonMissing(['default_price'])
            ->assertJsonMissing(['wac_unit_cost'])
            ->assertJsonMissing(['total_hpp'])
            ->assertJsonMissing(['commission_percent'])
            ->assertJsonMissing(['food_cost_percent']);
    });
});

describe('modifier guard', function () {
    it('blocks a variant when a required group has no available option on the channel', function () {
        Sanctum::actingAs($this->cashier);

        $group = ModifierGroup::factory()->create(['min_select' => 1, 'max_select' => 1]);
        $option = ModifierOption::factory()->create([
            'modifier_group_id' => $group->id,
            'is_active' => true,
        ]);
        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $option->id,
            'is_available' => true,
        ]);
        $this->product->modifierGroups()->attach($group->id, [
            'min_select_override' => null,
            'max_select_override' => null,
            'sort_order' => 0,
        ]);

        $blocked = $this->getJson("{$this->url}?channel_id={$this->channel->id}")->assertOk();
        $variant = collect($blocked->json('data.0.variants'))->firstWhere('id', $this->variant->id);

        expect($variant['is_orderable'])->toBeFalse()
            ->and($variant['blocking_reason'])->toBe('modifier_unavailable')
            ->and($variant['blocking_group_ids'])->toBe([$group->id]);

        OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $option->id,
            'sales_channel_id' => $this->channel->id,
            'is_available_on_channel' => true,
        ]);

        $allowed = $this->getJson("{$this->url}?channel_id={$this->channel->id}")->assertOk();
        $variant = collect($allowed->json('data.0.variants'))->firstWhere('id', $this->variant->id);

        expect($variant['is_orderable'])->toBeTrue()
            ->and($variant['blocking_group_ids'])->toBe([]);
    });

    it('honours the product-level min_select override', function () {
        Sanctum::actingAs($this->cashier);

        $group = ModifierGroup::factory()->create(['min_select' => 1, 'max_select' => 1]);
        $option = ModifierOption::factory()->create(['modifier_group_id' => $group->id, 'is_active' => true]);
        OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $option->id,
            'is_available' => true,
        ]);
        OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $option->id,
            'sales_channel_id' => $this->channel->id,
            'is_available_on_channel' => true,
        ]);
        $this->product->modifierGroups()->attach($group->id, [
            'min_select_override' => 2,
            'max_select_override' => null,
            'sort_order' => 0,
        ]);

        $variant = collect(
            $this->getJson("{$this->url}?channel_id={$this->channel->id}")->assertOk()->json('data.0.variants')
        )->firstWhere('id', $this->variant->id);

        expect($variant['is_orderable'])->toBeFalse()
            ->and($variant['blocking_group_ids'])->toBe([$group->id]);
    });
});

describe('meta and categories', function () {
    it('lists only categories with a visible product', function () {
        Sanctum::actingAs($this->cashier);
        ProductCategory::factory()->create(['name' => 'Empty category']);

        $names = collect($this->getJson("{$this->url}/categories?channel_id={$this->channel->id}")->assertOk()->json('data'))->pluck('name');

        expect($names)->toContain($this->category->name)
            ->and($names)->not->toContain('Empty category');
    });

    it('exposes the hidden missing-price count only to admin and manager', function () {
        ($this->openShift)($this->admin);

        Sanctum::actingAs($this->cashier);
        $this->getJson($this->url)->assertOk()->assertJsonMissingPath('meta.hidden_missing_price_count');

        // On the default channel the variant has no price row yet.
        Sanctum::actingAs($this->admin);
        $this->getJson($this->url)->assertOk()->assertJsonPath('meta.hidden_missing_price_count', 1);
    });
});
