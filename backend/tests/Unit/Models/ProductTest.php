<?php

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('Product model', function () {

    it('enforces permanent unique SKUs including soft-deleted rows', function () {
        $product = Product::factory()->create(['sku' => 'SKU-1']);
        $product->delete();

        expect(fn () => Product::factory()->create(['sku' => 'SKU-1']))
            ->toThrow(QueryException::class);
    });

    it('enforces case-insensitive unique names for live rows', function () {
        Product::factory()->create(['name' => 'Nasi Goreng']);

        expect(fn () => Product::factory()->create(['name' => 'nasi goreng']))
            ->toThrow(QueryException::class);
    });

    it('releases a name once the product is soft-deleted', function () {
        Product::factory()->create(['name' => 'Nasi Goreng'])->delete();

        expect(Product::factory()->create(['name' => 'nasi goreng']))
            ->toBeInstanceOf(Product::class);
    });

    it('rejects an unknown stock mode at the database level', function () {
        expect(fn () => Product::factory()->create(['stock_mode' => 'invalid']))
            ->toThrow(QueryException::class);
    });

    it('restricts deleting a category that still has products', function () {
        $category = ProductCategory::factory()->create();
        Product::factory()->create(['category_id' => $category->id]);

        expect(fn () => $category->forceDelete())->toThrow(QueryException::class);
    });

    it('hides soft-deleted products by default', function () {
        $product = Product::factory()->create();
        $product->delete();

        expect(Product::query()->find($product->id))->toBeNull()
            ->and(Product::withTrashed()->find($product->id))->not->toBeNull();
    });

    it('defaults flags, sort order and stock mode', function () {
        $category = ProductCategory::factory()->create();
        $product = Product::query()->create([
            'category_id' => $category->id,
            'name' => 'Es Teh',
            'sku' => 'ES-TEH',
        ])->fresh();

        expect($product->stock_mode)->toBe('none')
            ->and($product->is_taxable)->toBeTrue()
            ->and($product->is_service_chargeable)->toBeTrue()
            ->and($product->is_active)->toBeTrue()
            ->and($product->sort_order)->toBe(0);
    });

    it('links its category and variants', function () {
        $category = ProductCategory::factory()->create();
        $product = Product::factory()->create(['category_id' => $category->id]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

        expect($product->category->is($category))->toBeTrue()
            ->and($product->variants->first()->is($variant))->toBeTrue();
    });
});
