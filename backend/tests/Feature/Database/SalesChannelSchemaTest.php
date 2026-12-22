<?php

use App\Models\ModifierOption;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('sales_channels schema', function () {

    it('creates a valid channel through its factory', function () {
        $channel = SalesChannel::factory()->create();

        expect($channel->exists)->toBeTrue()
            ->and($channel->channel_type)->toBe(SalesChannel::TYPE_DIRECT)
            ->and($channel->is_default)->toBeFalse()
            ->and($channel->is_active)->toBeTrue()
            ->and($channel->version)->toBe(0)
            ->and($channel->deleted_at)->toBeNull();
    });

    it('allows exactly one live default channel', function () {
        expect(SalesChannel::query()->where('is_default', true)->count())->toBe(1);

        expect(fn () => SalesChannel::factory()->default()->create())
            ->toThrow(QueryException::class);
    });

    it('releases the default slot when the default channel is soft deleted', function () {
        SalesChannel::query()->where('is_default', true)->sole()->delete();

        $replacement = SalesChannel::factory()->default()->create();

        expect($replacement->is_default)->toBeTrue();
    });

    it('rejects a channel type outside the whitelist', function () {
        expect(fn () => SalesChannel::factory()->create(['channel_type' => 'marketplace']))
            ->toThrow(QueryException::class);
    });

    it('rejects codes that are not lowercase snake_case', function (string $code) {
        expect(fn () => SalesChannel::factory()->create(['code' => $code]))
            ->toThrow(QueryException::class);
    })->with(['Dine-In', 'dine in', 'DINE_IN', 'dine-in', '']);

    it('rejects a negative version', function () {
        expect(fn () => SalesChannel::factory()->create(['version' => -1]))
            ->toThrow(QueryException::class);
    });
});

describe('outlet_sales_channels schema', function () {

    it('keeps one configuration per outlet and channel', function () {
        $config = OutletSalesChannel::factory()->create();

        expect(fn () => OutletSalesChannel::factory()->create([
            'outlet_id' => $config->outlet_id,
            'sales_channel_id' => $config->sales_channel_id,
        ]))->toThrow(QueryException::class);
    });

    it('rejects a 100 percent commission', function () {
        expect(fn () => OutletSalesChannel::factory()->create(['commission_percent' => '100.00']))
            ->toThrow(QueryException::class);
    });

    it('accepts 99.99 commission and 100 percent tax rates', function () {
        $config = OutletSalesChannel::factory()->create([
            'commission_percent' => '99.99',
            'tax_rate_percent' => '100.00',
            'service_charge_rate_percent' => '100.00',
        ]);

        expect($config->commission_percent)->toBe('99.99')
            ->and($config->tax_rate_percent)->toBe('100.00');
    });

    it('rejects out-of-range tax and service charge rates', function () {
        expect(fn () => OutletSalesChannel::factory()->create(['tax_rate_percent' => '100.01']))
            ->toThrow(QueryException::class)
            ->and(fn () => OutletSalesChannel::factory()->create(['service_charge_rate_percent' => '-0.01']))
            ->toThrow(QueryException::class);
    });

    it('restricts deleting a channel that still has an outlet configuration', function () {
        $config = OutletSalesChannel::factory()->create();

        expect(fn () => $config->salesChannel->forceDelete())
            ->toThrow(QueryException::class);
    });
});

describe('channel price tables', function () {

    it('keeps one variant price per outlet, variant and channel', function () {
        $price = OutletVariantChannelPrice::factory()->create();

        expect(fn () => OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $price->outlet_id,
            'product_variant_id' => $price->product_variant_id,
            'sales_channel_id' => $price->sales_channel_id,
        ]))->toThrow(QueryException::class);
    });

    it('keeps one modifier price per outlet, option and channel', function () {
        $price = OutletModifierChannelPrice::factory()->create();

        expect(fn () => OutletModifierChannelPrice::factory()->create([
            'outlet_id' => $price->outlet_id,
            'modifier_option_id' => $price->modifier_option_id,
            'sales_channel_id' => $price->sales_channel_id,
        ]))->toThrow(QueryException::class);
    });

    it('rejects negative prices', function () {
        expect(fn () => OutletVariantChannelPrice::factory()->create(['price' => '-0.01']))
            ->toThrow(QueryException::class)
            ->and(fn () => OutletModifierChannelPrice::factory()->create(['price_delta' => '-0.01']))
            ->toThrow(QueryException::class);
    });

    it('stores the same variant at different prices on different channels', function () {
        $outletId = OutletVariantChannelPrice::factory()->create()->outlet_id;
        $variant = ProductVariant::factory()->create();

        $dineIn = OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $outletId,
            'product_variant_id' => $variant->id,
            'price' => '28000.00',
        ]);
        $gofood = OutletVariantChannelPrice::factory()->create([
            'outlet_id' => $outletId,
            'product_variant_id' => $variant->id,
            'price' => '35000.00',
        ]);

        expect($dineIn->sales_channel_id)->not->toBe($gofood->sales_channel_id)
            ->and($dineIn->price)->toBe('28000.00')
            ->and($gofood->price)->toBe('35000.00');
    });

    it('accepts a modifier option price on a channel', function () {
        $price = OutletModifierChannelPrice::factory()->create([
            'modifier_option_id' => ModifierOption::factory(),
            'price_delta' => '4000.00',
        ]);

        expect($price->modifierOption)->toBeInstanceOf(ModifierOption::class)
            ->and($price->price_delta)->toBe('4000.00');
    });
});
