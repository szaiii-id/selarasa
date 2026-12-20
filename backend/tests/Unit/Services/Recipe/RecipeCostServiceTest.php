<?php

use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\VariantRecipe;
use App\Services\Recipe\RecipeCostService;
use App\Services\Recipe\RecipeResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->resolver = app(RecipeResolverService::class);
    $this->costService = app(RecipeCostService::class);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->milliliter = Unit::factory()->create(['code' => 'ML', 'dimension' => 'volume']);

    $this->material = function (
        Unit $baseUnit,
        string $yield = '100',
        ?string $wac = '10',
        bool $needsCostBaseline = false,
        ?Outlet $outlet = null
    ): RawMaterial {
        $material = RawMaterial::factory()->create([
            'base_unit_id' => $baseUnit->id,
            'yield_percent' => $yield,
        ]);

        if ($wac !== null) {
            OutletIngredient::factory()->create([
                'outlet_id' => ($outlet ?? $this->outlet)->id,
                'raw_material_id' => $material->id,
                'wac_unit_cost' => $wac,
                'needs_cost_baseline' => $needsCostBaseline,
            ]);
        }

        return $material;
    };

    $this->variant = function (string $stockMode = 'recipe', string $defaultPrice = '10000.00'): ProductVariant {
        return ProductVariant::factory()->create([
            'product_id' => Product::factory()->create(['stock_mode' => $stockMode])->id,
            'default_price' => $defaultPrice,
        ]);
    };

    $this->recipeLine = function (
        ProductVariant $variant,
        RawMaterial $material,
        Unit $unit,
        string $netQty
    ): VariantRecipe {
        return VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
            'unit_id' => $unit->id,
            'net_qty' => $netQty,
        ]);
    };

    $this->price = function (
        ProductVariant $variant,
        string $price,
        ?Outlet $outlet = null
    ): OutletProductVariant {
        return OutletProductVariant::factory()->create([
            'outlet_id' => ($outlet ?? $this->outlet)->id,
            'product_variant_id' => $variant->id,
            'price' => $price,
        ]);
    };

    $this->target = function (string $percent, ?Outlet $outlet = null): OutletCatalogSetting {
        return OutletCatalogSetting::query()->updateOrCreate(
            ['outlet_id' => ($outlet ?? $this->outlet)->id],
            ['target_food_cost_percent' => $percent]
        );
    };

    $this->cost = function (ProductVariant $variant) {
        return $this->costService->calculate($this->resolver->resolve($variant));
    };
});

describe('cost summary', function () {

    it('reproduces the PRD 6.2 example: 10428 HPP, 21572 margin, 32.59 food cost, healthy', function () {
        $alpukat = ($this->material)($this->gram, '75', '30');
        $susu = ($this->material)($this->milliliter, '100', '19.6');
        $gula = ($this->material)($this->gram, '100', '45');

        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $alpukat, $this->gram, '150');
        ($this->recipeLine)($variant, $susu, $this->milliliter, '180');
        ($this->recipeLine)($variant, $gula, $this->gram, '20');
        ($this->price)($variant, '32000.00');

        $result = ($this->cost)($variant);

        expect($result->costStatus)->toBe('complete')
            ->and($result->totalHpp)->toBe('10428.00')
            ->and($result->knownHppSubtotal)->toBe('10428.00')
            ->and($result->uncostedMaterials)->toBe([])
            ->and($result->price)->toBe('32000.00')
            ->and($result->grossMargin)->toBe('21572.00')
            ->and($result->foodCostPercent)->toBe('32.59')
            ->and($result->targetFoodCostPercent)->toBe('35.00')
            ->and($result->marginStatus)->toBe('healthy');
    });

    it('falls back to the 35 percent target when the outlet has no catalog settings row', function () {
        OutletCatalogSetting::query()->where('outlet_id', $this->outlet->id)->delete();

        $material = ($this->material)($this->gram);
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '10000.00');

        $result = ($this->cost)($variant);

        expect($result->targetFoodCostPercent)->toBe('35.00')
            ->and($result->marginStatus)->toBe('healthy');
    });

    it('uses the target configured for the active outlet', function () {
        ($this->target)('10.00');

        $material = ($this->material)($this->gram);
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '10000.00');

        // 1000 / 10000 = 10 percent, exactly at target -> healthy.
        expect(($this->cost)($variant)->marginStatus)->toBe('healthy');
    });
});

