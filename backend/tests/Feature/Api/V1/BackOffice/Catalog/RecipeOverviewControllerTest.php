<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Support\OutletContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/**
 * Count the SQL queries executed while the callback runs.
 */
function recipeOverviewQueryCount(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();
    } finally {
        DB::disableQueryLog();
    }

    return count(DB::getQueryLog());
}

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->admin = User::factory()->create(['role' => Role::Admin->value]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value]));

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);

    UnitConversion::factory()->create([
        'ingredient_id' => null,
        'from_unit_id' => $this->kilogram->id,
        'to_unit_id' => $this->gram->id,
        'multiplier' => '1000',
    ]);

    $this->url = '/api/v1/backoffice/catalog/recipes';

    $this->variant = function (array $product = [], array $variant = []): ProductVariant {
        return ProductVariant::factory()->create([
            'product_id' => Product::factory()->create([
                'stock_mode' => 'recipe',
                ...$product,
            ])->id,
            ...$variant,
        ]);
    };

    $this->material = function (
        string $name = 'Material',
        ?string $sku = null,
        ?string $wac = '10',
        string $yield = '100'
    ): RawMaterial {
        $material = RawMaterial::factory()->create([
            'name' => $name,
            'sku' => $sku ?? 'RM-'.strtoupper(bin2hex(random_bytes(4))),
            'base_unit_id' => $this->gram->id,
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
        string $netQty,
        ?Unit $unit = null,
        int $sortOrder = 0
    ): VariantRecipe {
        return VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
            'unit_id' => ($unit ?? $this->gram)->id,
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
});

// ==========================================
// ACCESS
// ==========================================

describe('overview access', function () {

    it('lets back-office roles read the overview', function (string $role) {
        ($this->variant)();

        Sanctum::actingAs($this->{$role});

        $this->getJson($this->url)->assertOk();
    })->with(['admin', 'manager', 'inventory']);

    it('forbids cashier', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson($this->url)->assertForbidden();
    });

    it('forbids inventory from sending a financial filter', function (string $filter) {
        Sanctum::actingAs($this->inventory);

        $this->getJson($this->url."?{$filter}=complete")->assertForbidden();
    })->with(['cost_status', 'margin_status']);

    it('lets admin and manager use the financial filters', function (string $role) {
        Sanctum::actingAs($this->{$role});

        $this->getJson($this->url.'?cost_status=missing_recipe')->assertOk();
        $this->getJson($this->url.'?margin_status=not_applicable')->assertOk();
    })->with(['admin', 'manager']);
});

// ==========================================
// PAYLOAD
// ==========================================

