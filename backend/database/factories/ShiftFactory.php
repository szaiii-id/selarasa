<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\Shift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shift>
 */
class ShiftFactory extends Factory
{
    protected $model = Shift::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startHour = $this->faker->numberBetween(0, 11);

        $endHour = $this->faker->numberBetween(12, 23);

        $outletId = Outlet::query()->where('code', 'OUTLET-01')->value('id');

        if ($outletId === null) {
            $outlet = Outlet::factory()->create(['code' => 'OUTLET-01', 'name' => 'Outlet Utama', 'timezone' => 'Asia/Makassar']);
            $outletId = $outlet->id;
        }

        return [
            'outlet_id' => $outletId,

            'name' => ucfirst($this->faker->unique()->word()).' Shift '.$this->faker->unique()->numerify('###'),

            'start_time' => sprintf('%02d:00:00', $startHour),
            'end_time' => sprintf('%02d:00:00', $endHour),

            'is_active' => true,
            'version' => 0,
        ];
    }

    /**
     * State helper: Indicate that the shift is inactive.
     *
     * Cara pakai di test: Shift::factory()->inactive()->create();
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
