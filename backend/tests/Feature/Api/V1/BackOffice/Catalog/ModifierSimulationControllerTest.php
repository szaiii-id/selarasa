<?php

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->milliliter = Unit::factory()->create(['code' => 'ML', 'dimension' => 'volume']);

    $this->variant = function (string $stockMode = 'recipe'): ProductVariant {
        return ProductVariant::factory()->create([
            'product_id' => Product::factory()->create(['stock_mode' => $stockMode])->id,
            'name' => 'Regular',
            'sku' => 'VAR-'.strtoupper(bin2hex(random_bytes(4))),
        ]);
    };

    $this->material = function (
        Unit $baseUnit,
        string $name,
        string $sku,
        string $yield = '100',
        ?string $wac = '10',
    ): RawMaterial {
        $material = RawMaterial::factory()->create([
            'name' => $name,
            'sku' => $sku,
            'base_unit_id' => $baseUnit->id,
            'yield_percent' => $yield,
        ]);

        if ($wac !== null) {
            OutletIngredient::factory()->create([
                'outlet_id' => $this->outlet->id,
                'raw_material_id' => $material->id,
                'wac_unit_cost' => $wac,
                'needs_cost_baseline' => false,
            ]);
        }

        return $material;
    };

    $this->line = function (
        ProductVariant $variant,
        RawMaterial $material,
        Unit $unit,
        string $netQty,
        int $sortOrder = 0,
    ): VariantRecipe {
        return VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
            'unit_id' => $unit->id,
            'net_qty' => $netQty,
            'sort_order' => $sortOrder,
        ]);
    };

    $this->price = function (ProductVariant $variant, string $price): OutletProductVariant {
        return OutletProductVariant::factory()->create([
            'outlet_id' => $this->outlet->id,
            'product_variant_id' => $variant->id,
            'price' => $price,
        ]);
    };

    $this->group = function (array $attributes = []): ModifierGroup {
        return ModifierGroup::factory()->create($attributes);
    };

    $this->attach = function (
        ProductVariant $variant,
        ModifierGroup $group,
        ?int $minOverride = null,
        ?int $maxOverride = null,
    ): ProductModifierGroup {
        return ProductModifierGroup::factory()->create([
            'product_id' => $variant->product_id,
            'modifier_group_id' => $group->id,
            'min_select_override' => $minOverride,
            'max_select_override' => $maxOverride,
        ]);
    };

    $this->option = function (
        ModifierGroup $group,
        string $name,
        ?string $outletDelta = '0.00',
        bool $seedOutlet = true,
    ): ModifierOption {
        $option = ModifierOption::factory()->create([
            'modifier_group_id' => $group->id,
            'name' => $name,
            'default_price_delta' => $outletDelta ?? '0.00',
        ]);

        if ($seedOutlet) {
            OutletModifierOption::factory()->create([
                'outlet_id' => $this->outlet->id,
                'modifier_option_id' => $option->id,
                'price_delta' => $outletDelta ?? '0.00',
            ]);
        }

        return $option;
    };

    $this->rule = function (ModifierOption $option, array $attributes): ModifierRecipeRule {
        return ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            ...$attributes,
        ]);
    };

    $this->url = '/api/v1/backoffice/catalog/modifier-simulations';
});

// ==========================================
// ACCESS CONTROL
// ==========================================

describe('access control', function () {

    it('lets admin and manager simulate', function (string $role) {
        $variant = ($this->variant)();

        Sanctum::actingAs($this->{$role});

        $this->postJson($this->url, ['variant_id' => $variant->id])
            ->assertOk()
            ->assertJsonPath('data.variant_id', $variant->id);
    })->with(['admin', 'manager']);

    it('denies inventory: the payload carries cost and margin', function () {
        $variant = ($this->variant)();

        Sanctum::actingAs($this->inventory);

        $this->postJson($this->url, ['variant_id' => $variant->id])->assertForbidden();
    });

    it('denies cashier at the back-office gateway', function () {
        $variant = ($this->variant)();

        Sanctum::actingAs($this->cashier);

        $this->postJson($this->url, ['variant_id' => $variant->id])->assertForbidden();
    });
});

// ==========================================
// REQUEST VALIDATION
// ==========================================

