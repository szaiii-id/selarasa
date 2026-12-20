<?php

use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\VariantRecipe;
use App\Services\Recipe\RecipeResolverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->resolver = app(RecipeResolverService::class);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->milliliter = Unit::factory()->create(['code' => 'ML', 'dimension' => 'volume']);
    $this->kotak = Unit::factory()->create(['code' => 'KOTAK', 'dimension' => 'packaging']);
    $this->karton = Unit::factory()->create(['code' => 'KARTON', 'dimension' => 'packaging']);

    // Material on a base unit, with an outlet balance (or none when $wac is null).
    $this->material = function (
        Unit $baseUnit,
        string $yield = '100',
        ?string $wac = '10',
        bool $needsCostBaseline = false
    ): RawMaterial {
        $material = RawMaterial::factory()->create([
            'base_unit_id' => $baseUnit->id,
            'yield_percent' => $yield,
        ]);

        if ($wac !== null) {
            OutletIngredient::factory()->create([
                'outlet_id' => $this->outlet->id,
                'raw_material_id' => $material->id,
                'wac_unit_cost' => $wac,
                'needs_cost_baseline' => $needsCostBaseline,
            ]);
        }

        return $material;
    };

    $this->variant = function (string $stockMode = 'recipe'): ProductVariant {
        return ProductVariant::factory()->create([
            'product_id' => Product::factory()->create(['stock_mode' => $stockMode])->id,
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
});

describe('composition resolution', function () {

    it('converts the net quantity to the base unit and applies the material yield', function () {
        $material = ($this->material)($this->gram, '75', '30');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '150');

        $resolved = $this->resolver->resolve($variant);

        expect($resolved->productVariantId)->toBe($variant->id)
            ->and($resolved->stockMode)->toBe('recipe')
            ->and($resolved->recipeVersion)->toBe(0)
            ->and($resolved->components)->toHaveCount(1);

        $component = $resolved->components[0];

        expect($component->rawMaterialId)->toBe($material->id)
            ->and($component->baseUnitId)->toBe($this->gram->id)
            ->and($component->netQtyBase)->toBe('150.0000')
            ->and($component->grossQtyBase)->toBe('200.0000')
            ->and($component->yieldPercentSnapshot)->toBe('75')
            ->and($component->wacUnitCost)->toBe('30')
            ->and($component->lineHpp)->toBe('6000.00')
            ->and($component->costAvailable)->toBeTrue();
    });

    it('keeps eight-decimal precision internally and exposes gross at four decimals', function () {
        $material = ($this->material)($this->gram, '70', '100');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');

        $component = $this->resolver->resolve($variant)->components[0];

        // 100 / 0.70 = 142.85714285... at scale 8, shown at 4 decimals.
        expect($component->grossQtyBase)->toBe('142.8571')
            ->and($component->lineHpp)->toBe('14285.71');
    });

    it('converts a multi-hop recipe unit chain to the base unit', function () {
        $material = ($this->material)($this->milliliter, '100', '2.5');

        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->kotak->id,
            'multiplier' => '12',
        ]);

        UnitConversion::factory()->forIngredient($material)->create([
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->milliliter->id,
            'multiplier' => '1000',
        ]);

        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->karton, '1');

        $component = $this->resolver->resolve($variant)->components[0];

        expect($component->netQtyBase)->toBe('12000.0000')
            ->and($component->grossQtyBase)->toBe('12000.0000')
            ->and($component->lineHpp)->toBe('30000.00');
    });

    it('orders components by raw material id regardless of insertion order', function () {
        $variant = ($this->variant)();

        $low = ($this->material)($this->gram, '100', '1');
        $mid = ($this->material)($this->gram, '100', '2');
        $high = ($this->material)($this->gram, '100', '3');

        // Insert out of id order to prove the resolver sorts, not the DB.
        ($this->recipeLine)($variant, $high, $this->gram, '10');
        ($this->recipeLine)($variant, $low, $this->gram, '10');
        ($this->recipeLine)($variant, $mid, $this->gram, '10');

        $ids = array_map(
            fn ($component): int => $component->rawMaterialId,
            $this->resolver->resolve($variant)->components
        );

        expect($ids)->toBe([$low->id, $mid->id, $high->id]);
    });

    it('resolves an empty recipe to no components', function () {
        $variant = ($this->variant)('direct');

        $resolved = $this->resolver->resolve($variant);

        expect($resolved->components)->toBe([])
            ->and($resolved->stockMode)->toBe('direct');
    });
});

describe('cost availability', function () {

    it('marks a line without an outlet balance as uncosted', function () {
        $material = ($this->material)($this->gram, '100', null);
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');

        $component = $this->resolver->resolve($variant)->components[0];

        expect($component->wacUnitCost)->toBeNull()
            ->and($component->lineHpp)->toBeNull()
            ->and($component->costAvailable)->toBeFalse();
    });

    it('marks a zero WAC as uncosted', function () {
        $material = ($this->material)($this->gram, '100', '0');
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');

        $component = $this->resolver->resolve($variant)->components[0];

        expect($component->wacUnitCost)->toBe('0')
            ->and($component->lineHpp)->toBeNull()
            ->and($component->costAvailable)->toBeFalse();
    });

    it('marks a balance that still needs a cost baseline as uncosted', function () {
        $material = ($this->material)($this->gram, '100', '50', true);
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');

        $component = $this->resolver->resolve($variant)->components[0];

        expect($component->wacUnitCost)->toBe('50')
            ->and($component->lineHpp)->toBeNull()
            ->and($component->costAvailable)->toBeFalse();
    });

    it('eager loads the outlet balances instead of querying once per line', function () {
        $variant = ($this->variant)();

        foreach (range(1, 3) as $index) {
            ($this->recipeLine)($variant, ($this->material)($this->gram, '100', (string) $index), $this->gram, '10');
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->resolver->resolve($variant);

        $queries = collect(DB::getQueryLog())->pluck('query');

        expect($queries->filter(fn (string $query): bool => str_contains($query, 'outlet_ingredients'))->count())->toBe(1)
            ->and($queries->filter(fn (string $query): bool => str_contains($query, 'from "raw_materials"'))->count())->toBe(1);

        DB::disableQueryLog();
    });

    it('rejects a material without a base unit instead of guessing one', function () {
        $material = RawMaterial::factory()->create(['base_unit_id' => null]);
        $variant = ($this->variant)();
        ($this->recipeLine)($variant, $material, $this->gram, '100');

        expect(fn () => $this->resolver->resolve($variant))
            ->toThrow(InvalidArgumentException::class, 'base unit');
    });
});
