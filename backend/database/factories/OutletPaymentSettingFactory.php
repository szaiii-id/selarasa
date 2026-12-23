<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletPaymentSetting>
 */
class OutletPaymentSettingFactory extends Factory
{
    protected $model = OutletPaymentSetting::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'cash_rounding_mode' => OutletPaymentSetting::ROUNDING_NONE,
            'enabled_payment_methods' => OutletPaymentSetting::DIRECT_METHODS,
            'require_reference_for_edc' => false,
            'require_reference_for_transfer' => false,
            'max_split_payments' => 4,
            'version' => 0,
            'updated_by' => null,
        ];
    }

    public function rounding(string $mode): static
    {
        return $this->state(fn (array $attributes): array => ['cash_rounding_mode' => $mode]);
    }
}
