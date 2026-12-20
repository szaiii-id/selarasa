<?php

namespace Database\Factories;

use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Unit>
 */
class UnitFactory extends Factory
{
    protected $model = Unit::class;

    public function definition(): array
    {
        return [
            'code' => strtoupper($this->faker->unique()->bothify('UNT-###')),
            'name' => ucfirst($this->faker->word()).' Unit',
            'dimension' => $this->faker->randomElement(Unit::DIMENSIONS),
            'is_active' => true,
        ];
    }

    public function mass(): static
    {
        return $this->state(fn (array $attributes) => ['dimension' => 'mass']);
    }

    public function volume(): static
    {
        return $this->state(fn (array $attributes) => ['dimension' => 'volume']);
    }

    public function countUnit(): static
    {
        return $this->state(fn (array $attributes) => ['dimension' => 'count']);
    }

    public function packaging(): static
    {
        return $this->state(fn (array $attributes) => ['dimension' => 'packaging']);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['is_active' => false]);
    }
}
