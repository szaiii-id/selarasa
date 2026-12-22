<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\OutletVariantChannelPrice;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletVariantChannelPrice>
 */
class OutletVariantChannelPriceFactory extends Factory
{
    protected $model = OutletVariantChannelPrice::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'product_variant_id' => ProductVariant::factory(),
            'sales_channel_id' => SalesChannel::factory(),
            'price' => '10000.00',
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
