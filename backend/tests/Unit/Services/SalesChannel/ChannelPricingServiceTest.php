<?php

use App\DTOs\SalesChannel\ChannelPriceResult;
use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Services\SalesChannel\ChannelPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->service = app(ChannelPricingService::class);

    $this->variant = ProductVariant::factory()->create();
    $this->channel = SalesChannel::factory()->create();

    $this->outletVariant = OutletProductVariant::factory()->create([
        'outlet_id' => $this->outlet->id,
        'product_variant_id' => $this->variant->id,
        'price' => '28000.00',
        'is_available' => true,
        'unavailable_reason' => null,
    ]);
});

describe('variant channel pricing', function () {

    it('returns the explicit channel price when both rows are available', function () {
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '35000.00',
        ]);

        $result = $this->service->variantPrice($this->variant, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_AVAILABLE)
            ->and($result->price)->toBe('35000.00')
            ->and($result->unavailableReason)->toBeNull();
    });

    it('never falls back to the outlet price when the channel row is missing', function () {
        $result = $this->service->variantPrice($this->variant, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_CHANNEL_PRICE_MISSING)
            ->and($result->price)->toBeNull();
    });

    it('prices the same variant differently per channel', function () {
        $otherChannel = SalesChannel::factory()->create();

        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '28000.00',
        ]);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $otherChannel->id,
            'price' => '35000.00',
        ]);

        expect($this->service->variantPrice($this->variant, $this->channel)->price)->toBe('28000.00')
            ->and($this->service->variantPrice($this->variant, $otherChannel)->price)->toBe('35000.00');
    });

    it('treats a zero channel price as available', function () {
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
            'price' => '0.00',
        ]);

        $result = $this->service->variantPrice($this->variant, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_AVAILABLE)
            ->and($result->price)->toBe('0.00');
    });

    it('reports a channel-level unavailability with its reason', function () {
        OutletVariantChannelPrice::factory()->unavailable('Sold out on GoFood')->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        $result = $this->service->variantPrice($this->variant, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_UNAVAILABLE)
            ->and($result->unavailableReason)->toBe('Sold out on GoFood')
            ->and($result->price)->toBeNull();
    });

    it('prefers the outlet-level unavailability and its reason', function () {
        $this->outletVariant->update([
            'is_available' => false,
            'unavailable_reason' => 'Out of stock',
        ]);
        OutletVariantChannelPrice::factory()->unavailable('Channel reason')->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        $result = $this->service->variantPrice($this->variant, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_UNAVAILABLE)
            ->and($result->unavailableReason)->toBe('Out of stock');
    });

    it('reports a variant without an outlet row as not assigned', function () {
        $this->outletVariant->delete();
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        $result = $this->service->variantPrice($this->variant, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_OUTLET_NOT_ASSIGNED)
            ->and($result->unavailableReason)->toBeNull()
            ->and($result->price)->toBeNull();
    });

    it('does not leak a stale outlet reason into a channel unavailability', function () {
        $this->outletVariant->update(['unavailable_reason' => 'Stale outlet reason']);
        OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
            'is_available_on_channel' => false,
            'unavailable_reason' => null,
        ]);

        $result = $this->service->variantPrice($this->variant, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_UNAVAILABLE)
            ->and($result->unavailableReason)->toBeNull();
    });

    it('accepts preloaded rows and treats null as a final missing row', function () {
        $result = $this->service->variantPriceFromRows(
            $this->variant,
            $this->channel,
            $this->outletVariant,
            null,
        );

        expect($result->status)->toBe(ChannelPriceResult::STATUS_CHANNEL_PRICE_MISSING);
    });

    it('rejects a channel row that belongs to another outlet', function () {
        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);
        $row = OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'product_variant_id' => $this->variant->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        expect(fn () => $this->service->variantPriceFromRows(
            $this->variant,
            $this->channel,
            $this->outletVariant,
            $row,
        ))->toThrow(InvalidArgumentException::class);
    });

    it('rejects an outlet row that belongs to another variant', function () {
        $otherVariant = ProductVariant::factory()->create();

        expect(fn () => $this->service->variantPriceFromRows(
            $otherVariant,
            $this->channel,
            $this->outletVariant,
            null,
        ))->toThrow(InvalidArgumentException::class);
    });
});

describe('modifier channel pricing', function () {

    beforeEach(function () {
        $this->option = ModifierOption::factory()->create();
        $this->outletOption = OutletModifierOption::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->option->id,
            'price_delta' => '3000.00',
            'is_available' => true,
        ]);
    });

    it('returns the explicit modifier price on the channel', function () {
        OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->option->id,
            'sales_channel_id' => $this->channel->id,
            'price_delta' => '4500.00',
        ]);

        $result = $this->service->modifierPrice($this->option, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_AVAILABLE)
            ->and($result->price)->toBe('4500.00');
    });

    it('reports a missing modifier channel price instead of falling back', function () {
        $result = $this->service->modifierPrice($this->option, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_CHANNEL_PRICE_MISSING)
            ->and($result->price)->toBeNull();
    });

    it('reports a modifier option without an outlet row as not assigned', function () {
        $this->outletOption->delete();

        $result = $this->service->modifierPrice($this->option, $this->channel);

        expect($result->status)->toBe(ChannelPriceResult::STATUS_OUTLET_NOT_ASSIGNED);
    });

    it('rejects an outlet modifier row that belongs to another option', function () {
        $otherOption = ModifierOption::factory()->create();

        expect(fn () => $this->service->modifierPriceFromRows(
            $otherOption,
            $this->channel,
            $this->outletOption,
            null,
        ))->toThrow(InvalidArgumentException::class);
    });

    it('rejects a modifier channel row that belongs to another channel', function () {
        $otherChannel = SalesChannel::factory()->create();
        $row = OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $this->outlet->id,
            'modifier_option_id' => $this->option->id,
            'sales_channel_id' => $otherChannel->id,
        ]);

        expect(fn () => $this->service->modifierPriceFromRows(
            $this->option,
            $this->channel,
            $this->outletOption,
            $row,
        ))->toThrow(InvalidArgumentException::class);
    });
});
