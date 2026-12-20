<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProductVariant>
 */
class ProductVariantFactory extends Factory
{
    protected $model = ProductVariant::class;

    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'name' => 'Default',
            'sku' => Str::upper($this->faker->unique()->bothify('VAR-####??')),
            'default_price' => '10000.00',
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function nonDefault(): static
    {
        return $this->state(fn (array $attributes) => ['is_default' => false]);
    }
}
