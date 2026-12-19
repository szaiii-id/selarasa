<?php

namespace Database\Factories;

use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UnitConversion>
 */
class UnitConversionFactory extends Factory
{
    protected $model = UnitConversion::class;

    public function definition(): array
    {
        return [
            'ingredient_id' => null,
            'from_unit_id' => Unit::factory(),
            'to_unit_id' => Unit::factory(),
            'multiplier' => $this->faker->randomFloat(4, 1, 1000),
            'is_active' => true,
        ];
    }

    /**
     * Scope the conversion to a specific ingredient.
     * A new raw material is created when none is given.
     */
    public function forIngredient(?RawMaterial $ingredient = null): static
    {
        return $this->state(fn (array $attributes) => [
            'ingredient_id' => $ingredient?->id ?? RawMaterial::factory(),
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
