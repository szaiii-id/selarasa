<?php

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->base = '/api/v1/backoffice/catalog';

    $this->group = fn (array $attributes = []): ModifierGroup => ModifierGroup::factory()->create($attributes);

    $this->option = fn (ModifierGroup $group, array $attributes = []): ModifierOption => ModifierOption::factory()->create([
        'modifier_group_id' => $group->id,
        ...$attributes,
    ]);

    $this->product = fn (string $stockMode = 'recipe', bool $active = true): Product => Product::factory()->create([
        'stock_mode' => $stockMode,
        'is_active' => $active,
    ]);

    $this->attach = fn (Product $product, ModifierGroup $group, ?int $min = null, ?int $max = null): ProductModifierGroup => ProductModifierGroup::factory()->create([
        'product_id' => $product->id,
        'modifier_group_id' => $group->id,
        'min_select_override' => $min,
        'max_select_override' => $max,
    ]);
});

// ==========================================
// GROUP GUARDS
// ==========================================

describe('group guards', function () {

    it('refuses to delete an attached group and lists the products', function () {
        $group = ($this->group)();
        $product = ($this->product)();
        ($this->attach)($product, $group);

        Sanctum::actingAs($this->admin);

        $this->deleteJson("{$this->base}/modifier-groups/{$group->id}")
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_products.0.product_id', $product->id)
            ->assertJsonPath('errors.affected_products.0.product_name', $product->name)
            ->assertJsonPath('errors.affected_products.0.stock_mode', 'recipe');
    });

    it('counts non-deleted products only, including inactive ones', function () {
        $group = ($this->group)();
        $inactive = ($this->product)('recipe', false);
        $deleted = ($this->product)();
        ($this->attach)($inactive, $group);
        ($this->attach)($deleted, $group);
        $deleted->delete();

        Sanctum::actingAs($this->admin);

        $response = $this->deleteJson("{$this->base}/modifier-groups/{$group->id}")->assertStatus(409);

        expect(collect($response->json('errors.affected_products'))->pluck('product_id')->all())
            ->toBe([$inactive->id]);
    });

    it('deletes an unattached group', function () {
        $group = ($this->group)();

        Sanctum::actingAs($this->admin);

        $this->deleteJson("{$this->base}/modifier-groups/{$group->id}")->assertOk();

        $this->assertSoftDeleted('modifier_groups', ['id' => $group->id]);
    });

    it('refuses a single-select change when a product override allows more', function () {
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 5]);
        $product = ($this->product)();
        ($this->attach)($product, $group, null, 2);

        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->base}/modifier-groups/{$group->id}", [
            'selection_type' => 'single',
            'max_select' => 1,
            'expected_version' => 0,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_products.0.product_id', $product->id);
    });

    it('refuses a minimum above the active option count', function () {
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 3]);
        ($this->option)($group);
        $product = ($this->product)();
        ($this->attach)($product, $group);

        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->base}/modifier-groups/{$group->id}", [
            'min_select' => 2,
            'expected_version' => 0,
        ])->assertStatus(409);
    });

    it('refuses to deactivate a required attached group but allows an optional one', function () {
        $required = ($this->group)(['selection_type' => 'multiple', 'min_select' => 1, 'max_select' => 2]);
        ($this->option)($required);
        ($this->attach)(($this->product)(), $required);

        $optional = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 2]);
        ($this->attach)(($this->product)(), $optional);

        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->base}/modifier-groups/{$required->id}", [
            'is_active' => false,
            'expected_version' => 0,
        ])->assertStatus(409);

        $this->putJson("{$this->base}/modifier-groups/{$optional->id}", [
            'is_active' => false,
            'expected_version' => 0,
        ])->assertOk();
    });
});

// ==========================================
// OPTION GUARDS
// ==========================================

describe('option guards', function () {

    it('refuses to deactivate or delete an option that a product still requires', function () {
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 2, 'max_select' => 2]);
        $first = ($this->option)($group);
        ($this->option)($group);
        $product = ($this->product)();
        ($this->attach)($product, $group);

        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->base}/modifier-options/{$first->id}", [
            'is_active' => false,
            'expected_version' => 0,
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_products.0.product_id', $product->id);

        $this->deleteJson("{$this->base}/modifier-options/{$first->id}")->assertStatus(409);
    });

    it('allows deactivation when another active option still satisfies the minimum', function () {
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 1, 'max_select' => 2]);
        $first = ($this->option)($group);
        ($this->option)($group);
        ($this->attach)(($this->product)(), $group);

        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->base}/modifier-options/{$first->id}", [
            'is_active' => false,
            'expected_version' => 0,
        ])->assertOk();
    });
});

// ==========================================
// RULE GUARDS
// ==========================================

describe('rule guards', function () {

    it('refuses recipe rules when the group is attached to a non-stock product', function () {
        $group = ($this->group)();
        $option = ($this->option)($group);
        $product = ($this->product)('none');
        ($this->attach)($product, $group);

        $unit = Unit::factory()->create();
        $material = RawMaterial::factory()->create();
        $rule = [
            'action' => 'ADD',
            'target_raw_material_id' => $material->id,
            'qty' => '10.0000',
            'unit_id' => $unit->id,
        ];

        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->base}/modifier-options/{$option->id}/rules", [
            'expected_version' => 0,
            'rules' => [$rule],
        ])
            ->assertStatus(409)
            ->assertJsonPath('errors.affected_products.0.product_id', $product->id);
    });

    it('allows clearing rules on a non-stock product', function () {
        $group = ($this->group)();
        $option = ($this->option)($group);
        ($this->attach)(($this->product)('none'), $group);

        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->base}/modifier-options/{$option->id}/rules", [
            'expected_version' => 0,
            'rules' => [],
        ])->assertOk();
    });

    it('allows recipe rules on a recipe-stock product', function () {
        $group = ($this->group)();
        $option = ($this->option)($group);
        ($this->attach)(($this->product)('recipe'), $group);

        $unit = Unit::factory()->create();
        $material = RawMaterial::factory()->create();

        Sanctum::actingAs($this->admin);

        $this->putJson("{$this->base}/modifier-options/{$option->id}/rules", [
            'expected_version' => 0,
            'rules' => [[
                'action' => 'ADD',
                'target_raw_material_id' => $material->id,
                'qty' => '10.0000',
                'unit_id' => $unit->id,
            ]],
        ])->assertOk();
    });
});
