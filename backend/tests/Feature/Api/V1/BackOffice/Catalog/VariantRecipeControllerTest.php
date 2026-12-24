<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Models\VariantRecipeRevision;
use App\Support\OutletContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Count the SQL queries executed while the callback runs, optionally only
 * those touching one table.
 */
function variantRecipeQueryCount(Closure $callback, ?string $table = null): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();
    } finally {
        DB::disableQueryLog();
    }

    $queries = collect(DB::getQueryLog())->pluck('query');

    if ($table !== null) {
        $queries = $queries->filter(fn (string $sql): bool => str_contains($sql, "\"{$table}\""));
    }

    return $queries->count();
}

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = User::factory()->create(['role' => Role::Manager->value])->tap(fn ($u) => \App\Models\UserOutlet::factory()->create(['user_id' => $u->id, 'outlet_id' => $this->outlet->id, 'is_primary' => true]));
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value])->tap(fn ($u) => \App\Models\UserOutlet::factory()->create(['user_id' => $u->id, 'outlet_id' => $this->outlet->id, 'is_primary' => true]));
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value])->tap(fn ($u) => \App\Models\UserOutlet::factory()->create(['user_id' => $u->id, 'outlet_id' => $this->outlet->id, 'is_primary' => true]));

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->milliliter = Unit::factory()->create(['code' => 'ML', 'dimension' => 'volume']);

    $this->variant = function (string $stockMode = 'recipe', ?string $sku = null): ProductVariant {
        return ProductVariant::factory()->create([
            'product_id' => Product::factory()->create(['stock_mode' => $stockMode])->id,
            'name' => 'Regular',
            'sku' => $sku ?? 'VAR-'.strtoupper(bin2hex(random_bytes(4))),
        ]);
    };

    $this->material = function (
        Unit $baseUnit,
        string $name,
        string $sku,
        string $yield = '100',
        ?string $wac = '10'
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
            ]);
        }

        return $material;
    };

    $this->line = function (
        ProductVariant $variant,
        RawMaterial $material,
        Unit $unit,
        string $netQty,
        int $sortOrder = 0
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

    $this->recipeUrl = fn (ProductVariant $variant): string => "/api/v1/backoffice/catalog/variants/{$variant->id}/recipe";
});

// ==========================================
// READ
// ==========================================

