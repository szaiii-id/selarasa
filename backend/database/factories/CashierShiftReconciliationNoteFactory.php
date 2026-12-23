<?php

namespace Database\Factories;

use App\Models\CashierShiftReconciliation;
use App\Models\CashierShiftReconciliationNote;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashierShiftReconciliationNote>
 */
class CashierShiftReconciliationNoteFactory extends Factory
{
    protected $model = CashierShiftReconciliationNote::class;

    public function definition(): array
    {
        return [
            'cashier_shift_reconciliation_id' => CashierShiftReconciliation::factory(),
            'note' => 'Selisih uang koin kembalian',
            'submitted_by_user_id' => User::factory(),
            'submitted_at' => now(),
        ];
    }
}