describe('request validation', function () {

    it('requires variant_id', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variant_id']);
    });

    it('rejects a variant that does not exist', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, ['variant_id' => 999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variant_id']);
    });

    it('rejects duplicate option ids', function () {
        $group = ($this->group)();
        $option = ($this->option)($group, 'Extra Shot');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => ($this->variant)()->id,
            'selected_option_ids' => [$option->id, $option->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids.1']);
    });

    it('rejects more than 50 selected options', function () {
        $variant = ($this->variant)();
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 50]);
        ($this->attach)($variant, $group);

        $ids = [];

        for ($i = 0; $i < 51; $i++) {
            $ids[] = ($this->option)($group, "Option {$i}")->id;
        }

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => $ids,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids']);
    });

    it('rejects an inactive option', function () {
        $variant = ($this->variant)();
        $group = ($this->group)();
        ($this->attach)($variant, $group);

        $option = ($this->option)($group, 'Disabled');
        $option->update(['is_active' => false]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids']);
    });

    it('rejects an option that was soft deleted', function () {
        $variant = ($this->variant)();
        $group = ($this->group)();
        ($this->attach)($variant, $group);

        $option = ($this->option)($group, 'Deleted');
        $option->delete();

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids.0']);
    });

    it('rejects an option whose group is inactive', function () {
        $variant = ($this->variant)();
        $group = ($this->group)(['is_active' => false]);
        ($this->attach)($variant, $group);

        $option = ($this->option)($group, 'Oat Milk');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids']);
    });

    it('rejects an option whose group is not attached to the product', function () {
        $variant = ($this->variant)();
        $group = ($this->group)();
        $option = ($this->option)($group, 'Oat Milk');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids']);
    });

    it('enforces the product max_select override', function () {
        $variant = ($this->variant)();
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 5]);
        ($this->attach)($variant, $group, null, 1);

        $first = ($this->option)($group, 'First');
        $second = ($this->option)($group, 'Second');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$first->id, $second->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids']);
    });

    it('enforces the product min_select override', function () {
        $variant = ($this->variant)();
        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 5]);
        ($this->attach)($variant, $group, 2, null);

        $option = ($this->option)($group, 'Only One');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids']);
    });

    it('rejects two options from a single-select group', function () {
        $variant = ($this->variant)();
        $group = ($this->group)(['selection_type' => 'single', 'min_select' => 0, 'max_select' => 1]);
        ($this->attach)($variant, $group);

        $first = ($this->option)($group, 'First');
        $second = ($this->option)($group, 'Second');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$first->id, $second->id],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['selected_option_ids']);
    });
});

// ==========================================
// COMPOSITION AND COSTING
// ==========================================

