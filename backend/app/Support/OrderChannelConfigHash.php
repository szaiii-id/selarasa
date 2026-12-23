<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\OutletSalesChannel;
use App\Models\SalesChannel;

/**
 * Stable hash of the channel configuration that drives order totals and
 * payment rules. Clients echo it back on checkout so a stale quote is caught
 * even when the amount happens to stay the same (for example a commission
 * change on a direct channel or a version bump).
 */
final class OrderChannelConfigHash
{
    public static function make(OutletSalesChannel $config, SalesChannel $channel): string
    {
        $payload = [
            'outlet_id' => (int) $config->outlet_id,
            'sales_channel_id' => (int) $config->sales_channel_id,
            'channel_code' => (string) $channel->code,
            'channel_type' => (string) $channel->channel_type,
            'is_active' => (bool) $config->is_active,
            'commission_percent' => BcMath::round((string) $config->commission_percent, BcMath::MONEY_SCALE),
            'tax_rate_percent' => BcMath::round((string) $config->tax_rate_percent, BcMath::MONEY_SCALE),
            'service_charge_rate_percent' => BcMath::round(
                (string) $config->service_charge_rate_percent,
                BcMath::MONEY_SCALE,
            ),
            'tax_inclusive' => (bool) $config->tax_inclusive,
            'service_charge_taxable' => (bool) $config->service_charge_taxable,
            'version' => (int) $config->version,
        ];

        ksort($payload);

        return 'sha256:'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
