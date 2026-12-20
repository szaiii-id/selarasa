<?php

use App\Exceptions\RecipeInUseException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\VariantRecipe;
use App\Services\Recipe\RecipeUsageGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->guard = app(RecipeUsageGuard::class);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
    $this->karton = Unit::factory()->create(['code' => 'KARTON', 'dimension' => 'packaging']);
    $this->kotak = Unit::factory()->create(['code' => 'KOTAK', 'dimension' => 'packaging']);
    $this->pcs = Unit::factory()->create(['code' => 'PCS', 'dimension' => 'count']);

    $this->material = RawMaterial::factory()->create(['base_unit_id' => $this->gram->id]);

    $this->variant = function (string $stockMode = 'recipe', ?Product $product = null): ProductVariant {
        return ProductVariant::factory()->create([
            'product_id' => $product?->id ?? Product::factory()->create(['stock_mode' => $stockMode])->id,
        ]);
    };

    $this->line = function (ProductVariant $variant, RawMaterial $material, Unit $unit): VariantRecipe {
        return VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
            'unit_id' => $unit->id,
        ]);
    };

    // The exact payload the 409 must carry for one variant.
    $this->payload = function (ProductVariant $variant): array {
        return [
            'product_id' => $variant->product_id,
            'product_name' => $variant->product->name,
            'variant_id' => $variant->id,
            'variant_sku' => $variant->sku,
            'variant_name' => $variant->name,
        ];
    };

    $this->capture = function (callable $callback): RecipeInUseException {
        try {
            $callback();
        } catch (RecipeInUseException $exception) {
            return $exception;
        }

        throw new RuntimeException('Expected a RecipeInUseException, none was thrown.');
    };
});

// ==========================================
// RAW MATERIAL GUARDS
// ==========================================

describe('raw material guards', function () {

    it('blocks deactivating a material used by a live recipe and lists the variant', function () {
        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->gram);

        $exception = ($this->capture)(fn () => $this->guard->assertRawMaterialCanBeDeactivated($this->material));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant)])
            ->and($exception->getMessage())
            ->toBe('Bahan baku masih digunakan oleh resep menu aktif dan tidak dapat dinonaktifkan.');
    });

    it('blocks deleting a material used by a live recipe', function () {
        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->gram);

        $exception = ($this->capture)(fn () => $this->guard->assertRawMaterialCanBeDeleted($this->material));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant)])
            ->and($exception->getMessage())
            ->toBe('Bahan baku masih digunakan oleh resep menu aktif dan tidak dapat dihapus.');
    });

    it('blocks changing the base unit of a material used by a live recipe', function () {
        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->kilogram);

        $exception = ($this->capture)(fn () => $this->guard->assertRawMaterialBaseUnitCanChange($this->material));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant)]);
    });

    it('ignores soft-deleted variants and soft-deleted products', function () {
        $live = ($this->variant)();
        $deletedVariant = ($this->variant)();
        $deletedProduct = ($this->variant)();

        ($this->line)($live, $this->material, $this->gram);
        ($this->line)($deletedVariant, $this->material, $this->gram);
        ($this->line)($deletedProduct, $this->material, $this->gram);

        $deletedVariant->delete();
        $deletedProduct->product->delete();

        $exception = ($this->capture)(fn () => $this->guard->assertRawMaterialCanBeDeleted($this->material));

        expect($exception->affectedVariants())->toBe([($this->payload)($live)]);
    });

    it('allows the change once every recipe using the material is soft-deleted', function () {
        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->gram);
        $variant->delete();

        expect(fn () => $this->guard->assertRawMaterialCanBeDeactivated($this->material))
            ->not->toThrow(RecipeInUseException::class)
            ->and(fn () => $this->guard->assertRawMaterialCanBeDeleted($this->material))
            ->not->toThrow(RecipeInUseException::class)
            ->and(fn () => $this->guard->assertRawMaterialBaseUnitCanChange($this->material))
            ->not->toThrow(RecipeInUseException::class);
    });

    it('keeps inactive variants blocking', function () {
        $variant = ($this->variant)();
        $variant->update(['is_active' => false]);
        ($this->line)($variant, $this->material, $this->gram);

        $exception = ($this->capture)(fn () => $this->guard->assertRawMaterialCanBeDeactivated($this->material));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant->refresh())]);
    });

    it('orders affected variants by product id then variant id', function () {
        $firstProduct = Product::factory()->create(['stock_mode' => 'recipe']);
        $secondProduct = Product::factory()->create(['stock_mode' => 'recipe']);

        $second = ($this->variant)('recipe', $secondProduct);
        $first = ($this->variant)('recipe', $firstProduct);

        ($this->line)($second, $this->material, $this->gram);
        ($this->line)($first, $this->material, $this->gram);

        $exception = ($this->capture)(fn () => $this->guard->assertRawMaterialCanBeDeactivated($this->material));

        expect(array_column($exception->affectedVariants(), 'variant_id'))
            ->toBe([$first->id, $second->id]);
    });
});

