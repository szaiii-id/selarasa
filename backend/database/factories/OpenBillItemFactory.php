<?php

namespace Database\Factories;

use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenBillItem>
 */
class OpenBillItemFactory extends Factory
{
    protected $model = OpenBillItem::class;

    public function definition(): array
    {
        return [
            'open_bill_id' => OpenBill::factory(),
            'origin_bill_id' => fn (array $attributes): int => (int) $attributes['open_bill_id'],
            'product_variant_id' => ProductVariant::factory(),
            'product_id' => fn (array $attributes): int => (int) ProductVariant::query()
                ->findOrFail($attributes['product_variant_id'])
                ->product_id,
            'product_name_snapshot' => 'Latte',
            'variant_name_snapshot' => 'Large',
            'sku_snapshot' => 'LAT-L',
            'quantity' => 1,
            'unit_price_snapshot' => '25000.00',
            'modifiers_unit_total_snapshot' => '0.00',
            'line_subtotal_snapshot' => '25000.00',
            'notes' => null,
            'status' => OpenBillItem::STATUS_DRAFT,
            'round_no' => null,
            'fired_at' => null,
            'fired_by_user_id' => null,
            'voided_at' => null,
            'voided_by_user_id' => null,
            'void_approved_by_user_id' => null,
            'void_reason' => null,
        ];
    }

    public function fired(int $round = 1): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => OpenBillItem::STATUS_FIRED,
            'round_no' => $round,
            'fired_at' => now(),
        ]);
    }
}
