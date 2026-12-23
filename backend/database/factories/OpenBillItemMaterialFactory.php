<?php

namespace Database\Factories;

use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\RawMaterial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenBillItemMaterial>
 */
class OpenBillItemMaterialFactory extends Factory
{
    protected $model = OpenBillItemMaterial::class;

    public function definition(): array
    {
        return [
            'open_bill_item_id' => OpenBillItem::factory(),
            'outlet_id' => fn (array $attributes): int => (int) OpenBillItem::query()
                ->findOrFail($attributes['open_bill_item_id'])
                ->openBill
                ->outlet_id,
            'raw_material_id' => RawMaterial::factory(),
            'reserved_qty' => '10.0000',
            'released_at' => null,
            'release_reason' => null,
        ];
    }
}
