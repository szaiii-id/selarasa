<?php

use App\Exceptions\UnitConversionNotAllowedException;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Services\UnitConversionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->service = app(UnitConversionService::class);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
    $this->milliliter = Unit::factory()->create(['code' => 'ML', 'dimension' => 'volume']);
    $this->piece = Unit::factory()->create(['code' => 'PCS', 'dimension' => 'count']);
    $this->kotak = Unit::factory()->create(['code' => 'KOTAK', 'dimension' => 'packaging']);
    $this->karton = Unit::factory()->create(['code' => 'KARTON', 'dimension' => 'packaging']);
    $this->kaleng = Unit::factory()->create(['code' => 'KALENG', 'dimension' => 'packaging']);

    $this->conversion = function (Unit $from, Unit $to, string $multiplier, ?RawMaterial $ingredient = null): UnitConversion {
        return UnitConversion::factory()->create([
            'ingredient_id' => $ingredient?->id,
            'from_unit_id' => $from->id,
            'to_unit_id' => $to->id,
            'multiplier' => $multiplier,
        ]);
    };
});

describe('factor resolution', function () {

    it('resolves a direct conversion in both directions', function () {
        ($this->conversion)($this->kilogram, $this->gram, '1000');

        expect($this->service->factor($this->kilogram, $this->gram))->toBe('1000')
            ->and($this->service->factor($this->gram, $this->kilogram))->toBe('0.001');
    });

    it('resolves a multi-hop chain', function () {
        $ingredient = RawMaterial::factory()->create();

        ($this->conversion)($this->karton, $this->kotak, '12');
        ($this->conversion)($this->kotak, $this->milliliter, '1000', $ingredient);

        expect($this->service->factor($this->karton, $this->milliliter, $ingredient->id))->toBe('12000');
    });

    it('multiplies chained factors exactly with bcmath', function () {
        ($this->conversion)($this->karton, $this->kotak, '12');
        ($this->conversion)($this->kotak, $this->piece, '12');

        expect($this->service->factor($this->karton, $this->piece))->toBe('144');
    });

    it('lets ingredient-specific rules override global rules for the same pair', function () {
        $ingredient = RawMaterial::factory()->create();

        ($this->conversion)($this->kotak, $this->piece, '12');
        ($this->conversion)($this->kotak, $this->piece, '10', $ingredient);

        expect($this->service->factor($this->kotak, $this->piece, $ingredient->id))->toBe('10')
            ->and($this->service->factor($this->kotak, $this->piece))->toBe('12');
    });

    it('returns one when source and target are the same unit', function () {
        expect($this->service->factor($this->kilogram, $this->kilogram))->toBe('1');
    });

    it('reports a clear error when no path exists', function () {
        expect(fn () => $this->service->factor($this->kotak, $this->kaleng))
            ->toThrow(UnitConversionNotAllowedException::class, 'No conversion path');
    });
});

describe('dimension rules', function () {

    it('rejects mass to volume without an ingredient context', function () {
        ($this->conversion)($this->kilogram, $this->milliliter, '1000');

        expect(fn () => $this->service->factor($this->kilogram, $this->milliliter))
            ->toThrow(UnitConversionNotAllowedException::class);
    });

    it('rejects a global mass to volume rule even for an ingredient', function () {
        $ingredient = RawMaterial::factory()->create();

        ($this->conversion)($this->kilogram, $this->milliliter, '1000');

        expect(fn () => $this->service->factor($this->kilogram, $this->milliliter, $ingredient->id))
            ->toThrow(UnitConversionNotAllowedException::class);
    });

    it('allows mass to volume through an ingredient-specific rule', function () {
        $ingredient = RawMaterial::factory()->create();

        ($this->conversion)($this->kilogram, $this->milliliter, '1000', $ingredient);

        expect($this->service->factor($this->kilogram, $this->milliliter, $ingredient->id))->toBe('1000')
            ->and($this->service->factor($this->milliliter, $this->kilogram, $ingredient->id))->toBe('0.001');
    });

    it('allows a chain that bridges dimensions with an ingredient rule', function () {
        $ingredient = RawMaterial::factory()->create();

        ($this->conversion)($this->kilogram, $this->gram, '1000');
        ($this->conversion)($this->gram, $this->milliliter, '1', $ingredient);

        expect($this->service->factor($this->kilogram, $this->milliliter, $ingredient->id))->toBe('1000');
    });

    it('rejects packaging to global units without an ingredient context', function () {
        ($this->conversion)($this->kotak, $this->gram, '500');

        expect(fn () => $this->service->factor($this->kotak, $this->gram))
            ->toThrow(UnitConversionNotAllowedException::class);
    });

    it('allows packaging to other dimensions for a specific ingredient', function () {
        $ingredient = RawMaterial::factory()->create();

        ($this->conversion)($this->kotak, $this->gram, '500', $ingredient);

        expect($this->service->factor($this->kotak, $this->gram, $ingredient->id))->toBe('500');
    });

    it('allows packaging and count to convert globally', function () {
        ($this->conversion)($this->kotak, $this->piece, '12');

        expect($this->service->factor($this->kotak, $this->piece))->toBe('12');
    });
});