describe('read recipe', function () {

    it('returns the PRD 8 payload with items and the cost summary', function () {
        $variant = ($this->variant)('recipe', 'AVO-REG');
        $alpukat = ($this->material)($this->gram, 'Alpukat Mentah', 'RM-AVO-01', '75', '30');
        $susu = ($this->material)($this->milliliter, 'Susu UHT', 'RM-MILK-01', '100', '19.6');
        $gula = ($this->material)($this->gram, 'Gula Aren Cair', 'RM-SUGAR-01', '100', '45');

        ($this->line)($variant, $alpukat, $this->gram, '150', 0);
        ($this->line)($variant, $susu, $this->milliliter, '180', 1);
        ($this->line)($variant, $gula, $this->gram, '20', 2);
        ($this->price)($variant, '32000.00');

        Sanctum::actingAs($this->admin);

        $response = $this->getJson(($this->recipeUrl)($variant))
            ->assertOk()
            ->assertJsonPath('data.product_id', $variant->product_id)
            ->assertJsonPath('data.variant_id', $variant->id)
            ->assertJsonPath('data.variant_sku', 'AVO-REG')
            ->assertJsonPath('data.stock_mode', 'recipe')
            ->assertJsonPath('data.recipe_version', 0)
            ->assertJsonPath('data.outlet_code', Outlet::DEFAULT_CODE)
            ->assertJsonCount(3, 'data.items')
            // Summary follows the PRD 6.2 worked example.
            ->assertJsonPath('data.summary.cost_status', 'complete')
            ->assertJsonPath('data.summary.margin_status', 'healthy')
            ->assertJsonPath('data.summary.target_food_cost_percent', '35.00')
            ->assertJsonPath('data.summary.total_hpp', '10428.00')
            ->assertJsonPath('data.summary.known_hpp_subtotal', '10428.00')
            ->assertJsonPath('data.summary.uncosted_materials', [])
            ->assertJsonPath('data.summary.outlet_price', '32000.00')
            ->assertJsonPath('data.summary.gross_margin', '21572.00')
            ->assertJsonPath('data.summary.food_cost_percent', '32.59');

        $first = $response->json('data.items.0');

        expect($first['raw_material_id'])->toBe($alpukat->id)
            ->and($first['raw_material_name'])->toBe('Alpukat Mentah')
            ->and($first['raw_material_sku'])->toBe('RM-AVO-01')
            ->and($first['input_unit_id'])->toBe($this->gram->id)
            ->and($first['input_unit_code'])->toBe('G')
            ->and($first['net_qty'])->toBe('150.0000')
            ->and($first['base_unit_code'])->toBe('G')
            ->and($first['net_qty_base'])->toBe('150.0000')
            ->and($first['yield_percent'])->toBe('75.00')
            ->and($first['gross_qty_base'])->toBe('200.0000')
            ->and($first['conversion_path'])->toBe('1 G = 1 G')
            ->and($first['cost_available'])->toBeTrue()
            ->and($first['wac_unit_cost'])->toBe('30.0000')
            ->and($first['line_hpp'])->toBe('6000.0000');
    });

    it('orders items by sort_order, not by raw material id', function () {
        $variant = ($this->variant)();
        $first = ($this->material)($this->gram, 'First', 'RM-1');
        $second = ($this->material)($this->gram, 'Second', 'RM-2');

        // The later material id is stored first.
        ($this->line)($variant, $second, $this->gram, '10', 0);
        ($this->line)($variant, $first, $this->gram, '20', 1);

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->recipeUrl)($variant))
            ->assertOk()
            ->assertJsonPath('data.items.0.raw_material_id', $second->id)
            ->assertJsonPath('data.items.1.raw_material_id', $first->id);
    });

    it('reports an empty recipe instead of failing', function () {
        $variant = ($this->variant)('recipe');

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->recipeUrl)($variant))
            ->assertOk()
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.summary.cost_status', 'missing_recipe')
            ->assertJsonPath('data.summary.margin_status', 'not_applicable')
            ->assertJsonPath('data.summary.total_hpp', null)
            ->assertJsonPath('data.summary.known_hpp_subtotal', '0.00');
    });

    it('hides every financial field from inventory', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Alpukat Mentah', 'RM-AVO-01', '100', '30');
        ($this->line)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '32000.00');

        Sanctum::actingAs($this->inventory);

        $response = $this->getJson(($this->recipeUrl)($variant))
            ->assertOk()
            ->assertJsonPath('data.variant_id', $variant->id)
            ->assertJsonPath('data.items.0.net_qty', '100.0000')
            ->assertJsonPath('data.items.0.gross_qty_base', '100.0000')
            ->assertJsonPath('data.items.0.yield_percent', '100.00');

        foreach ([
            'data.outlet_code',
            'data.items.0.wac_unit_cost',
            'data.items.0.line_hpp',
            'data.summary',
            'data.summary.cost_status',
            'data.summary.margin_status',
            'data.summary.total_hpp',
            'data.summary.known_hpp_subtotal',
            'data.summary.outlet_price',
            'data.summary.gross_margin',
            'data.summary.food_cost_percent',
        ] as $path) {
            $response->assertJsonMissingPath($path);
        }
    });

    it('keeps two outlets isolated when the active outlet switches', function () {
        $outletB = Outlet::factory()->create(['code' => 'OUTLET-02']);

        $material = RawMaterial::factory()->create([
            'base_unit_id' => $this->gram->id,
            'yield_percent' => '100',
        ]);

        OutletIngredient::factory()->create([
            'outlet_id' => $this->outlet->id,
            'raw_material_id' => $material->id,
            'wac_unit_cost' => '10',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $outletB->id,
            'raw_material_id' => $material->id,
            'wac_unit_cost' => '25',
        ]);

        $variant = ($this->variant)();
        ($this->line)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '50000.00');
        OutletProductVariant::factory()->create([
            'outlet_id' => $outletB->id,
            'product_variant_id' => $variant->id,
            'price' => '60000.00',
        ]);
        OutletCatalogSetting::query()->updateOrCreate(
            ['outlet_id' => $outletB->id],
            ['target_food_cost_percent' => '20.00']
        );

        Sanctum::actingAs($this->admin);

        $this->getJson(($this->recipeUrl)($variant))
            ->assertOk()
            ->assertJsonPath('data.outlet_code', Outlet::DEFAULT_CODE)
            ->assertJsonPath('data.summary.total_hpp', '1000.00')
            ->assertJsonPath('data.summary.outlet_price', '50000.00')
            ->assertJsonPath('data.summary.target_food_cost_percent', '35.00');

        config()->set('outlet.default_code', $outletB->code);
        // Mirror what Octane does between requests: drop request-scoped
        // bindings and the controller instances cached on the route objects.
        app()->forgetScopedInstances();
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        $this->getJson(($this->recipeUrl)($variant))
            ->assertOk()
            ->assertJsonPath('data.outlet_code', 'OUTLET-02')
            ->assertJsonPath('data.summary.total_hpp', '2500.00')
            ->assertJsonPath('data.summary.outlet_price', '60000.00')
            ->assertJsonPath('data.summary.target_food_cost_percent', '20.00');
    });
});

