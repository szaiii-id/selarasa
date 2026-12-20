<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletCatalogSetting>
 */
class OutletCatalogSettingFactory extends Factory
{
    protected $model = OutletCatalogSetting::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'target_food_cost_percent' => OutletCatalogSetting::DEFAULT_TARGET_FOOD_COST_PERCENT,
            'updated_by' => null,
        ];
    }
}