describe('composition and costing', function () {

    it('returns the base recipe and price when no options are selected', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        ($this->line)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '20000.00');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, ['variant_id' => $variant->id])
            ->assertOk()
            ->assertJsonPath('data.selected_options', [])
            ->assertJsonPath('data.unavailable_options', [])
            ->assertJsonPath('data.components.0.raw_material_id', $material->id)
            ->assertJsonPath('data.components.0.net_qty_base', '100.0000')
            ->assertJsonPath('data.components.0.line_hpp', '1000.00')
            ->assertJsonPath('data.summary.cost_status', 'complete')
            ->assertJsonPath('data.summary.margin_status', 'healthy')
            ->assertJsonPath('data.summary.total_hpp', '1000.00')
            ->assertJsonPath('data.summary.base_price', '20000.00')
            ->assertJsonPath('data.summary.price_delta_total', '0.00')
            ->assertJsonPath('data.summary.outlet_price', '20000.00')
            ->assertJsonPath('data.summary.gross_margin', '19000.00')
            ->assertJsonPath('data.summary.food_cost_percent', '5.00');
    });

    it('applies REPLACE after SCALE and prices the combination from outlet deltas', function () {
        $variant = ($this->variant)();
        $freshMilk = ($this->material)($this->milliliter, 'Fresh Milk', 'RM-FRESH', '100', '10');
        $oatMilk = ($this->material)($this->milliliter, 'Oat Milk', 'RM-OAT', '100', '20');
        ($this->line)($variant, $freshMilk, $this->milliliter, '180');
        ($this->price)($variant, '30000.00');

        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 2]);
        ($this->attach)($variant, $group);

        $oatOption = ($this->option)($group, 'Oat Milk', '5000.00');
        ($this->rule)($oatOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        $lessMilkOption = ($this->option)($group, 'Less Milk', '0.00');
        ($this->rule)($lessMilkOption, [
            'action' => 'SCALE',
            'target_raw_material_id' => $freshMilk->id,
            'qty' => '0.5000',
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$oatOption->id, $lessMilkOption->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.selected_options.0.name', 'Oat Milk')
            ->assertJsonPath('data.selected_options.0.price_delta', '5000.00')
            ->assertJsonPath('data.selected_options.1.name', 'Less Milk')
            ->assertJsonPath('data.components.0.raw_material_id', $oatMilk->id)
            ->assertJsonPath('data.components.0.net_qty_base', '90.0000')
            ->assertJsonPath('data.components.0.line_hpp', '1800.00')
            ->assertJsonPath('data.summary.total_hpp', '1800.00')
            ->assertJsonPath('data.summary.base_price', '30000.00')
            ->assertJsonPath('data.summary.price_delta_total', '5000.00')
            ->assertJsonPath('data.summary.outlet_price', '35000.00')
            ->assertJsonPath('data.summary.gross_margin', '33200.00')
            ->assertJsonPath('data.summary.food_cost_percent', '5.14');
    });

    it('accumulates ADD onto a material already in the base recipe', function () {
        $variant = ($this->variant)();
        $sugar = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        ($this->line)($variant, $sugar, $this->gram, '100');
        ($this->price)($variant, '20000.00');

        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 1]);
        ($this->attach)($variant, $group);

        $extraSugar = ($this->option)($group, 'Extra Sugar', '2000.00');
        ($this->rule)($extraSugar, [
            'action' => 'ADD',
            'target_raw_material_id' => $sugar->id,
            'qty' => '50.0000',
            'unit_id' => $this->gram->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$extraSugar->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.components.0.raw_material_id', $sugar->id)
            ->assertJsonPath('data.components.0.net_qty_base', '150.0000')
            ->assertJsonPath('data.components.0.line_hpp', '1500.00')
            ->assertJsonPath('data.summary.total_hpp', '1500.00')
            ->assertJsonPath('data.summary.price_delta_total', '2000.00')
            ->assertJsonPath('data.summary.outlet_price', '22000.00');
    });

    it('reports not applicable for a product that does not track stock', function () {
        $variant = ($this->variant)('none');
        ($this->price)($variant, '5000.00');

        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 1]);
        ($this->attach)($variant, $group);
        $bottle = ($this->option)($group, 'Extra Bottle', '1000.00');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$bottle->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.stock_mode', 'none')
            ->assertJsonPath('data.summary.cost_status', 'not_applicable')
            ->assertJsonPath('data.summary.margin_status', 'not_applicable')
            ->assertJsonPath('data.summary.total_hpp', null)
            ->assertJsonPath('data.summary.outlet_price', '6000.00');
    });

    it('costs a direct-stock product with recipe modifier rules', function () {
        $variant = ($this->variant)('direct');
        $water = ($this->material)($this->milliliter, 'Air', 'RM-WATER', '100', '1');
        ($this->line)($variant, $water, $this->milliliter, '500');
        ($this->price)($variant, '5000.00');

        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 1]);
        ($this->attach)($variant, $group);

        $cup = ($this->material)($this->gram, 'Cup', 'RM-CUP', '100', '100');
        $extraCup = ($this->option)($group, 'Extra Cup', '1000.00');
        ($this->rule)($extraCup, [
            'action' => 'ADD',
            'target_raw_material_id' => $cup->id,
            'qty' => '1.0000',
            'unit_id' => $this->gram->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$extraCup->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.stock_mode', 'direct')
            ->assertJsonPath('data.summary.cost_status', 'complete')
            ->assertJsonPath('data.summary.total_hpp', '600.00');
    });
});

// ==========================================
// COST STATUS EDGE CASES
// ==========================================

