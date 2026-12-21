<?php

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value]);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
    $this->packaging = Unit::factory()->create(['code' => 'KARTON', 'dimension' => 'packaging']);

    $this->category = RawMaterialCategory::factory()->create();
    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'base_unit_id' => $this->gram->id,
        'unit' => 'kg',
        'is_active' => true,
    ]);
    $this->replacement = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'base_unit_id' => $this->gram->id,
        'unit' => 'kg',
        'is_active' => true,
    ]);

    $this->product = Product::factory()->create(['stock_mode' => 'recipe']);
    $this->group = ModifierGroup::factory()->create([
        'name' => 'Pilihan Susu',
        'selection_type' => 'multiple',
        'min_select' => 0,
        'max_select' => 3,
    ]);
    $this->option = ModifierOption::factory()->create([
        'modifier_group_id' => $this->group->id,
        'name' => 'Oat Milk',
    ]);

    ProductModifierGroup::factory()->create([
        'product_id' => $this->product->id,
        'modifier_group_id' => $this->group->id,
    ]);

    $this->rule = fn (array $attributes = []): ModifierRecipeRule => ModifierRecipeRule::factory()->create([
        'modifier_option_id' => $this->option->id,
        'target_raw_material_id' => $this->material->id,
        ...$attributes,
    ]);

    Sanctum::actingAs($this->admin);
});

function modifierGuardMaterialPayload(RawMaterial $material, RawMaterialCategory $category, Unit $baseUnit): array
{
    return [
        'category_id' => $category->id,
        'sku' => $material->sku,
        'name' => $material->name,
        'unit' => 'kg',
        'minimum_stock' => 10,
        'base_unit_id' => $baseUnit->id,
    ];
}

describe('raw material guards', function () {

    it('rejects deactivating a material used as a rule target', function () {
        ($this->rule)();

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
            ...modifierGuardMaterialPayload($this->material, $this->category, $this->gram),
            'is_active' => false,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_products.0.product_id', $this->product->id)
            ->assertJsonPath('errors.affected_modifier_groups.0.modifier_group_id', $this->group->id)
            ->assertJsonPath('errors.affected_modifier_options.0.modifier_option_id', $this->option->id);

        $this->assertDatabaseHas('raw_materials', ['id' => $this->material->id, 'is_active' => true]);
    });

    it('rejects deactivating a material used as a replacement', function () {
        ($this->rule)([
            'action' => 'REPLACE',
            'replacement_raw_material_id' => $this->replacement->id,
        ]);

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->replacement->id}", [
            ...modifierGuardMaterialPayload($this->replacement, $this->category, $this->gram),
            'is_active' => false,
        ])->assertStatus(409);
    });

    it('rejects changing the base unit of a material used by a rule', function () {
        ($this->rule)();

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
            ...modifierGuardMaterialPayload($this->material, $this->category, $this->kilogram),
        ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Bahan baku masih digunakan oleh rule modifier aktif dan satuan dasarnya tidak dapat diubah.');
    });

    it('allows deactivation once the rule is gone', function () {
        $rule = ($this->rule)();
        $rule->delete();

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
            ...modifierGuardMaterialPayload($this->material, $this->category, $this->gram),
            'is_active' => false,
        ])->assertOk();
    });
});

describe('unit guards', function () {

    it('rejects deactivating and deleting a unit used by a rule', function () {
        ($this->rule)([
            'action' => 'ADD',
            'qty' => '10.0000',
            'unit_id' => $this->packaging->id,
        ]);

        $payload = [
            'code' => $this->packaging->code,
            'name' => $this->packaging->name,
            'dimension' => $this->packaging->dimension,
            'is_active' => false,
        ];

        $this->putJson("/api/v1/backoffice/inventory/units/{$this->packaging->id}", $payload)
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_modifier_options.0.modifier_option_id', $this->option->id);

        $this->deleteJson("/api/v1/backoffice/inventory/units/{$this->packaging->id}")
            ->assertStatus(409);

        $this->assertDatabaseHas('units', ['id' => $this->packaging->id, 'is_active' => true]);
    });
    it('rejects changing the dimension of a unit used by a rule', function () {
        ($this->rule)([
            'action' => 'ADD',
            'qty' => '10.0000',
            'unit_id' => $this->packaging->id,
        ]);

        $this->putJson("/api/v1/backoffice/inventory/units/{$this->packaging->id}", [
            'code' => $this->packaging->code,
            'name' => $this->packaging->name,
            'dimension' => 'mass',
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_modifier_groups.0.modifier_group_id', $this->group->id);
    });

});

describe('conversion guards', function () {

    beforeEach(function () {
        $this->conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
            'is_active' => true,
        ]);

        ($this->rule)([
            'action' => 'ADD',
            'qty' => '10.0000',
            'unit_id' => $this->kilogram->id,
        ]);
    });

    it('rejects deleting a conversion a rule path needs', function () {
        $this->deleteJson("/api/v1/backoffice/inventory/unit-conversions/{$this->conversion->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_modifier_groups.0.modifier_group_id', $this->group->id);

        $this->assertDatabaseHas('unit_conversions', ['id' => $this->conversion->id]);
    });

    it('rejects deactivating a conversion a rule path needs', function () {
        $this->putJson("/api/v1/backoffice/inventory/unit-conversions/{$this->conversion->id}", [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
            'is_active' => false,
        ])->assertStatus(409);
    });
});

describe('stock mode guard', function () {

    it('rejects switching to none when an attached group has rules', function () {
        ($this->rule)();

        $this->putJson("/api/v1/backoffice/catalog/products/{$this->product->id}", [
            'stock_mode' => 'none',
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_products.0.product_id', $this->product->id)
            ->assertJsonPath('errors.affected_modifier_groups.0.modifier_group_id', $this->group->id);

        $this->assertDatabaseHas('products', ['id' => $this->product->id, 'stock_mode' => 'recipe']);
    });

    it('allows switching to none when the attached group has no rules', function () {
        $this->putJson("/api/v1/backoffice/catalog/products/{$this->product->id}", [
            'stock_mode' => 'none',
        ])
            ->assertOk()
            ->assertJsonPath('data.stock_mode', 'none');
    });
});

describe('rule save reference locks', function () {

    it('accepts a rule whose unit converts to the target base unit', function () {
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
            'is_active' => true,
        ]);

        $this->putJson("/api/v1/backoffice/catalog/modifier-options/{$this->option->id}/rules", [
            'expected_version' => 0,
            'rules' => [[
                'action' => 'ADD',
                'target_raw_material_id' => $this->material->id,
                'qty' => '10.0000',
                'unit_id' => $this->kilogram->id,
            ]],
        ])->assertOk();
    });

    it('rejects a rule whose unit cannot convert to the target base unit', function () {
        $this->putJson("/api/v1/backoffice/catalog/modifier-options/{$this->option->id}/rules", [
            'expected_version' => 0,
            'rules' => [[
                'action' => 'ADD',
                'target_raw_material_id' => $this->material->id,
                'qty' => '10.0000',
                'unit_id' => $this->kilogram->id,
            ]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rules.0.qty']);
    });
});
