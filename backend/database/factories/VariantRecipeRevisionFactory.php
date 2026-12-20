<?php

namespace Database\Factories;

use App\Models\ProductVariant;
use App\Models\User;
use App\Models\VariantRecipeRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VariantRecipeRevision>
 */
class VariantRecipeRevisionFactory extends Factory
{
    protected $model = VariantRecipeRevision::class;

    public function definition(): array
    {
        return [
            'product_variant_id' => ProductVariant::factory(),
            'version' => 1,
            'change_type' => 'create',
            'reason' => $this->faker->sentence(),
            'source_variant_id' => null,
            'source_version' => null,
            'items_snapshot' => [],
            'changed_by' => User::factory(),
            'created_at' => now(),
        ];
    }
}
