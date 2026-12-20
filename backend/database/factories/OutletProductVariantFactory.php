<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\OutletProductVariant;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletProductVariant>
 */
class OutletProductVariantFactory extends Factory
{
    protected $model = OutletProductVariant::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'product_variant_id' => ProductVariant::factory(),
            'price' => '10000.00',
            'is_available' => true,
            'unavailable_reason' => null,
        ];
    }

    public function forOutlet(Outlet $outlet): static
    {
        return $this->state(fn (array $attributes) => ['outlet_id' => $outlet->id]);
    }

    public function unavailable(string $reason = 'Sold out'): static
    {
        return $this->state(fn (array $attributes) => [
            'is_available' => false,
            'unavailable_reason' => $reason,
        ]);
    }
}
