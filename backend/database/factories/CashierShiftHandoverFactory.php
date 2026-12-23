<?php

namespace Database\Factories;

use App\Models\CashierShift;
use App\Models\CashierShiftHandover;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashierShiftHandover>
 */
class CashierShiftHandoverFactory extends Factory
{
    protected $model = CashierShiftHandover::class;

    public function definition(): array
    {
        return [
            'cashier_shift_id' => CashierShift::factory(),
            'from_user_id' => User::factory(),
            'to_user_id' => User::factory(),
            'amount_counted' => '500000.00',
            'expected_at_handover' => null,
            'variance_at_handover' => null,
            'notes' => null,
            'denomination_breakdown' => null,
            'blind_close_applied' => false,
            'counted_at' => now(),
        ];
    }
}
