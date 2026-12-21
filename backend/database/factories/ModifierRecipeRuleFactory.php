<?php

namespace Database\Factories;

use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\RawMaterial;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ModifierRecipeRule>
 */
class ModifierRecipeRuleFactory extends Factory
{
    protected $model = ModifierRecipeRule::class;

    public function definition(): array
    {
        return [
            'modifier_option_id' => ModifierOption::factory(),
            'action' => 'REMOVE',
            'target_raw_material_id' => RawMaterial::factory(),
            'replacement_raw_material_id' => null,
            'qty' => null,
            'unit_id' => null,
        ];
    }

    public function scale(string $qty = '0.5000'): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => 'SCALE',
            'replacement_raw_material_id' => null,
            'qty' => $qty,
            'unit_id' => null,
        ]);
    }

    public function add(string $qty = '10.0000', ?Unit $unit = null): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => 'ADD',
            'replacement_raw_material_id' => null,
            'qty' => $qty,
            'unit_id' => $unit?->id ?? Unit::factory(),
        ]);
    }

    public function replace(?RawMaterial $replacement = null, ?string $qty = null, ?Unit $unit = null): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => 'REPLACE',
            'replacement_raw_material_id' => $replacement?->id ?? RawMaterial::factory(),
            'qty' => $qty,
            'unit_id' => $qty === null ? null : ($unit?->id ?? Unit::factory()),
        ]);
    }
}
