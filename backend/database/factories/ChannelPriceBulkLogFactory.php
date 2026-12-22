<?php

namespace Database\Factories;

use App\Models\ChannelPriceBulkLog;
use App\Models\Outlet;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ChannelPriceBulkLog>
 */
class ChannelPriceBulkLogFactory extends Factory
{
    protected $model = ChannelPriceBulkLog::class;

    public function definition(): array
    {
        $parameters = [
            'source_channel' => 'dine_in',
            'markup_type' => 'percent',
            'markup_value' => '25.00',
            'rounding_step' => '500',
            'rounding_mode' => 'up',
        ];

        return [
            'outlet_id' => Outlet::factory(),
            'source_ref' => 'dine_in',
            'target_sales_channel_id' => SalesChannel::factory(),
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', json_encode($parameters, JSON_THROW_ON_ERROR)),
            'parameters_json' => $parameters,
            'summary_json' => ['created' => 0, 'updated' => 0, 'skipped' => 0],
            'reason' => 'Markup awal kanal',
            'executed_by' => User::factory(),
        ];
    }
}
