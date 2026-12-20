<?php

use App\Models\Unit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('Unit model', function () {

    it('enforces unique codes at the database level', function () {
        Unit::factory()->create(['code' => 'KG']);

        expect(fn () => Unit::factory()->create(['code' => 'KG']))
            ->toThrow(QueryException::class);
    });

    it('rejects a dimension outside the allowed list', function () {
        expect(fn () => Unit::factory()->create(['dimension' => 'weight']))
            ->toThrow(QueryException::class);
    });

    it('stores codes in uppercase', function () {
        $unit = Unit::factory()->create(['code' => 'liter']);

        expect($unit->fresh()->code)->toBe('LITER');
    });

    it('casts is_active to boolean', function () {
        $unit = Unit::factory()->create(['is_active' => true]);

        expect($unit->fresh()->is_active)->toBeTrue();
    });
});