// ==========================================
// PREVIEW
// ==========================================

describe('preview recipe', function () {

    it('computes a draft without saving it', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');
        ($this->price)($variant, '10000.00');

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($variant).'/preview', [
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '50']],
        ])
            ->assertOk()
            ->assertJsonPath('data.items.0.gross_qty_base', '50.0000')
            ->assertJsonPath('data.summary.total_hpp', '500.00')
            ->assertJsonPath('data.summary.margin_status', 'healthy');

        expect(VariantRecipe::query()->count())->toBe(0)
            ->and($variant->fresh()->recipe_version)->toBe(0);
    });

    it('reports an incomplete cost instead of failing when the outlet has no WAC', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'No Cost', 'RM-NOCOST', '100', null);

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($variant).'/preview', [
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10']],
        ])
            ->assertOk()
            ->assertJsonPath('data.summary.cost_status', 'incomplete')
            ->assertJsonPath('data.summary.margin_status', 'incomplete')
            ->assertJsonPath('data.summary.total_hpp', null)
            ->assertJsonPath('data.summary.uncosted_materials', [$material->id]);
    });

    it('reports pricing_missing when the variant has no price at the active outlet', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR', '100', '10');

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($variant).'/preview', [
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10']],
        ])
            ->assertOk()
            ->assertJsonPath('data.summary.cost_status', 'complete')
            ->assertJsonPath('data.summary.outlet_price', null)
            ->assertJsonPath('data.summary.margin_status', 'pricing_missing');
    });

    it('applies the same item validation as save', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR');

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($variant).'/preview', [
            'items' => [
                ['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10'],
                ['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '20'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.1.raw_material_id']);
    });
});

// ==========================================
// SAVE
// ==========================================

