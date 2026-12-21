<?php

use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\Outlet;
use App\Models\OutletModifierOption;
use App\Models\RawMaterial;
use App\Support\OutletContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('ModifierOption model', function () {

    it('enforces case-insensitive unique names within a group for live rows', function () {
        $group = ModifierGroup::factory()->create();
        ModifierOption::factory()->create(['modifier_group_id' => $group->id, 'name' => 'Oat Milk']);

        expect(fn () => ModifierOption::factory()->create([
            'modifier_group_id' => $group->id,
            'name' => 'oat milk',
        ]))->toThrow(QueryException::class);
    });

    it('allows the same option name in a different group', function () {
        ModifierOption::factory()->create(['name' => 'Oat Milk']);
        $otherGroup = ModifierGroup::factory()->create();

        expect(ModifierOption::factory()->create([
            'modifier_group_id' => $otherGroup->id,
            'name' => 'Oat Milk',
        ]))->toBeInstanceOf(ModifierOption::class);
    });

    it('releases a name once the option is soft-deleted', function () {
        $group = ModifierGroup::factory()->create();
        ModifierOption::factory()->create(['modifier_group_id' => $group->id, 'name' => 'Oat Milk'])->delete();

        expect(ModifierOption::factory()->create([
            'modifier_group_id' => $group->id,
            'name' => 'oat milk',
        ]))->toBeInstanceOf(ModifierOption::class);
    });

    it('rejects a negative default price delta', function () {
        expect(fn () => ModifierOption::factory()->create(['default_price_delta' => '-1.00']))
            ->toThrow(QueryException::class);
    });

    it('rejects a negative version', function () {
        expect(fn () => ModifierOption::factory()->create(['version' => -1]))
            ->toThrow(QueryException::class);
    });

    it('defaults price delta, flags and version', function () {
        $group = ModifierGroup::factory()->create();
        $option = ModifierOption::query()->create([
            'modifier_group_id' => $group->id,
            'name' => 'Extra Shot',
        ])->fresh();

        expect($option->default_price_delta)->toBe('0.00')
            ->and($option->sort_order)->toBe(0)
            ->and($option->is_active)->toBeTrue()
            ->and($option->version)->toBe(0);
    });

    it('casts attributes to their native types', function () {
        $option = ModifierOption::factory()->create([
            'default_price_delta' => '5000.5',
            'sort_order' => 3,
            'is_active' => false,
            'version' => 2,
        ])->fresh();

        expect($option->default_price_delta)->toBe('5000.50')
            ->and($option->sort_order)->toBeInt()
            ->and($option->is_active)->toBeFalse()
            ->and($option->version)->toBeInt()->toBe(2);
    });

    it('hides soft-deleted options by default', function () {
        $option = ModifierOption::factory()->create();
        $option->delete();

        expect(ModifierOption::query()->find($option->id))->toBeNull()
            ->and(ModifierOption::withTrashed()->find($option->id))->not->toBeNull();
    });

    it('orders rows by sort_order through the ordered scope', function () {
        $group = ModifierGroup::factory()->create();
        $second = ModifierOption::factory()->create(['modifier_group_id' => $group->id, 'sort_order' => 2, 'name' => 'B']);
        $first = ModifierOption::factory()->create(['modifier_group_id' => $group->id, 'sort_order' => 1, 'name' => 'A']);
        $default = ModifierOption::factory()->create(['modifier_group_id' => $group->id, 'sort_order' => 0, 'name' => 'C']);

        expect(ModifierOption::query()->ordered()->pluck('id')->all())
            ->toBe([$default->id, $first->id, $second->id]);
    });

    it('links its group, rules and outlet settings', function () {
        $group = ModifierGroup::factory()->create();
        $option = ModifierOption::factory()->create(['modifier_group_id' => $group->id]);
        $rule = ModifierRecipeRule::factory()->create(['modifier_option_id' => $option->id]);
        $outlet = app(OutletContext::class)->outlet();
        $setting = OutletModifierOption::factory()->create([
            'outlet_id' => $outlet->id,
            'modifier_option_id' => $option->id,
        ]);

        expect($option->modifierGroup->is($group))->toBeTrue()
            ->and($option->rules->first()->is($rule))->toBeTrue()
            ->and($option->outletSettings->first()->is($setting))->toBeTrue();
    });

    it('scopes outlet settings to the outlet of the current request', function () {
        $option = ModifierOption::factory()->create();
        $currentOutlet = app(OutletContext::class)->outlet();
        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);

        $current = OutletModifierOption::factory()->create([
            'outlet_id' => $currentOutlet->id,
            'modifier_option_id' => $option->id,
            'price_delta' => '2000.00',
        ]);
        OutletModifierOption::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'modifier_option_id' => $option->id,
            'price_delta' => '5000.00',
        ]);

        $settings = $option->fresh()->outletSettings;

        expect($settings)->toHaveCount(1)
            ->and($settings->first()->is($current))->toBeTrue();
    });

    it('restricts hard-deleting a group that still has options', function () {
        $group = ModifierGroup::factory()->create();
        ModifierOption::factory()->create(['modifier_group_id' => $group->id]);

        expect(fn () => $group->forceDelete())->toThrow(QueryException::class);
    });

    it('restricts hard-deleting an option that still has rules', function () {
        $option = ModifierOption::factory()->create();
        $material = RawMaterial::factory()->create();
        ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            'target_raw_material_id' => $material->id,
        ]);

        expect(fn () => $option->forceDelete())->toThrow(QueryException::class);
    });

    it('restricts hard-deleting an option that still has outlet settings', function () {
        $option = ModifierOption::factory()->create();
        OutletModifierOption::factory()->create(['modifier_option_id' => $option->id]);

        expect(fn () => $option->forceDelete())->toThrow(QueryException::class);
    });
});
