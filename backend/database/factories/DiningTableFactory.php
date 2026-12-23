<?php

namespace Database\Factories;

use App\Models\DiningArea;
use App\Models\DiningTable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DiningTable>
 */
class DiningTableFactory extends Factory
{
    protected $model = DiningTable::class;

    public function definition(): array
    {
        return [
            'dining_area_id' => DiningArea::factory(),
            'outlet_id' => fn (array $attributes): int => (int) DiningArea::query()
                ->findOrFail($attributes['dining_area_id'])
                ->outlet_id,
            'code' => strtoupper($this->faker->unique()->bothify('T-###')),
            'name' => 'Meja '.$this->faker->numberBetween(1, 99),
            'capacity' => 4,
            'sort_order' => 0,
            'is_active' => true,
            'version' => 0,
        ];
    }
}