describe('save recipe', function () {

    it('creates the recipe, bumps the version and writes a rupiah-free revision', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Alpukat', 'RM-AVO', '75', '30');
        ($this->price)($variant, '32000.00');

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'reason' => 'Setup resep awal',
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '150']],
        ])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('data.recipe_version', 1)
            ->assertJsonPath('data.items.0.net_qty', '150.0000')
            ->assertJsonPath('data.items.0.gross_qty_base', '200.0000')
            ->assertJsonPath('data.summary.total_hpp', '6000.00');

        expect(VariantRecipe::query()->where('product_variant_id', $variant->id)->count())->toBe(1)
            ->and($variant->fresh()->recipe_version)->toBe(1);

        $revision = VariantRecipeRevision::query()->where('product_variant_id', $variant->id)->sole();

        expect($revision->version)->toBe(1)
            ->and($revision->change_type)->toBe('create')
            ->and($revision->reason)->toBe('Setup resep awal')
            ->and($revision->changed_by)->toBe($this->admin->id)
            ->and($revision->source_variant_id)->toBeNull()
            ->and($revision->source_version)->toBeNull();

        $snapshot = $revision->items_snapshot;

        expect($snapshot)->toHaveCount(1)
            ->and($snapshot[0]['raw_material_id'])->toBe($material->id)
            ->and($snapshot[0]['unit_id'])->toBe($this->gram->id)
            ->and($snapshot[0]['net_qty'])->toBe('150.0000')
            ->and($snapshot[0]['yield_percent'])->toBe('75')
            ->and($snapshot[0]['gross_qty_base'])->toBe('200.0000');

        // The snapshot must never carry rupiah values: it is read across outlets.
        foreach (['wac_unit_cost', 'line_hpp', 'total_hpp', 'price', 'hpp'] as $key) {
            expect(array_key_exists($key, $snapshot[0]))->toBeFalse();
        }
    });

    it('replaces all lines and records an update revision on a real change', function () {
        $variant = ($this->variant)();
        $first = ($this->material)($this->gram, 'First', 'RM-1');
        $second = ($this->material)($this->gram, 'Second', 'RM-2');
        ($this->line)($variant, $first, $this->gram, '10');
        $variant->update(['recipe_version' => 1]);

        Sanctum::actingAs($this->manager);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 1,
            'items' => [['raw_material_id' => $second->id, 'unit_id' => $this->gram->id, 'net_qty' => '20']],
        ])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('data.recipe_version', 2)
            ->assertJsonPath('data.items.0.raw_material_id', $second->id);

        expect(VariantRecipe::query()->where('product_variant_id', $variant->id)->pluck('raw_material_id')->all())
            ->toBe([$second->id]);

        $revision = VariantRecipeRevision::query()->where('product_variant_id', $variant->id)->sole();

        expect($revision->version)->toBe(2)
            ->and($revision->change_type)->toBe('update')
            ->and($revision->changed_by)->toBe($this->manager->id);
    });

    it('treats an identical set as a no-op, ignoring order and sort_order', function () {
        $variant = ($this->variant)();
        $first = ($this->material)($this->gram, 'First', 'RM-1');
        $second = ($this->material)($this->gram, 'Second', 'RM-2');

        Sanctum::actingAs($this->admin);

        $save = fn (array $items) => $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => $variant->fresh()->recipe_version,
            'items' => $items,
        ]);

        $save([
            ['raw_material_id' => $first->id, 'unit_id' => $this->gram->id, 'net_qty' => '10', 'sort_order' => 0],
            ['raw_material_id' => $second->id, 'unit_id' => $this->gram->id, 'net_qty' => '20', 'sort_order' => 1],
        ])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('data.recipe_version', 1);

        // Same triples, reversed order and different sort_order: still a no-op.
        $save([
            ['raw_material_id' => $second->id, 'unit_id' => $this->gram->id, 'net_qty' => '20.0000', 'sort_order' => 7],
            ['raw_material_id' => $first->id, 'unit_id' => $this->gram->id, 'net_qty' => '10.0000', 'sort_order' => 3],
        ])
            ->assertOk()
            ->assertJsonPath('changed', false)
            ->assertJsonPath('data.recipe_version', 1);

        expect($variant->fresh()->recipe_version)->toBe(1)
            ->and(VariantRecipeRevision::query()->where('product_variant_id', $variant->id)->count())->toBe(1);
    });

    it('rejects a stale expected_version with 409', function () {
        $variant = ($this->variant)();
        $variant->update(['recipe_version' => 3]);
        $material = ($this->material)($this->gram, 'First', 'RM-1');

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 2,
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10']],
        ])->assertStatus(409);

        expect(VariantRecipe::query()->count())->toBe(0)
            ->and($variant->fresh()->recipe_version)->toBe(3);
    });

    it('requires expected_version', function () {
        $variant = ($this->variant)();

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), ['items' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_version']);
    });

    it('rejects a raw material that appears twice in the payload', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'First', 'RM-1');

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'items' => [
                ['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10'],
                ['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '20'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.1.raw_material_id']);
    });

    it('rejects more than 100 lines', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'First', 'RM-1');

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'items' => array_fill(0, 101, [
                'raw_material_id' => $material->id,
                'unit_id' => $this->gram->id,
                'net_qty' => '10',
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);
    });

    it('rejects an invalid net_qty', function (string $netQty) {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'First', 'RM-1');

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => $netQty]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.net_qty']);
    })->with(['1e2', '-5', '1.00005', '0', '0.0000', 'abc', '']);

    it('enforces the stock mode line rules', function () {
        $material = ($this->material)($this->gram, 'First', 'RM-1');
        $item = ['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10'];

        Sanctum::actingAs($this->admin);

        $none = ($this->variant)('none');
        $this->putJson(($this->recipeUrl)($none), ['expected_version' => 0, 'items' => [$item]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $direct = ($this->variant)('direct');
        $second = ($this->material)($this->gram, 'Second', 'RM-2');
        $this->putJson(($this->recipeUrl)($direct), [
            'expected_version' => 0,
            'items' => [$item, ['raw_material_id' => $second->id, 'unit_id' => $this->gram->id, 'net_qty' => '5']],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $recipe = ($this->variant)('recipe');
        $this->putJson(($this->recipeUrl)($recipe), ['expected_version' => 0, 'items' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);
    });

    it('accepts exactly one line for a direct-stock product', function () {
        $variant = ($this->variant)('direct');
        $material = ($this->material)($this->gram, 'First', 'RM-1');

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '2']],
        ])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('data.stock_mode', 'direct');
    });

    it('rejects an inactive or soft-deleted raw material', function () {
        $variant = ($this->variant)();
        $inactive = ($this->material)($this->gram, 'Inactive', 'RM-OFF');
        $inactive->update(['is_active' => false]);
        $deleted = ($this->material)($this->gram, 'Deleted', 'RM-DEL');
        $deleted->delete();

        Sanctum::actingAs($this->admin);

        foreach ([$inactive, $deleted] as $index => $material) {
            $this->putJson(($this->recipeUrl)($variant), [
                'expected_version' => 0,
                'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10']],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.raw_material_id']);
        }
    });

    it('rejects a line whose unit cannot be converted to the material base unit', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'First', 'RM-1');

        Sanctum::actingAs($this->admin);

        // G is mass; the count unit has no conversion path to it.
        $count = Unit::factory()->create(['code' => 'PCS', 'dimension' => 'count']);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $count->id, 'net_qty' => '10']],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.unit_id']);
    });

    it('rejects a material without a base unit', function () {
        $variant = ($this->variant)();
        $material = RawMaterial::factory()->create(['base_unit_id' => null]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10']],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.unit_id']);
    });

    it('rejects a line whose gross quantity rounds to zero', function () {
        $variant = ($this->variant)();
        $kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
        $material = ($this->material)($kilogram, 'First', 'RM-1');

        // 1 G = 0.001 KG, so 0.05 G of material is 0.00005 KG: below 0.0001.
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->gram->id,
            'to_unit_id' => $kilogram->id,
            'multiplier' => '0.001',
        ]);

        Sanctum::actingAs($this->admin);

        $this->putJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'items' => [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '0.05']],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.net_qty']);
    });
});

