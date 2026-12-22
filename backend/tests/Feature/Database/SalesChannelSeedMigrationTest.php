<?php

use App\Models\Outlet;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->migration = require database_path('migrations/2026_12_22_000007_seed_sales_channels.php');
    $this->outletId = (int) Outlet::query()->where('code', config('outlet.default_code'))->value('id');
});

describe('sales channel seed migration', function () {

    it('seeds the baseline channels with dine_in as the only default', function () {
        $channels = DB::table('sales_channels')->orderBy('sort_order')->get();

        expect($channels)->toHaveCount(6)
            ->and($channels->pluck('code')->all())
            ->toBe(['dine_in', 'takeaway', 'pickup', 'gofood', 'grabfood', 'shopeefood'])
            ->and($channels->where('is_default', true)->pluck('code')->values()->all())->toBe(['dine_in'])
            ->and($channels->where('channel_type', 'aggregator')->pluck('code')->values()->all())
            ->toBe(['gofood', 'grabfood', 'shopeefood']);
    });

    it('configures the default outlet: direct channels open, aggregators closed with commission', function () {
        $configs = DB::table('outlet_sales_channels')
            ->join('sales_channels', 'sales_channels.id', '=', 'outlet_sales_channels.sales_channel_id')
            ->where('outlet_sales_channels.outlet_id', $this->outletId)
            ->select([
                'sales_channels.code',
                'outlet_sales_channels.is_active',
                'outlet_sales_channels.commission_percent',
                'outlet_sales_channels.tax_inclusive',
            ])
            ->get()
            ->keyBy('code');

        expect($configs)->toHaveCount(6)
            ->and($configs['dine_in']->is_active)->toBeTrue()
            ->and($configs['dine_in']->commission_percent)->toBe('0.00')
            ->and($configs['takeaway']->is_active)->toBeTrue()
            ->and($configs['pickup']->is_active)->toBeFalse()
            ->and($configs['gofood']->is_active)->toBeFalse()
            ->and($configs['gofood']->commission_percent)->toBe('20.00')
            ->and($configs['gofood']->tax_inclusive)->toBeTrue()
            ->and($configs['grabfood']->commission_percent)->toBe('20.00')
            ->and($configs['shopeefood']->commission_percent)->toBe('20.00');
    });

    it('backfills only the default channel for the default outlet', function () {
        $variantSetting = OutletProductVariant::factory()->create([
            'outlet_id' => $this->outletId,
            'price' => '28000.00',
        ]);
        $optionSetting = OutletModifierOption::factory()->create([
            'outlet_id' => $this->outletId,
            'price_delta' => '3000.00',
        ]);
        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);
        $otherSetting = OutletProductVariant::factory()->create(['outlet_id' => $otherOutlet->id]);

        $this->migration->down();
        $this->migration->up();

        $channelIds = DB::table('sales_channels')->pluck('id', 'code');

        $variantPrice = DB::table('outlet_variant_channel_prices')
            ->where('outlet_id', $this->outletId)
            ->where('product_variant_id', $variantSetting->product_variant_id)
            ->get()
            ->keyBy('sales_channel_id');

        $optionPrice = DB::table('outlet_modifier_channel_prices')
            ->where('outlet_id', $this->outletId)
            ->where('modifier_option_id', $optionSetting->modifier_option_id)
            ->get()
            ->keyBy('sales_channel_id');

        expect($variantPrice)->toHaveCount(1)
            ->and($variantPrice[$channelIds['dine_in']]->price)->toBe('28000.00')
            ->and($variantPrice[$channelIds['dine_in']]->is_available_on_channel)->toBeTrue()
            ->and($optionPrice)->toHaveCount(1)
            ->and($optionPrice[$channelIds['dine_in']]->price_delta)->toBe('3000.00')
            ->and(DB::table('outlet_variant_channel_prices')->where('outlet_id', $otherOutlet->id)->count())->toBe(0)
            ->and(DB::table('outlet_variant_channel_prices')
                ->where('product_variant_id', $otherSetting->product_variant_id)->count())->toBe(0);
    });

    it('rolls down the seeded rows and re-applies idempotently', function () {
        $this->migration->down();

        expect(DB::table('sales_channels')->count())->toBe(0)
            ->and(DB::table('outlet_sales_channels')->count())->toBe(0);

        $this->migration->up();
        $this->migration->up();

        expect(DB::table('sales_channels')->count())->toBe(6)
            ->and(DB::table('outlet_sales_channels')->where('outlet_id', $this->outletId)->count())->toBe(6);
    });
});
