<?php

namespace Database\Factories;

use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\OpenBillGroup;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OpenBill>
 */
class OpenBillFactory extends Factory
{
    protected $model = OpenBill::class;

    public function definition(): array
    {
        $channel = SalesChannel::factory();

        return [
            'opened_by_shift_id' => CashierShift::factory(),
            'outlet_id' => fn (array $attributes): int => (int) CashierShift::query()
                ->findOrFail($attributes['opened_by_shift_id'])
                ->outlet_id,
            'dining_table_id' => null,
            'sales_channel_id' => $channel,
            'channel_code_snapshot' => 'dine_in',
            'channel_name_snapshot' => 'Dine In',
            'channel_type_snapshot' => 'direct',
            'tax_percent_snapshot' => '0.00',
            'service_charge_percent_snapshot' => '0.00',
            'commission_percent_snapshot' => '0.00',
            'tax_inclusive_snapshot' => false,
            'service_charge_taxable_snapshot' => true,
            'bill_number' => 'BILL-TEST-'.strtoupper(Str::random(10)),
            'guest_label' => null,
            'status' => OpenBill::STATUS_OPEN,
            'split_group_id' => function (array $attributes): int {
                $status = (string) ($attributes['status'] ?? OpenBill::STATUS_OPEN);

                return (int) OpenBillGroup::query()->create([
                    'outlet_id' => (int) $attributes['outlet_id'],
                    'dining_table_id' => $attributes['dining_table_id'] ?? null,
                    'closed_at' => $status === OpenBill::STATUS_OPEN ? null : now(),
                    'version' => 0,
                ])->id;
            },
            'current_round_no' => 0,
            'bill_printed_at' => null,
            'proforma_print_count' => 0,
            'proforma_needs_reprint' => false,
            'opened_by_user_id' => User::factory(),
            'settled_order_id' => null,
            'settled_by_user_id' => null,
            'settled_at' => null,
            'merged_into_bill_id' => null,
            'cancelled_by_user_id' => null,
            'cancelled_approved_by_user_id' => null,
            'cancelled_reason' => null,
            'cancelled_at' => null,
            'version' => 0,
            'opened_at' => now(),
        ];
    }
}
