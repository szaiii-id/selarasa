<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderPayment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderPayment>
 */
class OrderPaymentFactory extends Factory
{
    protected $model = OrderPayment::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'payment_method' => OrderPayment::METHOD_CASH,
            'amount' => '10000.00',
            'cash_received' => '20000.00',
            'change_amount' => '10000.00',
            'external_reference' => null,
            'paid_at' => now(),
        ];
    }
}