// ==========================================
// CLEAR
// ==========================================

describe('clear recipe', function () {

    it('empties the recipe, bumps the version and records a clear revision', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'First', 'RM-1');
        ($this->line)($variant, $material, $this->gram, '10');

        Sanctum::actingAs($this->admin);

        $this->deleteJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'reason' => 'Ganti komposisi',
        ])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('data.recipe_version', 1)
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.summary.cost_status', 'missing_recipe');

        expect(VariantRecipe::query()->count())->toBe(0);

        $revision = VariantRecipeRevision::query()->sole();

        expect($revision->change_type)->toBe('clear')
            ->and($revision->reason)->toBe('Ganti komposisi')
            ->and($revision->items_snapshot)->toBe([]);
    });

    it('requires a reason and an expected_version', function () {
        $variant = ($this->variant)();

        Sanctum::actingAs($this->admin);

        $this->deleteJson(($this->recipeUrl)($variant), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_version', 'reason']);
    });

    it('rejects a stale expected_version with 409', function () {
        $variant = ($this->variant)();
        $variant->update(['recipe_version' => 2]);

        Sanctum::actingAs($this->admin);

        $this->deleteJson(($this->recipeUrl)($variant), [
            'expected_version' => 1,
            'reason' => 'Clear',
        ])->assertStatus(409);
    });

    it('reports no change when the recipe is already empty', function () {
        $variant = ($this->variant)();

        Sanctum::actingAs($this->admin);

        $this->deleteJson(($this->recipeUrl)($variant), [
            'expected_version' => 0,
            'reason' => 'Clear',
        ])
            ->assertOk()
            ->assertJsonPath('changed', false);

        expect($variant->fresh()->recipe_version)->toBe(0)
            ->and(VariantRecipeRevision::query()->count())->toBe(0);
    });
});

// ==========================================
// COPY
// ==========================================

