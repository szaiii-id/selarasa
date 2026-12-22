<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\OutletSalesChannel;
use App\Models\SalesChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletSalesChannel>
 */
class OutletSalesChannelFactory extends Factory
{
    protected $model = OutletSalesChannel::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'sales_channel_id' => SalesChannel::factory(),
            'is_active' => true,
            'commission_percent' => '0.00',
            'tax_rate_percent' => '0.00',
            'service_charge_rate_percent' => '0.00',
            'tax_inclusive' => false,
            'service_charge_taxable' => true,
            'version' => 0,
            'updated_by' => null,
        ];
    }

    public function forOutlet(Outlet $outlet): static
    {
        return $this->state(fn (array $attributes) => ['outlet_id' => $outlet->id]);
    }

    public function forChannel(SalesChannel $channel): static
    {
        return $this->state(fn (array $attributes) => ['sales_channel_id' => $channel->id]);
    }

    public function aggregator(): static
    {
        return $this->state(fn (array $attributes) => [
            'commission_percent' => '20.00',
            'tax_inclusive' => true,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