describe('overview payload', function () {

    it('returns identity, version, has_recipe and the cost summary', function () {
        $category = ProductCategory::factory()->create(['name' => 'Minuman']);

        $variant = ($this->variant)(
            ['name' => 'Es Alpukat', 'sku' => 'PRD-AVO', 'category_id' => $category->id],
            ['name' => 'Regular', 'sku' => 'AVO-REG', 'recipe_version' => 2],
        );

        $material = ($this->material)('Alpukat Mentah', 'RM-AVO-01', '30', '75');
        ($this->line)($variant, $material, '150');
        ($this->price)($variant, '32000.00');

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $variant->product_id)
            ->assertJsonPath('data.0.product_name', 'Es Alpukat')
            ->assertJsonPath('data.0.product_sku', 'PRD-AVO')
            ->assertJsonPath('data.0.category_id', $category->id)
            ->assertJsonPath('data.0.category_name', 'Minuman')
            ->assertJsonPath('data.0.variant_id', $variant->id)
            ->assertJsonPath('data.0.variant_sku', 'AVO-REG')
            ->assertJsonPath('data.0.variant_name', 'Regular')
            ->assertJsonPath('data.0.stock_mode', 'recipe')
            ->assertJsonPath('data.0.recipe_version', 2)
            ->assertJsonPath('data.0.has_recipe', true)
            ->assertJsonPath('data.0.summary.cost_status', 'complete')
            ->assertJsonPath('data.0.summary.margin_status', 'healthy')
            ->assertJsonPath('data.0.summary.target_food_cost_percent', '35.00')
            ->assertJsonPath('data.0.summary.total_hpp', '6000.00')
            ->assertJsonPath('data.0.summary.known_hpp_subtotal', '6000.00')
            ->assertJsonPath('data.0.summary.outlet_price', '32000.00')
            ->assertJsonPath('data.0.summary.gross_margin', '26000.00')
            ->assertJsonPath('data.0.summary.food_cost_percent', '18.75')
            ->assertJsonPath('data.0.items.0.net_qty', '150.0000')
            ->assertJsonPath('data.0.items.0.gross_qty_base', '200.0000')
            ->assertJsonPath('data.0.items.0.wac_unit_cost', '30.0000')
            ->assertJsonPath('data.0.items.0.line_hpp', '6000.0000');
    });

    it('reports a variant without recipe lines', function () {
        $variant = ($this->variant)();

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.0.variant_id', $variant->id)
            ->assertJsonPath('data.0.has_recipe', false)
            ->assertJsonPath('data.0.items', [])
            ->assertJsonPath('data.0.summary.cost_status', 'missing_recipe')
            ->assertJsonPath('data.0.summary.margin_status', 'not_applicable');
    });

    it('reads the target food cost of the active outlet', function () {
        OutletCatalogSetting::query()->updateOrCreate(
            ['outlet_id' => $this->outlet->id],
            ['target_food_cost_percent' => '20.00'],
        );

        $variant = ($this->variant)();
        $material = ($this->material)('Gula', 'RM-SUGAR', '10');
        ($this->line)($variant, $material, '400');
        ($this->price)($variant, '10000.00');

        Sanctum::actingAs($this->admin);

        // HPP 4000 / price 10000 = 40 percent, above the 20 percent target.
        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.0.summary.target_food_cost_percent', '20.00')
            ->assertJsonPath('data.0.summary.food_cost_percent', '40.00')
            ->assertJsonPath('data.0.summary.margin_status', 'warning');
    });

    it('hides every financial field from inventory', function () {
        $variant = ($this->variant)();
        $material = ($this->material)('Alpukat Mentah', 'RM-AVO-01', '30');
        ($this->line)($variant, $material, '100');
        ($this->price)($variant, '32000.00');

        Sanctum::actingAs($this->inventory);

        $response = $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.0.variant_id', $variant->id)
            ->assertJsonPath('data.0.has_recipe', true)
            ->assertJsonPath('data.0.items.0.net_qty', '100.0000')
            ->assertJsonPath('data.0.items.0.gross_qty_base', '100.0000');

        foreach ([
            'data.0.summary',
            'data.0.summary.cost_status',
            'data.0.summary.margin_status',
            'data.0.summary.total_hpp',
            'data.0.summary.known_hpp_subtotal',
            'data.0.summary.outlet_price',
            'data.0.summary.gross_margin',
            'data.0.summary.food_cost_percent',
            'data.0.price',
            'data.0.items.0.wac_unit_cost',
            'data.0.items.0.line_hpp',
            'data.0.items.0.cost_available',
        ] as $path) {
            $response->assertJsonMissingPath($path);
        }
    });
});

// ==========================================
// FILTERS
// ==========================================