describe('cost status', function () {

    it('is not applicable when the product does not track stock', function () {
        $material = ($this->material)($this->gram);
        $variant = ($this->variant)('none');
        ($this->recipeLine)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '10000.00');

        $result = ($this->cost)($variant);

        expect($result->costStatus)->toBe('not_applicable')
            ->and($result->marginStatus)->toBe('not_applicable')
            ->and($result->totalHpp)->toBeNull()
            ->and($result->grossMargin)->toBeNull()
            ->and($result->foodCostPercent)->toBeNull();
    });

    it('reports a missing recipe when a stock-tracked product has no lines', function (string $stockMode) {
        $variant = ($this->variant)($stockMode);

        $result = ($this->cost)($variant);

        expect($result->costStatus)->toBe('missing_recipe')
            ->and($result->marginStatus)->toBe('not_applicable')
            ->and($result->totalHpp)->toBeNull()
            ->and($result->knownHppSubtotal)->toBe('0.00');
    })->with(['recipe', 'direct']);

    it('is incomplete when a WAC is zero, a balance is missing or a baseline is needed', function () {
        $good = ($this->material)($this->gram, '100', '10');
        $zeroWac = ($this->material)($this->gram, '100', '0');
        $missingBalance = ($this->material)($this->gram, '100', null);
        $needsBaseline = ($this->material)($this->gram, '100', '50', true);

        $variant = ($this->variant)();
        foreach ([$good, $zeroWac, $missingBalance, $needsBaseline] as $material) {
            ($this->recipeLine)($variant, $material, $this->gram, '100');
        }

        $result = ($this->cost)($variant);

        expect($result->costStatus)->toBe('incomplete')
            ->and($result->totalHpp)->toBeNull()
            ->and($result->knownHppSubtotal)->toBe('1000.00')
            ->and($result->uncostedMaterials)->toBe([
                $zeroWac->id,
                $missingBalance->id,
                $needsBaseline->id,
            ])
            // incomplete wins over the missing outlet price row.
            ->and($result->marginStatus)->toBe('incomplete')
            ->and($result->grossMargin)->toBeNull()
            ->and($result->foodCostPercent)->toBeNull();
    });
});

describe('margin status', function () {

    it('is pricing missing when the active outlet has no price row, never falling back to default_price', function () {
        $material = ($this->material)($this->gram);
        $variant = ($this->variant)('recipe', '9999.00');
        ($this->recipeLine)($variant, $material, $this->gram, '100');

        $result = ($this->cost)($variant);

        expect($result->costStatus)->toBe('complete')
            ->and($result->totalHpp)->toBe('1000.00')
            ->and($result->price)->toBeNull()
            ->and($result->marginStatus)->toBe('pricing_missing')
            ->and($result->grossMargin)->toBeNull()
            ->and($result->foodCostPercent)->toBeNull();
    });

    it('is unpriced when the outlet price is zero', function () {
        $material = ($this->material)($this->gram);
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '0.00');

        $result = ($this->cost)($variant);

        expect($result->marginStatus)->toBe('unpriced')
            ->and($result->price)->toBe('0.00')
            ->and($result->grossMargin)->toBe('-1000.00')
            ->and($result->foodCostPercent)->toBeNull();
    });

    it('is negative when HPP exceeds the price, even above the food cost target', function () {
        $material = ($this->material)($this->gram);
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '500.00');

        $result = ($this->cost)($variant);

        expect($result->marginStatus)->toBe('negative')
            ->and($result->grossMargin)->toBe('-500.00')
            ->and($result->foodCostPercent)->toBe('200.00');
    });

    it('is warning when the food cost exceeds the target but the price covers it', function () {
        $material = ($this->material)($this->gram);
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '2500.00');

        $result = ($this->cost)($variant);

        expect($result->marginStatus)->toBe('warning')
            ->and($result->grossMargin)->toBe('1500.00')
            ->and($result->foodCostPercent)->toBe('40.00');
    });
});

describe('outlet isolation', function () {

    it('uses the WAC, price and target of the active outlet only', function () {
        $outletA = $this->outlet;
        $outletB = Outlet::factory()->create(['code' => 'OUTLET-02']);

        $material = RawMaterial::factory()->create([
            'base_unit_id' => $this->gram->id,
            'yield_percent' => '100',
        ]);

        OutletIngredient::factory()->create([
            'outlet_id' => $outletA->id,
            'raw_material_id' => $material->id,
            'wac_unit_cost' => '10',
        ]);
        OutletIngredient::factory()->create([
            'outlet_id' => $outletB->id,
            'raw_material_id' => $material->id,
            'wac_unit_cost' => '25',
        ]);

        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');
        ($this->price)($variant, '50000.00', $outletA);
        ($this->price)($variant, '60000.00', $outletB);
        ($this->target)('20.00', $outletB);

        $resultA = ($this->cost)($variant);

        expect($resultA->totalHpp)->toBe('1000.00')
            ->and($resultA->price)->toBe('50000.00')
            ->and($resultA->grossMargin)->toBe('49000.00')
            ->and($resultA->foodCostPercent)->toBe('2.00')
            ->and($resultA->targetFoodCostPercent)->toBe('35.00');

        // A new request scope resolves outlet B through a fresh OutletContext.
        config()->set('outlet.default_code', $outletB->code);
        app()->forgetScopedInstances();

        $resolverB = app(RecipeResolverService::class);
        $resultB = app(RecipeCostService::class)->calculate($resolverB->resolve($variant));

        expect($resultB->totalHpp)->toBe('2500.00')
            ->and($resultB->price)->toBe('60000.00')
            ->and($resultB->grossMargin)->toBe('57500.00')
            ->and($resultB->foodCostPercent)->toBe('4.17')
            ->and($resultB->targetFoodCostPercent)->toBe('20.00');

        // The earlier result keeps outlet A's numbers: no shared state.
        expect($resultA->totalHpp)->toBe('1000.00');
    });
});
