<?php

use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\VariantRecipe;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('variant_recipes schema', function () {

    it('creates a valid recipe through its factory', function () {
        $recipe = VariantRecipe::factory()->create();

        expect($recipe->exists)->toBeTrue()
            ->and($recipe->productVariant)->toBeInstanceOf(ProductVariant::class)
            ->and($recipe->rawMaterial)->toBeInstanceOf(RawMaterial::class)
            ->and($recipe->unit)->toBeInstanceOf(Unit::class)
            ->and((string) $recipe->net_qty)->toMatch('/^\d+\.\d{4}$/');
    });

    it('rejects the same raw material twice on one variant', function () {
        $variant = ProductVariant::factory()->create();
        $material = RawMaterial::factory()->create();

        VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
        ]);

        expect(fn () => VariantRecipe::factory()->create([
            'product_variant_id' => $variant->id,
            'raw_material_id' => $material->id,
        ]))->toThrow(QueryException::class);
    });

    it('rejects a non-positive net quantity', function (string $quantity) {
        expect(fn () => VariantRecipe::factory()->create(['net_qty' => $quantity]))
            ->toThrow(QueryException::class);
    })->with(['0.0000', '-1.0000']);

    it('accepts the smallest positive net quantity', function () {
        $recipe = VariantRecipe::factory()->create(['net_qty' => '0.0001']);

        expect((string) $recipe->net_qty)->toBe('0.0001');
    });

    it('starts a variant recipe version at zero and rejects negative versions', function () {
        $variant = ProductVariant::factory()->create()->fresh();

        expect($variant->recipe_version)->toBe(0)
            ->and($variant->recipes)->toHaveCount(0);

        expect(fn () => $variant->update(['recipe_version' => -1]))->toThrow(QueryException::class);
    });

    it('exposes the recipe lines through the variant recipes relation', function () {
        $variant = ProductVariant::factory()->create();
        VariantRecipe::factory()->count(2)->create(['product_variant_id' => $variant->id]);

        expect($variant->recipes()->count())->toBe(2);
    });
});
