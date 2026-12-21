<?php

namespace Database\Factories;

use App\Models\ModifierGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ModifierGroup>
 */
class ModifierGroupFactory extends Factory
{
    protected $model = ModifierGroup::class;

    public function definition(): array
    {
        return [
            'name' => ucfirst($this->faker->unique()->words(2, true)),
            'selection_type' => 'single',
            'min_select' => 0,
            'max_select' => 1,
            'sort_order' => 0,
            'is_active' => true,
            'version' => 0,
        ];
    }

    public function multiple(): static
    {
        return $this->state(fn (array $attributes) => [
            'selection_type' => 'multiple',
            'max_select' => 2,
        ]);
    }

    public function required(): static
    {
        return $this->state(fn (array $attributes) => [
            'min_select' => 1,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
