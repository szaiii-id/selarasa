<?php

namespace Database\Factories;

use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CashierShiftCashMovement>
 */
class CashierShiftCashMovementFactory extends Factory
{
    protected $model = CashierShiftCashMovement::class;

    public function definition(): array
    {
        return [
            'cashier_shift_id' => CashierShift::factory(),
            'outlet_id' => fn (array $attributes): int => (int) CashierShift::query()
                ->findOrFail($attributes['cashier_shift_id'])
                ->outlet_id,
            'type' => CashierShiftCashMovement::TYPE_CASH_IN,
            'category' => 'operational',
            'amount' => '50000.00',
            'reason' => 'Tambahan modal receh',
            'reference_note' => null,
            'reverses_movement_id' => null,
            'created_by_user_id' => User::factory(),
            'approved_by_user_id' => null,
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::uuid()->toString()),
            'occurred_at' => now(),
        ];
    }

    public function cashOut(): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => CashierShiftCashMovement::TYPE_CASH_OUT,
            'category' => 'petty_purchase',
            'reason' => 'Pembelian es batu',
        ]);
    }
}
