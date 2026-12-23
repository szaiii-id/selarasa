<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\OutletDiningSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletDiningSetting>
 */
class OutletDiningSettingFactory extends Factory
{
    protected $model = OutletDiningSetting::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'enforce_stock_soft_check' => true,
            'require_pin_for_reprint' => false,
            'allow_hold_without_table' => true,
            'version' => 0,
            'updated_by' => null,
        ];
    }
}
