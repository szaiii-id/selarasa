<?php

namespace Database\Factories;

use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierChannelPrice;
use App\Models\SalesChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletModifierChannelPrice>
 */
class OutletModifierChannelPriceFactory extends Factory
{
    protected $model = OutletModifierChannelPrice::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'modifier_option_id' => ModifierOption::factory(),
            'sales_channel_id' => SalesChannel::factory(),
            'price_delta' => '0.00',
            'is_available_on_channel' => true,
            'unavailable_reason' => null,
            'version' => 0,
            'updated_by' => null,
        ];
    }

    public function unavailable(string $reason = 'Sold out'): static
    {
        return $this->state(fn (array $attributes) => [
            'is_available_on_channel' => false,
            'unavailable_reason' => $reason,
        ]);
    }
}
