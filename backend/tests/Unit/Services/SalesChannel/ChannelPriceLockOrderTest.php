<?php

use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\User;
use App\Services\SalesChannel\ChannelModifierPriceService;
use App\Services\SalesChannel\ChannelVariantPriceService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->user = User::factory()->create();
    $this->channel = SalesChannel::factory()->create();
});

it('refuses a variant price write for a channel deleted after it was resolved', function () {
    $variant = ProductVariant::factory()->create();
    OutletProductVariant::factory()->create([
        'outlet_id' => $this->outlet->id,
        'product_variant_id' => $variant->id,
    ]);

    $this->channel->delete();

    expect(fn () => app(ChannelVariantPriceService::class)
        ->updatePrice($this->channel, $variant->id, '100.00', 0, $this->user))
        ->toThrow(ModelNotFoundException::class);

    $this->assertDatabaseCount('outlet_variant_channel_prices', 0);
});

it('refuses a modifier price write for a channel deleted after it was resolved', function () {
    $option = ModifierOption::factory()->create();
    OutletModifierOption::factory()->create([
        'outlet_id' => $this->outlet->id,
        'modifier_option_id' => $option->id,
    ]);

    $this->channel->delete();

    expect(fn () => app(ChannelModifierPriceService::class)
        ->updatePrice($this->channel, $option->id, '500.00', 0, $this->user))
        ->toThrow(ModelNotFoundException::class);

    $this->assertDatabaseCount('outlet_modifier_channel_prices', 0);
});
