<?php

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('ProductVariant model', function () {

    it('enforces permanent unique SKUs including soft-deleted rows', function () {
        $variant = ProductVariant::factory()->create(['sku' => 'VAR-1']);
        $variant->delete();

        expect(fn () => ProductVariant::factory()->create(['sku' => 'VAR-1']))
            ->toThrow(QueryException::class);
    });

    it('allows only one default variant per live product', function () {
        $product = Product::factory()->create();
        ProductVariant::factory()->create(['product_id' => $product->id, 'is_default' => true]);

        expect(fn () => ProductVariant::factory()->create(['product_id' => $product->id, 'is_default' => true]))
            ->toThrow(QueryException::class);
    });

    it('allows a new default once the old one is soft-deleted', function () {
        $product = Product::factory()->create();
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'is_default' => true]);
        $variant->delete();

        expect(ProductVariant::factory()->create(['product_id' => $product->id, 'is_default' => true]))
            ->toBeInstanceOf(ProductVariant::class);
    });

    it('allows non-default variants alongside the default one', function () {
        $product = Product::factory()->create();
        ProductVariant::factory()->create(['product_id' => $product->id, 'is_default' => true]);

        expect(ProductVariant::factory()->create(['product_id' => $product->id, 'is_default' => false]))
            ->toBeInstanceOf(ProductVariant::class);
    });

    it('rejects negative default prices', function () {
        expect(fn () => ProductVariant::factory()->create(['default_price' => '-1.00']))
            ->toThrow(QueryException::class);
    });

    it('restricts deleting a product that still has variants', function () {
        $product = Product::factory()->create();
        ProductVariant::factory()->create(['product_id' => $product->id]);

        expect(fn () => $product->forceDelete())->toThrow(QueryException::class);
    });

    it('casts the default price to a two-decimal string', function () {
        $variant = ProductVariant::factory()->create(['default_price' => '28000.5'])->fresh();

        expect($variant->default_price)->toBe('28000.50')
            ->and($variant->is_default)->toBeTrue()
            ->and($variant->is_active)->toBeTrue();
    });
});
