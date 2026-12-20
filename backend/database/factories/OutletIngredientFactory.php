<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletIngredient>
 */
class OutletIngredientFactory extends Factory
{
    protected $model = OutletIngredient::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'raw_material_id' => RawMaterial::factory(),
            'stock_qty' => 0,
            'minimum_stock' => 0,
            'wac_unit_cost' => 0,
            'inventory_value' => 0,
            'needs_cost_baseline' => false,
        ];
    }
}