describe('cost status edge cases', function () {

    it('reports incomplete with the known subtotal when a modifier material has no WAC', function () {
        $variant = ($this->variant)();
        $sugar = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        $uncosted = ($this->material)($this->gram, 'Topping', 'RM-TOPPING', '100', '0');
        ($this->line)($variant, $sugar, $this->gram, '100');
        ($this->price)($variant, '20000.00');

        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 1]);
        ($this->attach)($variant, $group);

        $topping = ($this->option)($group, 'Extra Topping', '1000.00');
        ($this->rule)($topping, [
            'action' => 'ADD',
            'target_raw_material_id' => $uncosted->id,
            'qty' => '10.0000',
            'unit_id' => $this->gram->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$topping->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.summary.cost_status', 'incomplete')
            ->assertJsonPath('data.summary.margin_status', 'incomplete')
            ->assertJsonPath('data.summary.total_hpp', null)
            ->assertJsonPath('data.summary.known_hpp_subtotal', '1000.00')
            ->assertJsonPath('data.summary.uncosted_materials', [$uncosted->id]);
    });

    it('becomes complete when REMOVE drops the only uncosted material', function () {
        $variant = ($this->variant)();
        $sugar = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        $uncosted = ($this->material)($this->gram, 'Topping', 'RM-TOPPING', '100', '0');
        ($this->line)($variant, $sugar, $this->gram, '100');
        ($this->line)($variant, $uncosted, $this->gram, '10', 1);
        ($this->price)($variant, '20000.00');

        $group = ($this->group)();
        ($this->attach)($variant, $group);

        $remove = ($this->option)($group, 'No Topping', '0.00');
        ($this->rule)($remove, [
            'action' => 'REMOVE',
            'target_raw_material_id' => $uncosted->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$remove->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.summary.cost_status', 'complete')
            ->assertJsonPath('data.summary.total_hpp', '1000.00')
            ->assertJsonPath('data.summary.uncosted_materials', []);
    });

    it('reports complete at zero when the final composition is empty', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        ($this->line)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '10000.00');

        $group = ($this->group)();
        ($this->attach)($variant, $group);

        $remove = ($this->option)($group, 'Remove All', '0.00');
        ($this->rule)($remove, [
            'action' => 'REMOVE',
            'target_raw_material_id' => $material->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$remove->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.components', [])
            ->assertJsonPath('data.summary.cost_status', 'complete')
            ->assertJsonPath('data.summary.total_hpp', '0.00')
            ->assertJsonPath('data.summary.margin_status', 'healthy')
            ->assertJsonPath('data.summary.gross_margin', '10000.00')
            ->assertJsonPath('data.summary.food_cost_percent', '0.00');
    });

    it('reports incomplete when REPLACE introduces an uncosted material', function () {
        $variant = ($this->variant)();
        $freshMilk = ($this->material)($this->milliliter, 'Fresh Milk', 'RM-FRESH', '100', '10');
        $oatMilk = ($this->material)($this->milliliter, 'Oat Milk', 'RM-OAT', '100', '0');
        ($this->line)($variant, $freshMilk, $this->milliliter, '180');
        ($this->price)($variant, '20000.00');

        $group = ($this->group)();
        ($this->attach)($variant, $group);

        $oatOption = ($this->option)($group, 'Oat Milk', '5000.00');
        ($this->rule)($oatOption, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$oatOption->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.components.0.raw_material_id', $oatMilk->id)
            ->assertJsonPath('data.components.0.cost_available', false)
            ->assertJsonPath('data.summary.cost_status', 'incomplete')
            ->assertJsonPath('data.summary.margin_status', 'incomplete')
            ->assertJsonPath('data.summary.total_hpp', null)
            ->assertJsonPath('data.summary.known_hpp_subtotal', '0.00')
            ->assertJsonPath('data.summary.uncosted_materials', [$oatMilk->id]);
    });

    it('reports a negative margin when HPP exceeds the final price', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Premium', 'RM-PREMIUM', '100', '100');
        ($this->line)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '5000.00');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, ['variant_id' => $variant->id])
            ->assertOk()
            ->assertJsonPath('data.summary.cost_status', 'complete')
            ->assertJsonPath('data.summary.margin_status', 'negative')
            ->assertJsonPath('data.summary.total_hpp', '10000.00')
            ->assertJsonPath('data.summary.gross_margin', '-5000.00')
            ->assertJsonPath('data.summary.food_cost_percent', '200.00');
    });

    it('keeps missing_recipe when the variant has no recipe at all', function () {
        $variant = ($this->variant)();
        ($this->price)($variant, '10000.00');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, ['variant_id' => $variant->id])
            ->assertOk()
            ->assertJsonPath('data.summary.cost_status', 'missing_recipe')
            ->assertJsonPath('data.summary.margin_status', 'not_applicable');
    });
});

// ==========================================
// PRICING
// ==========================================