// ==========================================
// UNIT GUARDS
// ==========================================

describe('unit guards', function () {

    it('blocks deleting a unit used by a live recipe', function () {
        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->kilogram);

        $exception = ($this->capture)(fn () => $this->guard->assertUnitCanBeDeleted($this->kilogram));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant)])
            ->and($exception->getMessage())
            ->toBe('Satuan masih digunakan oleh resep menu aktif dan tidak dapat dihapus.');
    });

    it('blocks deactivating a unit used by a live recipe', function () {
        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->kilogram);

        $exception = ($this->capture)(fn () => $this->guard->assertUnitCanBeDeactivated($this->kilogram));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant)])
            ->and($exception->getMessage())
            ->toBe('Satuan masih digunakan oleh resep menu aktif dan tidak dapat dinonaktifkan.');
    });

    it('allows deleting and deactivating once the recipe is soft-deleted', function () {
        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->kilogram);
        $variant->delete();

        expect(fn () => $this->guard->assertUnitCanBeDeleted($this->kilogram))
            ->not->toThrow(RecipeInUseException::class)
            ->and(fn () => $this->guard->assertUnitCanBeDeactivated($this->kilogram))
            ->not->toThrow(RecipeInUseException::class);
    });

    it('allows deleting and deactivating a unit no recipe uses', function () {
        expect(fn () => $this->guard->assertUnitCanBeDeleted($this->pcs))
            ->not->toThrow(RecipeInUseException::class)
            ->and(fn () => $this->guard->assertUnitCanBeDeactivated($this->pcs))
            ->not->toThrow(RecipeInUseException::class);
    });
});

// ==========================================
// CONVERSION REMOVAL GUARD
// ==========================================

describe('conversion removal guard', function () {

    it('blocks removing the only edge between a recipe unit and the base unit', function () {
        $conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ]);

        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->karton);

        $exception = ($this->capture)(fn () => $this->guard->assertConversionCanBeRemoved($conversion));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant)])
            ->and($exception->getMessage())
            ->toBe('Konversi satuan masih dibutuhkan oleh resep menu aktif dan tidak dapat dihapus atau dinonaktifkan.');
    });

    it('allows removing an edge when another path still connects the recipe unit to the base unit', function () {
        $direct = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ]);
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->kotak->id,
            'multiplier' => 10,
        ]);
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 100,
        ]);

        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->karton);

        expect(fn () => $this->guard->assertConversionCanBeRemoved($direct))
            ->not->toThrow(RecipeInUseException::class);
    });

    it('allows removing an edge no recipe path uses', function () {
        $unrelated = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->pcs->id,
            'to_unit_id' => $this->kotak->id,
            'multiplier' => 12,
        ]);

        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->gram);

        expect(fn () => $this->guard->assertConversionCanBeRemoved($unrelated))
            ->not->toThrow(RecipeInUseException::class);
    });

    it('allows removing an inactive edge even when it is the only one', function () {
        $conversion = UnitConversion::factory()->inactive()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ]);

        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->karton);

        expect(fn () => $this->guard->assertConversionCanBeRemoved($conversion))
            ->not->toThrow(RecipeInUseException::class);
    });

    it('ignores lines of soft-deleted variants', function () {
        $conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ]);

        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->karton);
        $variant->delete();

        expect(fn () => $this->guard->assertConversionCanBeRemoved($conversion))
            ->not->toThrow(RecipeInUseException::class);
    });

    it('respects ingredient-specific edges when simulating the removal', function () {
        // The global edge is the only path for this ingredient; the scoped
        // edge of another ingredient must not count as a replacement.
        $global = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ]);

        $otherMaterial = RawMaterial::factory()->create(['base_unit_id' => $this->gram->id]);
        UnitConversion::factory()->forIngredient($otherMaterial)->create([
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 900,
        ]);

        $variant = ($this->variant)();
        ($this->line)($variant, $this->material, $this->karton);

        expect(fn () => $this->guard->assertConversionCanBeRemoved($global))
            ->toThrow(RecipeInUseException::class);
    });
});