describe('copy recipe', function () {

    it('copies the source lines and records the source variant and version', function () {
        $source = ($this->variant)('recipe');
        $target = ($this->variant)('recipe');
        $first = ($this->material)($this->gram, 'First', 'RM-1');
        $second = ($this->material)($this->gram, 'Second', 'RM-2');
        ($this->line)($source, $first, $this->gram, '10', 0);
        ($this->line)($source, $second, $this->gram, '20', 1);
        $source->update(['recipe_version' => 4]);

        Sanctum::actingAs($this->manager);

        $this->postJson(($this->recipeUrl)($target).'/copy', [
            'source_variant_id' => $source->id,
            'expected_version' => 0,
            'reason' => 'Copy dari Regular',
        ])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('data.recipe_version', 1)
            ->assertJsonCount(2, 'data.items');

        expect(VariantRecipe::query()->where('product_variant_id', $target->id)->pluck('raw_material_id')->sort()->values()->all())
            ->toBe([$first->id, $second->id]);

        $revision = VariantRecipeRevision::query()->where('product_variant_id', $target->id)->sole();

        expect($revision->change_type)->toBe('copy')
            ->and($revision->source_variant_id)->toBe($source->id)
            ->and($revision->source_version)->toBe(4)
            ->and($revision->reason)->toBe('Copy dari Regular');
    });

    it('rejects copying a variant onto itself', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'First', 'RM-1');
        ($this->line)($variant, $material, $this->gram, '10');

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($variant).'/copy', [
            'source_variant_id' => $variant->id,
            'expected_version' => 0,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_variant_id']);
    });

    it('rejects an empty source for a stock-tracked product', function () {
        $source = ($this->variant)('recipe');
        $target = ($this->variant)('recipe');

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($target).'/copy', [
            'source_variant_id' => $source->id,
            'expected_version' => 0,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_variant_id']);
    });

    it('rejects an incompatible target stock mode', function () {
        $source = ($this->variant)('recipe');
        $first = ($this->material)($this->gram, 'First', 'RM-1');
        $second = ($this->material)($this->gram, 'Second', 'RM-2');
        ($this->line)($source, $first, $this->gram, '10');
        ($this->line)($source, $second, $this->gram, '20');

        Sanctum::actingAs($this->admin);

        // none: can never receive a recipe.
        $none = ($this->variant)('none');
        $this->postJson(($this->recipeUrl)($none).'/copy', [
            'source_variant_id' => $source->id,
            'expected_version' => 0,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_variant_id']);

        // direct: exactly one line is required, the source has two.
        $direct = ($this->variant)('direct');
        $this->postJson(($this->recipeUrl)($direct).'/copy', [
            'source_variant_id' => $source->id,
            'expected_version' => 0,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_variant_id']);
    });

    it('allows a one-line direct source into a recipe target', function () {
        $source = ($this->variant)('direct');
        $target = ($this->variant)('recipe');
        $material = ($this->material)($this->gram, 'First', 'RM-1');
        ($this->line)($source, $material, $this->gram, '2');

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($target).'/copy', [
            'source_variant_id' => $source->id,
            'expected_version' => 0,
        ])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonCount(1, 'data.items');
    });

    it('rejects a stale expected_version with 409', function () {
        $source = ($this->variant)('recipe');
        $target = ($this->variant)('recipe');
        $material = ($this->material)($this->gram, 'First', 'RM-1');
        ($this->line)($source, $material, $this->gram, '10');
        $target->update(['recipe_version' => 2]);

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($target).'/copy', [
            'source_variant_id' => $source->id,
            'expected_version' => 1,
        ])->assertStatus(409);
    });
});

// ==========================================
// RBAC
// ==========================================

describe('recipe role matrix', function () {
    it('forbids cashier from every recipe endpoint', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR');
        ($this->line)($variant, $material, $this->gram, '10');

        Sanctum::actingAs($this->cashier);

        $url = ($this->recipeUrl)($variant);
        $item = [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10']];

        $this->getJson($url)->assertForbidden();
        $this->postJson("{$url}/preview", ['items' => $item])->assertForbidden();
        $this->putJson($url, ['expected_version' => 0, 'items' => $item])->assertForbidden();
        $this->deleteJson($url, ['expected_version' => 0, 'reason' => 'x'])->assertForbidden();
        $this->postJson("{$url}/copy", [
            'source_variant_id' => ($this->variant)()->id,
            'expected_version' => 0,
        ])->assertForbidden();
    });

    it('lets inventory read but never write', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'Gula', 'RM-SUGAR');
        ($this->line)($variant, $material, $this->gram, '10');

        Sanctum::actingAs($this->inventory);

        $url = ($this->recipeUrl)($variant);
        $item = [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10']];

        $this->getJson($url)->assertOk();
        $this->postJson("{$url}/preview", ['items' => $item])->assertForbidden();
        $this->putJson($url, ['expected_version' => 0, 'items' => $item])->assertForbidden();
        $this->deleteJson($url, ['expected_version' => 0, 'reason' => 'x'])->assertForbidden();
        $this->postJson("{$url}/copy", [
            'source_variant_id' => ($this->variant)()->id,
            'expected_version' => 0,
        ])->assertForbidden();
    });

    it('lets admin and manager read the recipe', function (string $role) {
        $variant = ($this->variant)();

        Sanctum::actingAs($this->{$role});

        $this->getJson(($this->recipeUrl)($variant))->assertOk();
    })->with(['admin', 'manager']);

    it('answers 404 for a variant that does not exist', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/catalog/variants/999999/recipe')->assertNotFound();
    });
});

