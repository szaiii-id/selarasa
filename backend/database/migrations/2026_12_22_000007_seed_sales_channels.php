<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Baseline sales channels and the default outlet's channel configuration.
     *
     * Only the default channel (dine_in) is backfilled from the existing
     * outlet prices. Aggregators stay empty on purpose: a menu must never go
     * live on GoFood/GrabFood with the dine-in price before its markup is set.
     */
    private const CHANNELS = [
        ['code' => 'dine_in', 'name' => 'Dine In', 'channel_type' => 'direct', 'is_default' => true, 'sort_order' => 0],
        ['code' => 'takeaway', 'name' => 'Takeaway', 'channel_type' => 'direct', 'is_default' => false, 'sort_order' => 10],
        ['code' => 'pickup', 'name' => 'Pickup', 'channel_type' => 'direct', 'is_default' => false, 'sort_order' => 20],
        ['code' => 'gofood', 'name' => 'GoFood', 'channel_type' => 'aggregator', 'is_default' => false, 'sort_order' => 30],
        ['code' => 'grabfood', 'name' => 'GrabFood', 'channel_type' => 'aggregator', 'is_default' => false, 'sort_order' => 40],
        ['code' => 'shopeefood', 'name' => 'ShopeeFood', 'channel_type' => 'aggregator', 'is_default' => false, 'sort_order' => 50],
    ];

    /**
     * Default outlet configuration per channel code.
     *
     * Tax and service charge rates start at 0 until the admin fills in the
     * rates that apply to the business region.
     */
    private const OUTLET_CONFIGS = [
        'dine_in' => ['is_active' => true, 'commission_percent' => 0, 'tax_inclusive' => false],
        'takeaway' => ['is_active' => true, 'commission_percent' => 0, 'tax_inclusive' => false],
        'pickup' => ['is_active' => false, 'commission_percent' => 0, 'tax_inclusive' => false],
        'gofood' => ['is_active' => false, 'commission_percent' => 20, 'tax_inclusive' => true],
        'grabfood' => ['is_active' => false, 'commission_percent' => 20, 'tax_inclusive' => true],
        'shopeefood' => ['is_active' => false, 'commission_percent' => 20, 'tax_inclusive' => true],
    ];

    public function up(): void
    {
        foreach (self::CHANNELS as $channel) {
            DB::table('sales_channels')->updateOrInsert(
                ['code' => $channel['code']],
                [
                    ...$channel,
                    'is_active' => true,
                    'version' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        $outletId = DB::table('outlets')->where('code', config('outlet.default_code'))->value('id');

        if ($outletId === null) {
            return;
        }

        $channelIds = DB::table('sales_channels')->pluck('id', 'code');

        foreach (self::OUTLET_CONFIGS as $code => $config) {
            DB::table('outlet_sales_channels')->updateOrInsert(
                ['outlet_id' => $outletId, 'sales_channel_id' => $channelIds[$code]],
                [
                    ...$config,
                    'tax_rate_percent' => 0,
                    'service_charge_rate_percent' => 0,
                    'service_charge_taxable' => true,
                    'version' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }

        $this->backfillDefaultChannel((int) $outletId, (int) $channelIds['dine_in']);
    }

    /**
     * Copy the explicit outlet prices into the default channel's rows.
     *
     * The channel row only describes the channel: outlet availability and
     * sold-out state stay on outlet_product_variants / outlet_modifier_options
     * and are evaluated separately, so the backfilled rows start available.
     */
    private function backfillDefaultChannel(int $outletId, int $channelId): void
    {
        DB::statement(
            'INSERT INTO outlet_variant_channel_prices
                (outlet_id, product_variant_id, sales_channel_id, price, is_available_on_channel, unavailable_reason, version, created_at, updated_at)
             SELECT outlet_id, product_variant_id, ?, price, true, NULL, 0, NOW(), NOW()
             FROM outlet_product_variants
             WHERE outlet_id = ?',
            [$channelId, $outletId]
        );

        DB::statement(
            'INSERT INTO outlet_modifier_channel_prices
                (outlet_id, modifier_option_id, sales_channel_id, price_delta, is_available_on_channel, unavailable_reason, version, created_at, updated_at)
             SELECT outlet_id, modifier_option_id, ?, price_delta, true, NULL, 0, NOW(), NOW()
             FROM outlet_modifier_options
             WHERE outlet_id = ?',
            [$channelId, $outletId]
        );
    }

    public function down(): void
    {
        $codes = array_column(self::CHANNELS, 'code');
        $channelIds = DB::table('sales_channels')->whereIn('code', $codes)->pluck('id');
        $outletId = DB::table('outlets')->where('code', config('outlet.default_code'))->value('id');

        if ($outletId !== null) {
            DB::table('outlet_variant_channel_prices')
                ->where('outlet_id', $outletId)->whereIn('sales_channel_id', $channelIds)->delete();
            DB::table('outlet_modifier_channel_prices')
                ->where('outlet_id', $outletId)->whereIn('sales_channel_id', $channelIds)->delete();
            DB::table('outlet_sales_channels')
                ->where('outlet_id', $outletId)->whereIn('sales_channel_id', $channelIds)->delete();
        }

        // Master rows are shared: only remove the seeded ones once nothing
        // (another outlet, a price row or an audit log) references them.
        foreach ($channelIds as $channelId) {
            $referenced = DB::table('outlet_sales_channels')->where('sales_channel_id', $channelId)->exists()
                || DB::table('outlet_variant_channel_prices')->where('sales_channel_id', $channelId)->exists()
                || DB::table('outlet_modifier_channel_prices')->where('sales_channel_id', $channelId)->exists()
                || DB::table('channel_price_bulk_logs')->where('target_sales_channel_id', $channelId)->exists();

            if (! $referenced) {
                DB::table('sales_channels')->where('id', $channelId)->delete();
            }
        }
    }
};