// ==========================================
// STOCK MODE GUARD (edge 15)
// ==========================================

describe('stock mode guard', function () {

    it('blocks recipe -> none while a live recipe exists', function () {
        $variant = ($this->variant)('recipe');
        ($this->line)($variant, $this->material, $this->gram);

        $exception = ($this->capture)(fn () => $this->guard->assertStockModeCanChange($variant->product, 'none'));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant)]);
    });

    it('blocks direct -> none while a live recipe exists', function () {
        $variant = ($this->variant)('direct');
        ($this->line)($variant, $this->material, $this->gram);

        $exception = ($this->capture)(fn () => $this->guard->assertStockModeCanChange($variant->product, 'none'));

        expect($exception->affectedVariants())->toBe([($this->payload)($variant)]);
    });

    it('blocks recipe -> direct when a variant has more than one line, listing only that variant', function () {
        $product = Product::factory()->create(['stock_mode' => 'recipe']);
        $multi = ($this->variant)('recipe', $product);
        $single = ProductVariant::factory()->nonDefault()->create(['product_id' => $product->id]);

        $otherMaterial = RawMaterial::factory()->create(['base_unit_id' => $this->gram->id]);

        ($this->line)($multi, $this->material, $this->gram);
        ($this->line)($multi, $otherMaterial, $this->gram);
        ($this->line)($single, $this->material, $this->gram);

        $exception = ($this->capture)(fn () => $this->guard->assertStockModeCanChange($product, 'direct'));

        expect($exception->affectedVariants())->toBe([($this->payload)($multi)]);
    });

    it('allows the documented transitions that do not orphan a recipe', function (string $from, string $to) {
        $variant = ($this->variant)($from);

        if ($from !== 'none') {
            ($this->line)($variant, $this->material, $this->gram);
        }

        expect(fn () => $this->guard->assertStockModeCanChange($variant->product, $to))
            ->not->toThrow(RecipeInUseException::class);
    })->with([
        'direct one line -> recipe' => ['direct', 'recipe'],
        'recipe one line -> direct' => ['recipe', 'direct'],
        'none -> recipe' => ['none', 'recipe'],
        'none -> direct' => ['none', 'direct'],
        'recipe -> recipe' => ['recipe', 'recipe'],
        'direct -> direct' => ['direct', 'direct'],
        'none -> none' => ['none', 'none'],
    ]);

    it('ignores soft-deleted variants for every transition', function (string $from, string $to) {
        $variant = ($this->variant)($from);

        if ($from !== 'none') {
            ($this->line)($variant, $this->material, $this->gram);
        }

        $variant->delete();

        expect(fn () => $this->guard->assertStockModeCanChange($variant->product, $to))
            ->not->toThrow(RecipeInUseException::class);
    })->with([
        'recipe -> none' => ['recipe', 'none'],
        'direct -> none' => ['direct', 'none'],
        'recipe -> direct' => ['recipe', 'direct'],
    ]);
});
