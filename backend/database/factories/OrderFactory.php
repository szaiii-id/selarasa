<?php

namespace Database\Factories;

use App\Models\CashierShift;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\SalesChannel;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $subtotal = '10000.00';

        return [
            'outlet_id' => Outlet::factory(),
            'cashier_shift_id' => CashierShift::factory(),
            'cashier_user_id' => User::factory(),
            'sales_channel_id' => SalesChannel::factory(),
            'order_number' => 'ORD-TEST-'.now()->format('Ymd').'-'.str_pad(
                (string) fake()->unique()->numberBetween(1, 9999),
                4,
                '0',
                STR_PAD_LEFT,
            ),
            'status' => Order::STATUS_COMPLETED,
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', Str::uuid()->toString()),
            'is_grace_period_order' => false,
            'has_stock_warning' => false,
            'channel_code_snapshot' => 'dine_in',
            'channel_name_snapshot' => 'Dine In',
            'channel_type_snapshot' => 'direct',
            'commission_percent_snapshot' => '0.00',
            'tax_rate_percent_snapshot' => '0.00',
            'service_charge_rate_percent_snapshot' => '0.00',
            'tax_inclusive_snapshot' => false,
            'service_charge_taxable_snapshot' => false,
            'subtotal_amount' => $subtotal,
            'service_charge_amount' => '0.00',
            'item_tax_amount' => '0.00',
            'service_charge_tax_amount' => '0.00',
            'tax_amount' => '0.00',
            'rounding_amount' => '0.00',
            'grand_total' => $subtotal,
            'commission_amount' => '0.00',
            'net_proceeds' => $subtotal,
            'merchant_payout_estimate' => $subtotal,
            'total_hpp_snapshot' => '3000.00',
            'hpp_status' => 'complete',
            'customer_note' => null,
            'version' => 0,
            'completed_at' => now(),
        ];
    }
}
