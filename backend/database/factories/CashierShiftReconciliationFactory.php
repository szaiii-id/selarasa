<?php

namespace Database\Factories;

use App\Models\CashierShift;
use App\Models\CashierShiftReconciliation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CashierShiftReconciliation>
 */
class CashierShiftReconciliationFactory extends Factory
{
    protected $model = CashierShiftReconciliation::class;

    public function definition(): array
    {
        return [
            'cashier_shift_id' => CashierShift::factory(),
            'outlet_id' => fn (array $attributes): int => (int) CashierShift::query()
                ->findOrFail($attributes['cashier_shift_id'])
                ->outlet_id,
            'reconciliation_type' => CashierShiftReconciliation::TYPE_NORMAL_CLOSE,
            'opening_balance' => '300000.00',
            'cash_sales_gross' => '100000.00',
            'in_shift_void_cash_total' => '0.00',
            'aggregator_sales_total' => '0.00',
            'in_shift_void_aggregator_total' => '0.00',
            'cash_in_total' => '0.00',
            'cash_out_total' => '0.00',
            'expected_balance' => '400000.00',
            'closing_balance' => '395000.00',
            'variance' => '-5000.00',
            'order_count_completed' => 1,
            'order_count_voided_in_shift' => 0,
            'cash_movement_count' => 0,
            'reversal_count' => 0,
            'channel_breakdown_snapshot' => [],
            'handover_segments_snapshot' => [],
            'denomination_breakdown' => null,
            'blind_close_applied' => true,
            'requires_variance_note' => false,
            'closed_by_user_id' => User::factory(),
            'reconciled_by_user_id' => User::factory(),
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::uuid()->toString()),
            'shift_ended_at' => now(),
            'reconciled_at' => now(),
        ];
    }
}