describe('path summary', function () {

    it('describes every hop of the chain', function () {
        ($this->conversion)($this->karton, $this->kotak, '12');
        ($this->conversion)($this->kotak, $this->piece, '12');

        $path = $this->service->path($this->karton, $this->piece);

        expect($path)->toHaveCount(2)
            ->and($path[0]['from_unit_code'])->toBe('KARTON')
            ->and($path[0]['to_unit_code'])->toBe('KOTAK')
            ->and($path[0]['factor'])->toBe('12')
            ->and($path[1]['from_unit_code'])->toBe('KOTAK')
            ->and($path[1]['to_unit_code'])->toBe('PCS')
            ->and($path[1]['factor'])->toBe('12');
    });

    it('marks reverse hops with their applied factor', function () {
        ($this->conversion)($this->kilogram, $this->gram, '1000');

        $path = $this->service->path($this->gram, $this->kilogram);

        expect($path)->toHaveCount(1)
            ->and($path[0]['direction'])->toBe('reverse')
            ->and($path[0]['factor'])->toBe('0.001');
    });
});

describe('cycle detection', function () {

    it('detects the reverse edge of an existing conversion as a cycle', function () {
        ($this->conversion)($this->kilogram, $this->gram, '1000');

        expect(fn () => $this->service->assertNoCycle($this->gram->id, $this->kilogram->id, null))
            ->toThrow(UnitConversionNotAllowedException::class, 'cycle');
    });

    it('accepts an unrelated edge', function () {
        ($this->conversion)($this->kilogram, $this->gram, '1000');

        $this->service->assertNoCycle($this->kilogram->id, $this->kotak->id, null);

        expect(true)->toBeTrue();
    });

    it('detects a cycle spanning global and ingredient-specific rules', function () {
        $ingredient = RawMaterial::factory()->create();

        ($this->conversion)($this->kilogram, $this->gram, '1000');
        ($this->conversion)($this->gram, $this->kotak, '10', $ingredient);

        // Adding KOTAK -> KG globally closes KG -> G -> KOTAK -> KG for that ingredient.
        expect(fn () => $this->service->assertNoCycle($this->kotak->id, $this->kilogram->id, null))
            ->toThrow(UnitConversionNotAllowedException::class, 'cycle');
    });

    it('ignores the conversion being updated', function () {
        $existing = ($this->conversion)($this->kilogram, $this->gram, '1000');

        // Re-validating the same edge (e.g. multiplier change) must not see itself.
        $this->service->assertNoCycle($this->kilogram->id, $this->gram->id, null, $existing->id);

        expect(true)->toBeTrue();
    });
});

describe('path existence without one edge', function () {

    it('is true when another path still connects the units', function () {
        $direct = ($this->conversion)($this->karton, $this->gram, '1000');
        ($this->conversion)($this->karton, $this->kotak, '10');
        ($this->conversion)($this->kotak, $this->gram, '100');

        expect($this->service->hasPathWithout($this->karton, $this->gram, null, $direct->id))->toBeTrue();
    });

    it('is false when the excluded edge is the only path', function () {
        $only = ($this->conversion)($this->karton, $this->gram, '1000');

        expect($this->service->hasPathWithout($this->karton, $this->gram, null, $only->id))->toBeFalse();
    });

    it('is true for the same unit, with or without edges', function () {
        expect($this->service->hasPathWithout($this->gram, $this->gram, null, 999999))->toBeTrue();
    });

    it('respects ingredient scoping when excluding an edge', function () {
        $ingredient = RawMaterial::factory()->create();
        $other = RawMaterial::factory()->create();

        $scoped = UnitConversion::factory()->forIngredient($ingredient)->create([
            'from_unit_id' => $this->karton->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 900,
        ]);

        // The scoped edge is the only path for its own ingredient...
        expect($this->service->hasPathWithout($this->karton, $this->gram, $ingredient->id, $scoped->id))->toBeFalse();

        // ...while another ingredient has no path at all yet.
        expect($this->service->hasPathWithout($this->karton, $this->gram, $other->id, $scoped->id))->toBeFalse();

        // A global edge becomes the fallback once the scoped one is gone.
        ($this->conversion)($this->karton, $this->gram, '1000');

        expect($this->service->hasPathWithout($this->karton, $this->gram, $ingredient->id, $scoped->id))->toBeTrue()
            ->and($this->service->hasPathWithout($this->karton, $this->gram, $other->id, $scoped->id))->toBeTrue();
    });
});