describe('pricing', function () {

    it('reports pricing_missing without falling back when an option has no outlet row', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        ($this->line)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '20000.00');

        $group = ($this->group)();
        ($this->attach)($variant, $group);

        $option = ($this->option)($group, 'No Outlet Row', null, false);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.selected_options.0.price_delta', null)
            ->assertJsonPath('data.summary.cost_status', 'complete')
            ->assertJsonPath('data.summary.total_hpp', '1000.00')
            ->assertJsonPath('data.summary.base_price', '20000.00')
            ->assertJsonPath('data.summary.price_delta_total', null)
            ->assertJsonPath('data.summary.outlet_price', null)
            ->assertJsonPath('data.summary.margin_status', 'pricing_missing');
    });

    it('reports pricing_missing when the variant has no outlet price', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        ($this->line)($variant, $material, $this->gram, '100');

        $group = ($this->group)();
        ($this->attach)($variant, $group);
        $option = ($this->option)($group, 'Extra Shot', '2000.00');

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.summary.base_price', null)
            ->assertJsonPath('data.summary.price_delta_total', '2000.00')
            ->assertJsonPath('data.summary.outlet_price', null)
            ->assertJsonPath('data.summary.margin_status', 'pricing_missing');
    });

    it('flags an unavailable option but still simulates and prices it', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        ($this->line)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '10000.00');

        $group = ($this->group)();
        ($this->attach)($variant, $group);

        $option = ($this->option)($group, 'Sold Out Shot', '2000.00');
        $option->outletSettings()->update([
            'is_available' => false,
            'unavailable_reason' => 'Sold out',
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.unavailable_options.0.id', $option->id)
            ->assertJsonPath('data.unavailable_options.0.reason', 'Sold out')
            ->assertJsonPath('data.selected_options.0.is_available', false)
            ->assertJsonPath('data.summary.price_delta_total', '2000.00')
            ->assertJsonPath('data.summary.outlet_price', '12000.00');
    });
});

// ==========================================
// RULE ENGINE CONFLICTS
// ==========================================

describe('rule engine conflicts', function () {

    it('rejects two options replacing the same target', function () {
        $variant = ($this->variant)();
        $freshMilk = ($this->material)($this->milliliter, 'Fresh Milk', 'RM-FRESH');
        $oatMilk = ($this->material)($this->milliliter, 'Oat Milk', 'RM-OAT');
        $soyMilk = ($this->material)($this->milliliter, 'Soy Milk', 'RM-SOY');
        ($this->line)($variant, $freshMilk, $this->milliliter, '180');

        $group = ($this->group)(['selection_type' => 'multiple', 'min_select' => 0, 'max_select' => 2]);
        ($this->attach)($variant, $group);

        $oat = ($this->option)($group, 'Oat Milk');
        ($this->rule)($oat, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $oatMilk->id,
        ]);

        $soy = ($this->option)($group, 'Soy Milk');
        ($this->rule)($soy, [
            'action' => 'REPLACE',
            'target_raw_material_id' => $freshMilk->id,
            'replacement_raw_material_id' => $soyMilk->id,
        ]);

        Sanctum::actingAs($this->admin);

        $response = $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$oat->id, $soy->id],
        ])->assertUnprocessable();

        expect((string) $response->json('message'))->toContain('Oat Milk')
            ->and((string) $response->json('message'))->toContain('Soy Milk');
    });

    it('rejects a scaled quantity that rounds to zero', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Micro', 'RM-MICRO');
        ($this->line)($variant, $material, $this->gram, '0.001');

        $group = ($this->group)();
        ($this->attach)($variant, $group);

        $option = ($this->option)($group, 'Micro Scale');
        ($this->rule)($option, [
            'action' => 'SCALE',
            'target_raw_material_id' => $material->id,
            'qty' => '0.0001',
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson($this->url, [
            'variant_id' => $variant->id,
            'selected_option_ids' => [$option->id],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '0.0000'));
    });
});

// ==========================================
// THROTTLING
// ==========================================

describe('throttling', function () {

    it('uses the catalog-preview bucket instead of the 60/min api bucket', function () {
        $variant = ($this->variant)();
        Sanctum::actingAs($this->admin);

        RateLimiter::clear('api:'.$this->admin->id);
        RateLimiter::clear('catalog-preview:'.$this->admin->id);

        for ($i = 0; $i < 60; $i++) {
            $this->postJson($this->url, ['variant_id' => $variant->id])->assertOk();
        }

        // The 61st request proves the generic api limiter is not applied.
        $this->postJson($this->url, ['variant_id' => $variant->id])->assertOk();

        for ($i = 0; $i < 59; $i++) {
            $this->postJson($this->url, ['variant_id' => $variant->id])->assertOk();
        }

        $this->postJson($this->url, ['variant_id' => $variant->id])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too Many Attempts.');
    });

    it('puts the recipe preview on the same catalog-preview bucket', function () {
        $route = Route::getRoutes()->getByName('api.v1.backoffice.catalog.variants.recipe.preview');

        expect($route)->not->toBeNull()
            ->and($route->gatherMiddleware())->toContain('throttle:catalog-preview');
    });
});