describe('overview filters', function () {

    it('searches by product or variant name and sku', function () {
        $alpukat = ($this->variant)(
            ['name' => 'Es Alpukat', 'sku' => 'PRD-AVO'],
            ['name' => 'Regular', 'sku' => 'AVO-REG'],
        );
        $teh = ($this->variant)(
            ['name' => 'Es Teh', 'sku' => 'PRD-TEH'],
            ['name' => 'Jumbo', 'sku' => 'TEH-JMB'],
        );

        Sanctum::actingAs($this->admin);

        foreach (['Alpukat', 'PRD-AVO', 'Regular', 'AVO-REG'] as $search) {
            $this->getJson($this->url.'?search='.urlencode($search))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.variant_id', $alpukat->id);
        }

        $this->getJson($this->url.'?search=Jumbo')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $teh->id);
    });

    it('filters by category', function () {
        $food = ProductCategory::factory()->create();
        $drink = ProductCategory::factory()->create();

        $foodVariant = ($this->variant)(['category_id' => $food->id]);
        ($this->variant)(['category_id' => $drink->id]);

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url."?category_id={$food->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $foodVariant->id);
    });

    it('filters by stock mode', function (string $mode) {
        $recipe = ($this->variant)(['stock_mode' => 'recipe']);
        $direct = ($this->variant)(['stock_mode' => 'direct']);
        $none = ($this->variant)(['stock_mode' => 'none']);

        $expected = ['recipe' => $recipe, 'direct' => $direct, 'none' => $none][$mode];

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url."?stock_mode={$mode}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $expected->id);
    })->with(['recipe', 'direct', 'none']);

    it('filters by active state of the variant', function () {
        $active = ($this->variant)([], ['is_active' => true]);
        $inactive = ($this->variant)([], ['is_active' => false]);

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url.'?is_active=true')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $active->id);

        $this->getJson($this->url.'?is_active=false')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $inactive->id);
    });

    it('filters by has_recipe', function () {
        $withRecipe = ($this->variant)();
        $material = ($this->material)();
        ($this->line)($withRecipe, $material, '10');
        ($this->variant)();

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url.'?has_recipe=true')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $withRecipe->id);

        $this->getJson($this->url.'?has_recipe=false')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.has_recipe', false);
    });

    it('filters by cost status', function (string $status) {
        // complete
        $complete = ($this->variant)();
        $material = ($this->material)();
        ($this->line)($complete, $material, '10');

        // incomplete: recipe line without an outlet balance
        $incomplete = ($this->variant)();
        ($this->line)($incomplete, ($this->material)('No WAC', null, null), '10');

        // missing_recipe
        $missing = ($this->variant)();

        // not_applicable: product does not track stock
        $notApplicable = ($this->variant)(['stock_mode' => 'none']);

        $expected = [
            'complete' => $complete,
            'incomplete' => $incomplete,
            'missing_recipe' => $missing,
            'not_applicable' => $notApplicable,
        ][$status];

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url."?cost_status={$status}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $expected->id);
    })->with(['complete', 'incomplete', 'missing_recipe', 'not_applicable']);

    it('filters by margin status', function (string $status) {
        $healthy = ($this->variant)();
        ($this->line)($healthy, ($this->material)('Healthy', null, '10'), '100');
        ($this->price)($healthy, '10000.00');

        $warning = ($this->variant)();
        ($this->line)($warning, ($this->material)('Warning', null, '10'), '400');
        ($this->price)($warning, '10000.00');

        $negative = ($this->variant)();
        ($this->line)($negative, ($this->material)('Negative', null, '10'), '100');
        ($this->price)($negative, '500.00');

        $pricingMissing = ($this->variant)();
        ($this->line)($pricingMissing, ($this->material)('No Price', null, '10'), '100');

        $expected = [
            'healthy' => $healthy,
            'warning' => $warning,
            'negative' => $negative,
            'pricing_missing' => $pricingMissing,
        ][$status];

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url."?margin_status={$status}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $expected->id);
    })->with(['healthy', 'warning', 'negative', 'pricing_missing']);

    it('paginates the overview', function () {
        foreach (range(1, 3) as $ignored) {
            ($this->variant)();
        }

        Sanctum::actingAs($this->admin);

        $this->getJson($this->url.'?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        $this->getJson($this->url.'?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('validates the filters', function (string $query, string $field) {
        Sanctum::actingAs($this->admin);

        $this->getJson($this->url.'?'.$query)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field]);
    })->with([
        ['stock_mode=bogus', 'stock_mode'],
        ['has_recipe=maybe', 'has_recipe'],
        ['is_active=maybe', 'is_active'],
        ['cost_status=bogus', 'cost_status'],
        ['margin_status=bogus', 'margin_status'],
        ['category_id=999999', 'category_id'],
        ['page=0', 'page'],
    ]);
});

// ==========================================
// QUERY EFFICIENCY
// ==========================================

describe('overview query efficiency', function () {

    it('keeps the query count constant as recipe variants grow', function () {
        // Resolve the request-scoped outlet once so both measurements share
        // the same baseline (it is cached for the rest of the scope).
        app(OutletContext::class)->id();

        $build = function (): void {
            $variant = ($this->variant)();
            $material = ($this->material)('Material', null, '10');
            ($this->line)($variant, $material, '2', $this->kilogram);
            ($this->price)($variant, '50000.00');
        };

        Sanctum::actingAs($this->admin);

        $build();

        $oneRow = recipeOverviewQueryCount(
            fn () => $this->getJson($this->url.'?per_page=100')->assertOk()
        );

        foreach (range(1, 4) as $ignored) {
            $build();
        }

        $fiveRows = recipeOverviewQueryCount(
            fn () => $this->getJson($this->url.'?per_page=100')->assertOk()
        );

        expect($fiveRows)->toBe($oneRow)->toBeLessThanOrEqual(20);
    });
});
