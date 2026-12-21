<?php

use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('ProductModifierGroup model', function () {

    it('enforces one attachment per product and group', function () {
        $product = Product::factory()->create();
        $group = ModifierGroup::factory()->create();
        ProductModifierGroup::factory()->create([
            'product_id' => $product->id,
            'modifier_group_id' => $group->id,
        ]);

        expect(fn () => ProductModifierGroup::factory()->create([
            'product_id' => $product->id,
            'modifier_group_id' => $group->id,
        ]))->toThrow(QueryException::class);
    });

    it('allows null overrides and defaults sort_order to zero', function () {
        $attachment = ProductModifierGroup::query()->create([
            'product_id' => Product::factory()->create()->id,
            'modifier_group_id' => ModifierGroup::factory()->create()->id,
        ])->fresh();

        expect($attachment->min_select_override)->toBeNull()
            ->and($attachment->max_select_override)->toBeNull()
            ->and($attachment->sort_order)->toBeInt()->toBe(0);
    });

    it('rejects a negative min override', function () {
        expect(fn () => ProductModifierGroup::factory()->create(['min_select_override' => -1]))
            ->toThrow(QueryException::class);
    });

    it('rejects a negative max override', function () {
        expect(fn () => ProductModifierGroup::factory()->create(['max_select_override' => -1]))
            ->toThrow(QueryException::class);
    });

    it('rejects a max override below the min override', function () {
        expect(fn () => ProductModifierGroup::factory()->create([
            'min_select_override' => 2,
            'max_select_override' => 1,
        ]))->toThrow(QueryException::class);
    });

    it('accepts only a min or only a max override', function () {
        $minOnly = ProductModifierGroup::factory()->create([
            'min_select_override' => 1,
            'max_select_override' => null,
        ]);
        $maxOnly = ProductModifierGroup::factory()->create([
            'min_select_override' => null,
            'max_select_override' => 2,
        ]);

        expect($minOnly->min_select_override)->toBe(1)
            ->and($maxOnly->max_select_override)->toBe(2);
    });

    it('casts overrides and sort order to integers', function () {
        $attachment = ProductModifierGroup::factory()->create([
            'min_select_override' => 1,
            'max_select_override' => 2,
            'sort_order' => 3,
        ])->fresh();

        expect($attachment->min_select_override)->toBeInt()
            ->and($attachment->max_select_override)->toBeInt()
            ->and($attachment->sort_order)->toBeInt()->toBe(3);
    });

    it('links its product and modifier group through both sides', function () {
        $product = Product::factory()->create();
        $group = ModifierGroup::factory()->create();
        $attachment = ProductModifierGroup::factory()->create([
            'product_id' => $product->id,
            'modifier_group_id' => $group->id,
            'min_select_override' => 1,
        ]);

        expect($attachment->product->is($product))->toBeTrue()
            ->and($attachment->modifierGroup->is($group))->toBeTrue()
            ->and($product->modifierGroups->first()->is($group))->toBeTrue()
            ->and($product->modifierGroups->first()->pivot->min_select_override)->toBe(1);
    });

    it('restricts hard-deleting a product that still has attachments', function () {
        $product = Product::factory()->create();
        ProductModifierGroup::factory()->create(['product_id' => $product->id]);

        expect(fn () => $product->forceDelete())->toThrow(QueryException::class);
    });

    it('restricts hard-deleting a group that still has attachments', function () {
        $group = ModifierGroup::factory()->create();
        ProductModifierGroup::factory()->create(['modifier_group_id' => $group->id]);

        expect(fn () => $group->forceDelete())->toThrow(QueryException::class);
    });
});
