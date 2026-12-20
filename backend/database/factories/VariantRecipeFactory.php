<?php

namespace Database\Factories;

use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\VariantRecipe;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VariantRecipe>
 */
class VariantRecipeFactory extends Factory
{
    protected $model = VariantRecipe::class;

    public function definition(): array
    {
        return [
            'product_variant_id' => ProductVariant::factory(),
            'raw_material_id' => RawMaterial::factory(),
            'unit_id' => Unit::factory(),
            'net_qty' => $this->faker->randomFloat(4, 1, 500),
            'sort_order' => 0,
        ];
    }
}
