<?php

use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use App\Models\RawMaterial;
use App\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('ModifierRecipeRule model', function () {

    it('enforces one rule per option and target material', function () {
        $option = ModifierOption::factory()->create();
        $material = RawMaterial::factory()->create();
        ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            'target_raw_material_id' => $material->id,
        ]);

        expect(fn () => ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            'target_raw_material_id' => $material->id,
        ]))->toThrow(QueryException::class);
    });

    it('allows the same target material across different options', function () {
        $material = RawMaterial::factory()->create();
        ModifierRecipeRule::factory()->create(['target_raw_material_id' => $material->id]);

        expect(ModifierRecipeRule::factory()->create(['target_raw_material_id' => $material->id]))
            ->toBeInstanceOf(ModifierRecipeRule::class);
    });

    it('rejects an unknown action at the database level', function () {
        expect(fn () => ModifierRecipeRule::factory()->create(['action' => 'INVALID']))
            ->toThrow(QueryException::class);
    });

    it('rejects REMOVE with a replacement material', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'REMOVE',
            'replacement_raw_material_id' => RawMaterial::factory(),
        ]))->toThrow(QueryException::class);
    });

    it('rejects REMOVE with a quantity', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'REMOVE',
            'qty' => '10.0000',
        ]))->toThrow(QueryException::class);
    });

    it('rejects REMOVE with a unit', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'REMOVE',
            'unit_id' => Unit::factory(),
        ]))->toThrow(QueryException::class);
    });

    it('rejects REPLACE without a replacement material', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'REPLACE',
            'replacement_raw_material_id' => null,
        ]))->toThrow(QueryException::class);
    });

    it('rejects REPLACE that targets the material it replaces', function () {
        $material = RawMaterial::factory()->create();

        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'REPLACE',
            'target_raw_material_id' => $material->id,
            'replacement_raw_material_id' => $material->id,
        ]))->toThrow(QueryException::class);
    });

    it('accepts REPLACE that inherits quantity or specifies quantity and unit together', function () {
        $inherited = ModifierRecipeRule::factory()->create([
            'action' => 'REPLACE',
            'replacement_raw_material_id' => RawMaterial::factory(),
            'qty' => null,
            'unit_id' => null,
        ]);

        $explicit = ModifierRecipeRule::factory()->create([
            'action' => 'REPLACE',
            'replacement_raw_material_id' => RawMaterial::factory(),
            'qty' => '200.0000',
            'unit_id' => Unit::factory(),
        ]);

        expect($inherited->qty)->toBeNull()
            ->and($inherited->unit_id)->toBeNull()
            ->and($explicit->qty)->toBe('200.0000')
            ->and($explicit->unit_id)->toBeInt();
    });

    it('rejects REPLACE with a quantity but no unit', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'REPLACE',
            'replacement_raw_material_id' => RawMaterial::factory(),
            'qty' => '200.0000',
            'unit_id' => null,
        ]))->toThrow(QueryException::class);
    });

    it('rejects REPLACE with a unit but no quantity', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'REPLACE',
            'replacement_raw_material_id' => RawMaterial::factory(),
            'qty' => null,
            'unit_id' => Unit::factory(),
        ]))->toThrow(QueryException::class);
    });

    it('accepts SCALE with a positive quantity', function () {
        $rule = ModifierRecipeRule::factory()->create([
            'action' => 'SCALE',
            'qty' => '0.5000',
        ]);

        expect($rule->qty)->toBe('0.5000')
            ->and($rule->unit_id)->toBeNull()
            ->and($rule->replacement_raw_material_id)->toBeNull();
    });

    it('rejects SCALE with a zero quantity', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'SCALE',
            'qty' => '0.0000',
        ]))->toThrow(QueryException::class);
    });

    it('rejects SCALE with a negative quantity', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'SCALE',
            'qty' => '-0.5000',
        ]))->toThrow(QueryException::class);
    });

    it('rejects SCALE with a unit', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'SCALE',
            'qty' => '0.5000',
            'unit_id' => Unit::factory(),
        ]))->toThrow(QueryException::class);
    });

    it('rejects SCALE with a replacement material', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'SCALE',
            'qty' => '0.5000',
            'replacement_raw_material_id' => RawMaterial::factory(),
        ]))->toThrow(QueryException::class);
    });

    it('accepts ADD with a positive quantity and unit', function () {
        $rule = ModifierRecipeRule::factory()->create([
            'action' => 'ADD',
            'qty' => '18.0000',
            'unit_id' => Unit::factory(),
        ]);

        expect($rule->qty)->toBe('18.0000')
            ->and($rule->unit_id)->toBeInt()
            ->and($rule->replacement_raw_material_id)->toBeNull();
    });

    it('rejects ADD without a unit', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'ADD',
            'qty' => '18.0000',
            'unit_id' => null,
        ]))->toThrow(QueryException::class);
    });

    it('rejects ADD without a quantity', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'ADD',
            'qty' => null,
            'unit_id' => Unit::factory(),
        ]))->toThrow(QueryException::class);
    });

    it('rejects ADD with a zero quantity', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'ADD',
            'qty' => '0.0000',
            'unit_id' => Unit::factory(),
        ]))->toThrow(QueryException::class);
    });

    it('rejects ADD with a replacement material', function () {
        expect(fn () => ModifierRecipeRule::factory()->create([
            'action' => 'ADD',
            'qty' => '18.0000',
            'unit_id' => Unit::factory(),
            'replacement_raw_material_id' => RawMaterial::factory(),
        ]))->toThrow(QueryException::class);
    });

    it('links its option, target, replacement and unit', function () {
        $option = ModifierOption::factory()->create();
        $target = RawMaterial::factory()->create();
        $replacement = RawMaterial::factory()->create();
        $unit = Unit::factory()->create();

        $rule = ModifierRecipeRule::factory()->create([
            'modifier_option_id' => $option->id,
            'action' => 'REPLACE',
            'target_raw_material_id' => $target->id,
            'replacement_raw_material_id' => $replacement->id,
            'qty' => '200.0000',
            'unit_id' => $unit->id,
        ]);

        expect($rule->modifierOption->is($option))->toBeTrue()
            ->and($rule->targetRawMaterial->is($target))->toBeTrue()
            ->and($rule->replacementRawMaterial->is($replacement))->toBeTrue()
            ->and($rule->unit->is($unit))->toBeTrue()
            ->and($target->targetModifierRules->first()->is($rule))->toBeTrue()
            ->and($replacement->replacementModifierRules->first()->is($rule))->toBeTrue()
            ->and($unit->modifierRules->first()->is($rule))->toBeTrue();
    });

    it('restricts deleting a target material referenced by a rule', function () {
        $target = RawMaterial::factory()->create();
        ModifierRecipeRule::factory()->create(['target_raw_material_id' => $target->id]);

        expect(fn () => $target->forceDelete())->toThrow(QueryException::class);
    });

    it('restricts deleting a replacement material referenced by a rule', function () {
        $replacement = RawMaterial::factory()->create();
        ModifierRecipeRule::factory()->create([
            'action' => 'REPLACE',
            'replacement_raw_material_id' => $replacement->id,
        ]);

        expect(fn () => $replacement->forceDelete())->toThrow(QueryException::class);
    });

    it('restricts deleting a unit referenced by a rule', function () {
        $unit = Unit::factory()->create();
        ModifierRecipeRule::factory()->create([
            'action' => 'ADD',
            'qty' => '10.0000',
            'unit_id' => $unit->id,
        ]);

        expect(fn () => $unit->delete())->toThrow(QueryException::class);
    });

    it('restricts hard-deleting an option referenced by a rule', function () {
        $option = ModifierOption::factory()->create();
        ModifierRecipeRule::factory()->create(['modifier_option_id' => $option->id]);

        expect(fn () => $option->forceDelete())->toThrow(QueryException::class);
    });
});
