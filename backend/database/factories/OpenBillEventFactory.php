<?php

namespace Database\Factories;

use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenBillEvent>
 */
class OpenBillEventFactory extends Factory
{
    protected $model = OpenBillEvent::class;

    public function definition(): array
    {
        return [
            'open_bill_id' => OpenBill::factory(),
            'outlet_id' => fn (array $attributes): int => (int) OpenBill::query()
                ->findOrFail($attributes['open_bill_id'])
                ->outlet_id,
            'event_type' => OpenBillEvent::BILL_OPENED,
            'actor_user_id' => User::factory(),
            'approved_by_user_id' => null,
            'reason' => null,
            'metadata' => null,
            'idempotency_key' => null,
            'request_fingerprint' => null,
            'occurred_at' => now(),
        ];
    }
}
