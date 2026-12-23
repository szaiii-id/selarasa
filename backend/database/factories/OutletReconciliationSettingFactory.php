<?php

namespace Database\Factories;

use App\Models\Outlet;
use App\Models\OutletReconciliationSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutletReconciliationSetting>
 */
class OutletReconciliationSettingFactory extends Factory
{
    protected $model = OutletReconciliationSetting::class;

    public function definition(): array
    {
        return [
            'outlet_id' => Outlet::factory(),
            'cash_out_approval_threshold' => '100000.00',
            'variance_note_threshold' => '0.00',
            'blind_close_enabled' => true,
            'enforce_cash_out_balance_guard' => true,
            'version' => 0,
            'updated_by' => null,
        ];
    }

    public function forOutlet(Outlet $outlet): static
    {
        return $this->state(fn (array $attributes): array => ['outlet_id' => $outlet->id]);
    }

    public function withoutBlindClose(): static
    {
        return $this->state(fn (array $attributes): array => ['blind_close_enabled' => false]);
    }
}