// ==========================================
// SOFT-DELETED PRODUCT
// ==========================================

describe('variant whose product is soft deleted', function () {

    it('answers 404 instead of failing on show, preview and save', function () {
        $variant = ($this->variant)();
        $material = ($this->material)($this->gram, 'First', 'RM-1');
        ($this->line)($variant, $material, $this->gram, '10');
        $variant->product->delete();

        Sanctum::actingAs($this->admin);

        $item = [['raw_material_id' => $material->id, 'unit_id' => $this->gram->id, 'net_qty' => '10']];

        $this->getJson(($this->recipeUrl)($variant))->assertNotFound();
        $this->postJson(($this->recipeUrl)($variant).'/preview', ['items' => $item])->assertNotFound();
        $this->putJson(($this->recipeUrl)($variant), ['expected_version' => 0, 'items' => $item])->assertNotFound();
    });

    it('rejects a copy source whose product is soft deleted', function () {
        $source = ($this->variant)();
        $target = ($this->variant)();
        $material = ($this->material)($this->gram, 'First', 'RM-1');
        ($this->line)($source, $material, $this->gram, '10');
        $source->product->delete();

        Sanctum::actingAs($this->admin);

        $this->postJson(($this->recipeUrl)($target).'/copy', [
            'source_variant_id' => $source->id,
            'expected_version' => 0,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_variant_id']);
    });
});

// ==========================================
// QUERY EFFICIENCY
// ==========================================

describe('recipe query efficiency', function () {

    beforeEach(function () {
        $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);

        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => '1000',
        ]);
    });

    it('keeps the detail query count constant as recipe lines grow', function () {
        // Resolve the request-scoped outlet once so both measurements share
        // the same baseline (it is cached for the rest of the scope).
        app(OutletContext::class)->id();

        $build = function (int $lineCount): ProductVariant {
            $variant = ($this->variant)();

            foreach (range(1, $lineCount) as $index) {
                $material = ($this->material)($this->gram, "Material {$lineCount}-{$index}", "RM-Q-{$lineCount}-{$index}");
                ($this->line)($variant, $material, $this->kilogram, '1', $index);
            }

            return $variant;
        };

        Sanctum::actingAs($this->admin);

        $oneLine = $build(1);
        $oneLineQueries = variantRecipeQueryCount(
            fn () => $this->getJson(($this->recipeUrl)($oneLine))->assertOk()
        );

        $tenLines = $build(10);
        $tenLineQueries = variantRecipeQueryCount(
            fn () => $this->getJson(($this->recipeUrl)($tenLines))->assertOk()
        );

        expect($tenLineQueries)->toBe($oneLineQueries);
    });

    it('keeps the preview query count constant as recipe lines grow', function () {
        app(OutletContext::class)->id();

        $build = function (int $lineCount): array {
            $items = [];

            foreach (range(1, $lineCount) as $index) {
                $material = ($this->material)($this->gram, "Material {$lineCount}-{$index}", "RM-P-{$lineCount}-{$index}");
                $items[] = ['raw_material_id' => $material->id, 'unit_id' => $this->kilogram->id, 'net_qty' => '1'];
            }

            return $items;
        };

        $variant = ($this->variant)();
        $oneLine = $build(1);
        $tenLines = $build(10);

        Sanctum::actingAs($this->admin);

        // Full equality is impossible here: the exists validation rules query
        // once per item. What must not grow is the conversion graph lookups.
        $oneLineQueries = variantRecipeQueryCount(
            fn () => $this->postJson(($this->recipeUrl)($variant).'/preview', ['items' => $oneLine])->assertOk(),
            'unit_conversions',
        );

        $tenLineQueries = variantRecipeQueryCount(
            fn () => $this->postJson(($this->recipeUrl)($variant).'/preview', ['items' => $tenLines])->assertOk(),
            'unit_conversions',
        );

        expect($tenLineQueries)->toBe($oneLineQueries);
    });
});
