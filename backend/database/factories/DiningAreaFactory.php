<?php

namespace Database\Factories;

use App\Models\DiningArea;
use App\Models\Outlet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiningArea>
 */
class DiningAreaFactory extends Factory
{
    protected $model = DiningArea::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'name' => 'Area '.strtoupper($this->faker->unique()->bothify('??##')),
            'sort_order' => 0,
            'is_active' => true,
            'version' => 0,
        ];
    }
}
