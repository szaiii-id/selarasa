<?php

use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('ModifierGroup model', function () {

    it('enforces case-insensitive unique names for live rows', function () {
        ModifierGroup::factory()->create(['name' => 'Pilihan Susu']);

        expect(fn () => ModifierGroup::factory()->create(['name' => 'pilihan susu']))
            ->toThrow(QueryException::class);
    });

    it('releases a name once the group is soft-deleted', function () {
        ModifierGroup::factory()->create(['name' => 'Pilihan Susu'])->delete();

        expect(ModifierGroup::factory()->create(['name' => 'pilihan susu']))
            ->toBeInstanceOf(ModifierGroup::class);
    });

    it('rejects an unknown selection type at the database level', function () {
        expect(fn () => ModifierGroup::factory()->create(['selection_type' => 'invalid']))
            ->toThrow(QueryException::class);
    });

    it('rejects a negative min_select', function () {
        expect(fn () => ModifierGroup::factory()->create([
            'selection_type' => 'multiple',
            'min_select' => -1,
            'max_select' => 2,
        ]))->toThrow(QueryException::class);
    });

    it('rejects max_select below min_select', function () {
        expect(fn () => ModifierGroup::factory()->create([
            'selection_type' => 'multiple',
            'min_select' => 3,
            'max_select' => 2,
        ]))->toThrow(QueryException::class);
    });

    it('rejects single groups that allow more than one selection', function () {
        expect(fn () => ModifierGroup::factory()->create([
            'selection_type' => 'single',
            'min_select' => 0,
            'max_select' => 2,
        ]))->toThrow(QueryException::class);
    });

    it('accepts multiple groups with max_select above one', function () {
        $group = ModifierGroup::factory()->create([
            'selection_type' => 'multiple',
            'min_select' => 1,
            'max_select' => 3,
        ]);

        expect($group->selection_type)->toBe('multiple')
            ->and($group->max_select)->toBe(3);
    });

    it('rejects a negative version', function () {
        expect(fn () => ModifierGroup::factory()->create(['version' => -1]))
            ->toThrow(QueryException::class);
    });

    it('defaults selection settings, flags and version', function () {
        $group = ModifierGroup::query()->create(['name' => 'Level Gula'])->fresh();

        expect($group->selection_type)->toBe('single')
            ->and($group->min_select)->toBe(0)
            ->and($group->max_select)->toBe(1)
            ->and($group->sort_order)->toBe(0)
            ->and($group->is_active)->toBeTrue()
            ->and($group->version)->toBe(0);
    });

    it('hides soft-deleted groups by default', function () {
        $group = ModifierGroup::factory()->create();
        $group->delete();

        expect(ModifierGroup::query()->find($group->id))->toBeNull()
            ->and(ModifierGroup::withTrashed()->find($group->id))->not->toBeNull();
    });

    it('orders rows by sort_order through the ordered scope', function () {
        $second = ModifierGroup::factory()->create(['sort_order' => 2, 'name' => 'B']);
        $first = ModifierGroup::factory()->create(['sort_order' => 1, 'name' => 'A']);
        $default = ModifierGroup::factory()->create(['sort_order' => 0, 'name' => 'C']);

        expect(ModifierGroup::query()->ordered()->pluck('id')->all())
            ->toBe([$default->id, $first->id, $second->id]);
    });

    it('links options and attached products', function () {
        $group = ModifierGroup::factory()->create();
        $option = ModifierOption::factory()->create(['modifier_group_id' => $group->id]);
        $product = Product::factory()->create();
        $attachment = ProductModifierGroup::factory()->create([
            'product_id' => $product->id,
            'modifier_group_id' => $group->id,
        ]);

        expect($group->options->first()->is($option))->toBeTrue()
            ->and($group->products->first()->is($product))->toBeTrue()
            ->and($attachment->modifierGroup->is($group))->toBeTrue();
    });

    it('restricts hard-deleting a group that still has options', function () {
        $group = ModifierGroup::factory()->create();
        ModifierOption::factory()->create(['modifier_group_id' => $group->id]);

        expect(fn () => $group->forceDelete())->toThrow(QueryException::class);
    });

    it('restricts hard-deleting a group attached to a product', function () {
        $group = ModifierGroup::factory()->create();
        ProductModifierGroup::factory()->create(['modifier_group_id' => $group->id]);

        expect(fn () => $group->forceDelete())->toThrow(QueryException::class);
    });
});
