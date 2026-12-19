<?php

use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('UnitConversion model', function () {

    it('rejects a multiplier that is zero or negative', function (string $multiplier) {
        expect(fn () => UnitConversion::factory()->create(['multiplier' => $multiplier]))
            ->toThrow(QueryException::class);
    })->with(['0', '-5']);

    it('rejects a conversion whose source and target unit are the same', function () {
        $unit = Unit::factory()->create();

        expect(fn () => UnitConversion::factory()->create([
            'from_unit_id' => $unit->id,
            'to_unit_id' => $unit->id,
        ]))->toThrow(QueryException::class);
    });

    it('rejects two global conversions for the same unit pair', function () {
        $from = Unit::factory()->create();
        $to = Unit::factory()->create();

        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $from->id,
            'to_unit_id' => $to->id,
        ]);

        expect(fn () => UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $from->id,
            'to_unit_id' => $to->id,
        ]))->toThrow(QueryException::class);
    });

    it('allows a global and an ingredient-specific conversion for the same unit pair', function () {
        $from = Unit::factory()->create();
        $to = Unit::factory()->create();
        $ingredient = RawMaterial::factory()->create();

        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $from->id,
            'to_unit_id' => $to->id,
        ]);

        UnitConversion::factory()->create([
            'ingredient_id' => $ingredient->id,
            'from_unit_id' => $from->id,
            'to_unit_id' => $to->id,
        ]);

        expect(UnitConversion::count())->toBe(2);
    });

    it('rejects two ingredient-specific conversions for the same triple', function () {
        $ingredient = RawMaterial::factory()->create();
        $from = Unit::factory()->create();
        $to = Unit::factory()->create();

        UnitConversion::factory()->create([
            'ingredient_id' => $ingredient->id,
            'from_unit_id' => $from->id,
            'to_unit_id' => $to->id,
        ]);

        expect(fn () => UnitConversion::factory()->create([
            'ingredient_id' => $ingredient->id,
            'from_unit_id' => $from->id,
            'to_unit_id' => $to->id,
        ]))->toThrow(QueryException::class);
    });

    it('casts the multiplier to four decimal places', function () {
        $conversion = UnitConversion::factory()->create(['multiplier' => '12.5']);

        expect($conversion->fresh()->multiplier)->toBe('12.5000');
    });

    it('indexes both foreign key columns for restrict-delete checks', function () {
        expect(Schema::hasIndex('unit_conversions', 'unit_conversions_from_unit_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('unit_conversions', 'unit_conversions_to_unit_id_index'))->toBeTrue();
    });
});
