<?php

use App\Models\RawMaterial;
use App\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Re-run the unit-columns migration so a material created inside the test
    // goes through the same backfill production data went through. DDL is
    // transactional on PostgreSQL, so RefreshDatabase rolls this back.
    $this->rerunUnitColumnsMigration = function (): void {
        $migration = require database_path(
            'migrations/2026_12_19_000005_add_unit_columns_to_raw_materials.php'
        );

        $migration->down();
        $migration->up();
    };
});

describe('raw material unit columns migration', function () {

    it('backfills base_unit_id from the legacy unit column, case-insensitively', function () {
        $material = RawMaterial::factory()->create(['unit' => 'Kg']);

        ($this->rerunUnitColumnsMigration)();

        $kilogram = Unit::query()->where('code', 'KG')->first();

        expect($kilogram)->not->toBeNull()
            ->and($kilogram->dimension)->toBe('mass')
            ->and($material->fresh()->base_unit_id)->toBe($kilogram->id);
    });

    it('maps common unit names to the seeded unit codes', function () {
        $material = RawMaterial::factory()->create(['unit' => 'liter']);

        ($this->rerunUnitColumnsMigration)();

        $liter = Unit::query()->where('code', 'L')->first();

        expect($liter)->not->toBeNull()
            ->and($liter->dimension)->toBe('volume')
            ->and($material->fresh()->base_unit_id)->toBe($liter->id);
    });

    it('creates an unknown legacy unit as a count unit and logs a warning', function () {
        Log::spy();

        $material = RawMaterial::factory()->create(['unit' => 'sak']);

        ($this->rerunUnitColumnsMigration)();

        $sak = Unit::query()->where('code', 'SAK')->first();

        expect($sak)->not->toBeNull()
            ->and($sak->dimension)->toBe('count')
            ->and($material->fresh()->base_unit_id)->toBe($sak->id);

        Log::shouldHaveReceived('warning')->once();
    });

    it('keeps the legacy unit column untouched', function () {
        $material = RawMaterial::factory()->create(['unit' => 'kg']);

        ($this->rerunUnitColumnsMigration)();

        expect($material->fresh()->unit)->toBe('kg');
    });

    it('defaults yield_percent to 100.00', function () {
        $material = RawMaterial::factory()->create(['unit' => 'kg']);

        expect($material->fresh()->yield_percent)->toBe('100.00');
    });

    it('rejects a yield_percent outside the 0-100 range', function (string $yield) {
        $material = RawMaterial::factory()->create(['unit' => 'kg']);

        expect(fn () => $material->update(['yield_percent' => $yield]))
            ->toThrow(QueryException::class);
    })->with(['0', '100.01', '-5']);
});
