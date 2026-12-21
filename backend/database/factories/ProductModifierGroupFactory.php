<?php

namespace Database\Factories;

use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductModifierGroup>
 */
class ProductModifierGroupFactory extends Factory
{
    protected $model = ProductModifierGroup::class;

    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'modifier_group_id' => ModifierGroup::factory(),
            'min_select_override' => null,
            'max_select_override' => null,
            'sort_order' => 0,
        ];
    }

    public function withOverrides(?int $minSelect, ?int $maxSelect): static
    {
        return $this->state(fn (array $attributes) => [
            'min_select_override' => $minSelect,
            'max_select_override' => $maxSelect,
        ]);
    }
}
