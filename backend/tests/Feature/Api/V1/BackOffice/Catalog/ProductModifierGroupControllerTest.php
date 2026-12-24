<?php

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Models\VariantRecipe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->product = Product::factory()->create(['stock_mode' => 'recipe']);

    $this->url = fn (?Product $product = null): string => '/api/v1/backoffice/catalog/products/'
        .($product ?? $this->product)->id.'/modifier-groups';

    $this->group = function (array $attributes = [], int $options = 1): ModifierGroup {
        $group = ModifierGroup::factory()->create($attributes);

        for ($i = 0; $i < $options; $i++) {
            ModifierOption::factory()->create([
                'modifier_group_id' => $group->id,
                'name' => "Option {$i}",
            ]);
        }

        return $group;
    };
});

describe('authorization', function () {

    it('lets back-office roles list attachments', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson(($this->url)())->assertOk()->assertJsonPath('data', []);
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashier from list and write', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson(($this->url)())->assertForbidden();
        $this->putJson(($this->url)(), ['groups' => []])->assertForbidden();
    });

    it('keeps inventory from attaching groups', function () {
        Sanctum::actingAs($this->inventory);

        $this->putJson(($this->url)(), ['groups' => []])->assertForbidden();
    });
});

describe('attach', function () {

    it('replaces the product attachments with overrides', function () {
        $first = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 3], 2);
        $second = ($this->group)(['selection_type' => 'single'], 1);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)(), [
            'groups' => [
                ['modifier_group_id' => $first->id, 'min_select_override' => 1, 'max_select_override' => 2, 'sort_order' => 1],
                ['modifier_group_id' => $second->id, 'sort_order' => 2],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.0.modifier_group_id', $first->id)
            ->assertJsonPath('data.0.effective_min_select', 1)
            ->assertJsonPath('data.0.effective_max_select', 2)
            ->assertJsonPath('data.1.modifier_group_id', $second->id);

        expect(ProductModifierGroup::query()->where('product_id', $this->product->id)->count())->toBe(2);

        // Replace-all: the next write drops both.
        $this->putJson(($this->url)(), ['groups' => []])->assertOk()->assertJsonPath('data', []);

        expect(ProductModifierGroup::query()->where('product_id', $this->product->id)->count())->toBe(0);
    });

    it('returns the attachments on list', function () {
        $group = ($this->group)();
        ProductModifierGroup::factory()->create([
            'product_id' => $this->product->id,
            'modifier_group_id' => $group->id,
            'min_select_override' => 1,
        ]);

        Sanctum::actingAs($this->inventory);

        $this->getJson(($this->url)())
            ->assertOk()
            ->assertJsonPath('data.0.modifier_group_id', $group->id)
            ->assertJsonPath('data.0.min_select_override', 1)
            ->assertJsonPath('data.0.options_count', 1);
    });

    it('rejects more than 20 groups', function () {
        $groups = [];

        for ($i = 0; $i < 21; $i++) {
            $groups[] = ['modifier_group_id' => ($this->group)()->id];
        }

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)(), ['groups' => $groups])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['groups']);
    });

    it('rejects a duplicate group', function () {
        $group = ($this->group)();

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)(), [
            'groups' => [
                ['modifier_group_id' => $group->id],
                ['modifier_group_id' => $group->id],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['groups.1.modifier_group_id']);
    });

    it('rejects an inactive group', function () {
        $group = ($this->group)(['is_active' => false]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)(), ['groups' => [['modifier_group_id' => $group->id]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['groups.0.modifier_group_id']);
    });

    it('rejects recipe-rule groups on a non-stock product', function () {
        $product = Product::factory()->create(['stock_mode' => 'none']);
        $group = ($this->group)();
        $option = $group->options()->first();
        ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            'target_raw_material_id' => RawMaterial::factory()->create()->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)($product), ['groups' => [['modifier_group_id' => $group->id]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['groups.0.modifier_group_id']);
    });

    it('rejects overrides that break the group selection type', function () {
        $group = ($this->group)(['selection_type' => 'single', 'max_select' => 1]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)(), [
            'groups' => [['modifier_group_id' => $group->id, 'max_select_override' => 2]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['groups.0.max_select_override']);
    });

    it('rejects a maximum override below the minimum override', function () {
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 3]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)(), [
            'groups' => [[
                'modifier_group_id' => $group->id,
                'min_select_override' => 2,
                'max_select_override' => 1,
            ]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['groups.0.max_select_override']);
    });

    it('rejects an effective minimum above the active option count', function () {
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 3], 1);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)(), [
            'groups' => [['modifier_group_id' => $group->id, 'min_select_override' => 2]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['groups.0.min_select_override']);
    });

    it('rejects a group whose REPLACE qty NULL cannot convert from the recipe unit', function () {
        $milliliter = Unit::factory()->create(['code' => 'ML', 'dimension' => 'volume']);
        $gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);

        $freshMilk = RawMaterial::factory()->create(['base_unit_id' => $milliliter->id]);
        $oatSolid = RawMaterial::factory()->create(['base_unit_id' => $gram->id]);

        $variant = ProductVariant::factory()->create(['product_id' => $this->product->id]);
        VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $freshMilk->id,
            'unit_id' => $milliliter->id,
            'net_qty' => '180',
        ]);

        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 2], 1);
        $option = $group->options()->first();
        ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatSolid->id,
            'qty' => null,
            'unit_id' => null,
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->url)(), ['groups' => [['modifier_group_id' => $group->id]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['groups.0.modifier_group_id']);

        UnitConversion::factory()->create([
            'ingredient_id' => $oatSolid->id,
            'from_unit_id' => $milliliter->id,
            'to_unit_id' => $gram->id,
            'multiplier' => 1,
        ]);

        $this->putJson(($this->url)(), ['groups' => [['modifier_group_id' => $group->id]]])
            ->assertOk();
    });

    it('returns 404 for a missing product', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/catalog/products/999999/modifier-groups')->assertNotFound();
        $this->putJson('/api/v1/backoffice/catalog/products/999999/modifier-groups', ['groups' => []])->assertNotFound();
    });
});
