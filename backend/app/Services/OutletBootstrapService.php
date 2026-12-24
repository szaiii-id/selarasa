<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\OutletDiningSetting;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletPaymentSetting;
use App\Models\OutletReconciliationSetting;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\SalesChannel;
use Illuminate\Support\Facades\DB;

/**
 * Atomically bootstraps a new outlet with all per-outlet defaults
 * (PRD-SR-MLT-001 FR-MLT-07).
 */
final class OutletBootstrapService
{
    public function __construct() {}

    /**
     * @param  array<string, mixed>  $options  copy_from_outlet_id?, copy_channel_prices?
     */
    public function bootstrap(Outlet $outlet, array $options = []): Outlet
    {
        return DB::transaction(function () use ($outlet, $options): Outlet {
            $sourceId = isset($options['copy_from_outlet_id']) ? (int) $options['copy_from_outlet_id'] : null;
            $copyPrices = (bool) ($options['copy_channel_prices'] ?? false);

            if ($sourceId !== null) {
                $this->copySettings($sourceId, (int) $outlet->id);
                $this->copySalesChannels($sourceId, (int) $outlet->id);

                if ($copyPrices) {
                    $this->copyChannelPrices($sourceId, (int) $outlet->id);
                }
            } else {
                $this->createDefaults((int) $outlet->id);
            }

            return $outlet->fresh();
        });
    }

    private function createDefaults(int $outletId): void
    {
        OutletCatalogSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            ['target_food_cost_percent' => OutletCatalogSetting::DEFAULT_TARGET_FOOD_COST_PERCENT]
        );

        OutletReconciliationSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            [
                'cash_out_approval_threshold' => '100000.00',
                'variance_note_threshold' => '0.00',
                'blind_close_enabled' => true,
                'enforce_cash_out_balance_guard' => true,
                'version' => 0,
            ]
        );

        OutletPaymentSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            [
                'cash_rounding_mode' => OutletPaymentSetting::ROUNDING_NONE,
                'enabled_payment_methods' => OutletPaymentSetting::DIRECT_METHODS,
                'require_reference_for_edc' => false,
                'require_reference_for_transfer' => false,
                'max_split_payments' => 4,
                'version' => 0,
            ]
        );

        OutletDiningSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            [
                'enforce_stock_soft_check' => true,
                'require_pin_for_reprint' => false,
                'allow_hold_without_table' => true,
                'version' => 0,
            ]
        );

        foreach (SalesChannel::query()->where('is_active', true)->get() as $channel) {
            OutletSalesChannel::query()->firstOrCreate(
                ['outlet_id' => $outletId, 'sales_channel_id' => $channel->id],
                [
                    'is_active' => true,
                    'commission_percent' => '0.00',
                    'tax_rate_percent' => '0.00',
                    'service_charge_rate_percent' => '0.00',
                    'tax_inclusive' => false,
                    'service_charge_taxable' => true,
                    'version' => 0,
                ]
            );
        }
    }

    private function copySettings(int $sourceId, int $targetId): void
    {
        $srcCatalog = OutletCatalogSetting::query()->where('outlet_id', $sourceId)->first();
        if ($srcCatalog) {
            OutletCatalogSetting::query()->updateOrCreate(
                ['outlet_id' => $targetId],
                $srcCatalog->only(['target_food_cost_percent', 'updated_by'])
            );
        } else {
            OutletCatalogSetting::query()->firstOrCreate(['outlet_id' => $targetId], ['target_food_cost_percent' => OutletCatalogSetting::DEFAULT_TARGET_FOOD_COST_PERCENT]);
        }

        $srcRecon = OutletReconciliationSetting::query()->where('outlet_id', $sourceId)->first();
        if ($srcRecon) {
            OutletReconciliationSetting::query()->updateOrCreate(
                ['outlet_id' => $targetId],
                $srcRecon->only(['cash_out_approval_threshold', 'variance_note_threshold', 'blind_close_enabled', 'enforce_cash_out_balance_guard', 'version'])
            );
        } else {
            OutletReconciliationSetting::query()->firstOrCreate(['outlet_id' => $targetId], ['cash_out_approval_threshold' => '100000.00', 'variance_note_threshold' => '0.00', 'blind_close_enabled' => true, 'enforce_cash_out_balance_guard' => true, 'version' => 0]);
        }

        $srcPayment = OutletPaymentSetting::query()->where('outlet_id', $sourceId)->first();
        if ($srcPayment) {
            OutletPaymentSetting::query()->updateOrCreate(
                ['outlet_id' => $targetId],
                $srcPayment->only(['cash_rounding_mode', 'enabled_payment_methods', 'require_reference_for_edc', 'require_reference_for_transfer', 'max_split_payments', 'version'])
            );
        } else {
            OutletPaymentSetting::query()->firstOrCreate(['outlet_id' => $targetId], ['cash_rounding_mode' => OutletPaymentSetting::ROUNDING_NONE, 'enabled_payment_methods' => OutletPaymentSetting::DIRECT_METHODS, 'require_reference_for_edc' => false, 'require_reference_for_transfer' => false, 'max_split_payments' => 4, 'version' => 0]);
        }

        $srcDining = OutletDiningSetting::query()->where('outlet_id', $sourceId)->first();
        if ($srcDining) {
            OutletDiningSetting::query()->updateOrCreate(
                ['outlet_id' => $targetId],
                $srcDining->only(['enforce_stock_soft_check', 'require_pin_for_reprint', 'allow_hold_without_table', 'version', 'updated_by'])
            );
        } else {
            OutletDiningSetting::query()->firstOrCreate(['outlet_id' => $targetId], ['enforce_stock_soft_check' => true, 'require_pin_for_reprint' => false, 'allow_hold_without_table' => true, 'version' => 0]);
        }
    }

    private function copySalesChannels(int $sourceId, int $targetId): void
    {
        foreach (OutletSalesChannel::query()->where('outlet_id', $sourceId)->get() as $src) {
            OutletSalesChannel::query()->updateOrCreate(
                ['outlet_id' => $targetId, 'sales_channel_id' => $src->sales_channel_id],
                $src->only(['is_active', 'commission_percent', 'tax_rate_percent', 'service_charge_rate_percent', 'tax_inclusive', 'service_charge_taxable', 'version', 'updated_by'])
            );
        }

        // Ensure any active channel missing in source is still created with defaults.
        foreach (SalesChannel::query()->where('is_active', true)->get() as $channel) {
            OutletSalesChannel::query()->firstOrCreate(
                ['outlet_id' => $targetId, 'sales_channel_id' => $channel->id],
                [
                    'is_active' => true,
                    'commission_percent' => '0.00',
                    'tax_rate_percent' => '0.00',
                    'service_charge_rate_percent' => '0.00',
                    'tax_inclusive' => false,
                    'service_charge_taxable' => true,
                    'version' => 0,
                ]
            );
        }
    }

    private function copyChannelPrices(int $sourceId, int $targetId): void
    {
        // outlet_variant_channel_prices
        foreach (OutletVariantChannelPrice::query()->where('outlet_id', $sourceId)->get() as $src) {
            OutletVariantChannelPrice::query()->updateOrCreate(
                ['outlet_id' => $targetId, 'product_variant_id' => $src->product_variant_id, 'sales_channel_id' => $src->sales_channel_id],
                $src->except(['id', 'outlet_id', 'created_at', 'updated_at'])
            );
        }

        // outlet_modifier_channel_prices
        foreach (OutletModifierChannelPrice::query()->where('outlet_id', $sourceId)->get() as $src) {
            OutletModifierChannelPrice::query()->updateOrCreate(
                ['outlet_id' => $targetId, 'modifier_option_id' => $src->modifier_option_id, 'sales_channel_id' => $src->sales_channel_id],
                $src->except(['id', 'outlet_id', 'created_at', 'updated_at'])
            );
        }
    }
}
