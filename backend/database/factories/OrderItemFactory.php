<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'product_id' => Product::factory(),
            'product_variant_id' => ProductVariant::factory(),
            'product_name_snapshot' => 'Caffe Latte',
            'variant_name_snapshot' => 'Large',
            'sku_snapshot' => 'LAT-L',
            'is_taxable_snapshot' => true,
            'is_service_chargeable_snapshot' => true,
            'unit_base_price' => '35000.00',
            'unit_modifiers_total' => '4000.00',
            'unit_price' => '39000.00',
            'quantity' => 1,
            'line_subtotal' => '39000.00',
            'unit_hpp_snapshot' => '13200.00',
            'line_hpp_snapshot' => '13200.00',
            'hpp_status' => 'complete',
            'notes' => null,
        ];
    }
}
