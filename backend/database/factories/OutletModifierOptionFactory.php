<?php

namespace Database\Factories;

use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierOption;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletModifierOption>
 */
class OutletModifierOptionFactory extends Factory
{
    protected $model = OutletModifierOption::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'modifier_option_id' => ModifierOption::factory(),
            'price_delta' => '0.00',
            'is_available' => true,
            'unavailable_reason' => null,
        ];
    }

    public function forOutlet(Outlet $outlet): static
    {
        return $this->state(fn (array $attributes) => ['outlet_id' => $outlet->id]);
    }

    public function unavailable(string $reason = 'Sold out'): static
    {
        return $this->state(fn (array $attributes) => [
            'is_available' => false,
            'unavailable_reason' => $reason,
        ]);
    }
}
