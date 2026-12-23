<?php

namespace Database\Factories;

use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemModifier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OpenBillItemModifier>
 */
class OpenBillItemModifierFactory extends Factory
{
    protected $model = OpenBillItemModifier::class;

    public function definition(): array
    {
        return [
            'open_bill_item_id' => OpenBillItem::factory(),
            'modifier_group_id' => ModifierGroup::factory(),
            'modifier_option_id' => ModifierOption::factory(),
            'group_name_snapshot' => 'Milk',
            'option_name_snapshot' => 'Oat',
            'price_delta_snapshot' => '4000.00',
        ];
    }
}
