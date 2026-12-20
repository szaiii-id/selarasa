<?php

use App\Models\ProductCategory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('ProductCategory model', function () {

    it('enforces unique slugs at the database level', function () {
        ProductCategory::factory()->create(['slug' => 'makanan']);

        expect(fn () => ProductCategory::factory()->create(['slug' => 'makanan']))
            ->toThrow(QueryException::class);
    });

    it('keeps the slug of a soft-deleted row taken', function () {
        ProductCategory::factory()->create(['slug' => 'makanan'])->delete();

        expect(fn () => ProductCategory::factory()->create(['slug' => 'makanan']))
            ->toThrow(QueryException::class);
    });

    it('hides soft-deleted rows by default and exposes them with withTrashed', function () {
        $category = ProductCategory::factory()->create();
        $category->delete();

        expect(ProductCategory::query()->find($category->id))->toBeNull()
            ->and(ProductCategory::withTrashed()->find($category->id))->not->toBeNull()
            ->and(ProductCategory::onlyTrashed()->find($category->id))->not->toBeNull();
    });

    it('links a child to its parent', function () {
        $parent = ProductCategory::factory()->create();
        $child = ProductCategory::factory()->create(['parent_id' => $parent->id]);

        expect($child->parent->is($parent))->toBeTrue()
            ->and($parent->children->first()->is($child))->toBeTrue();
    });

    it('restricts deleting a parent that still has children', function () {
        $parent = ProductCategory::factory()->create();
        ProductCategory::factory()->create(['parent_id' => $parent->id]);

        expect(fn () => $parent->forceDelete())->toThrow(QueryException::class);
    });

    it('orders rows by sort_order through the ordered scope', function () {
        $second = ProductCategory::factory()->create(['sort_order' => 2]);
        $first = ProductCategory::factory()->create(['sort_order' => 1]);
        $default = ProductCategory::factory()->create();

        expect(ProductCategory::query()->ordered()->pluck('id')->all())
            ->toBe([$default->id, $first->id, $second->id]);
    });

    it('defaults sort_order to zero and is_active to true', function () {
        $category = ProductCategory::query()->create([
            'name' => 'Makanan',
            'slug' => 'makanan',
        ])->fresh();

        expect($category->sort_order)->toBe(0)
            ->and($category->is_active)->toBeTrue();
    });

    it('casts attributes to their native types', function () {
        $category = ProductCategory::factory()->create([
            'sort_order' => 3,
            'is_active' => false,
        ])->fresh();

        expect($category->sort_order)->toBeInt()
            ->and($category->is_active)->toBeFalse();
    });
});
