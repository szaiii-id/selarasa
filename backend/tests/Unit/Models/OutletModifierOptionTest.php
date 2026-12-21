<?php

use App\Models\ModifierOption;
use App\Models\Outlet;
use App\Models\OutletModifierOption;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('OutletModifierOption model', function () {

    it('enforces one setting per outlet and option', function () {
        $outlet = Outlet::factory()->create();
        $option = ModifierOption::factory()->create();
        OutletModifierOption::factory()->create([
            'outlet_id' => $outlet->id,
            'modifier_option_id' => $option->id,
        ]);

        expect(fn () => OutletModifierOption::factory()->create([
            'outlet_id' => $outlet->id,
            'modifier_option_id' => $option->id,
        ]))->toThrow(QueryException::class);
    });

    it('rejects a negative price delta', function () {
        expect(fn () => OutletModifierOption::factory()->create(['price_delta' => '-1.00']))
            ->toThrow(QueryException::class);
    });

    it('requires an explicit price delta', function () {
        expect(fn () => OutletModifierOption::factory()->create(['price_delta' => null]))
            ->toThrow(QueryException::class);
    });

    it('defaults availability and allows an unavailable reason', function () {
        $available = OutletModifierOption::factory()->create()->fresh();
        $unavailable = OutletModifierOption::factory()->create([
            'is_available' => false,
            'unavailable_reason' => 'Sold out',
        ])->fresh();

        expect($available->is_available)->toBeTrue()
            ->and($available->unavailable_reason)->toBeNull()
            ->and($unavailable->is_available)->toBeFalse()
            ->and($unavailable->unavailable_reason)->toBe('Sold out');
    });

    it('casts price delta to a two-decimal string', function () {
        $setting = OutletModifierOption::factory()->create(['price_delta' => '3500.5'])->fresh();

        expect($setting->price_delta)->toBe('3500.50');
    });

    it('links its outlet and modifier option', function () {
        $outlet = Outlet::factory()->create();
        $option = ModifierOption::factory()->create();
        $setting = OutletModifierOption::factory()->create([
            'outlet_id' => $outlet->id,
            'modifier_option_id' => $option->id,
        ]);

        expect($setting->outlet->is($outlet))->toBeTrue()
            ->and($setting->modifierOption->is($option))->toBeTrue()
            ->and($outlet->modifierOptions->first()->is($setting))->toBeTrue();
    });

    it('restricts deleting an outlet that still has outlet settings', function () {
        $outlet = Outlet::factory()->create();
        OutletModifierOption::factory()->create(['outlet_id' => $outlet->id]);

        expect(fn () => $outlet->delete())->toThrow(QueryException::class);
    });

    it('restricts hard-deleting an option that still has outlet settings', function () {
        $option = ModifierOption::factory()->create();
        OutletModifierOption::factory()->create(['modifier_option_id' => $option->id]);

        expect(fn () => $option->forceDelete())->toThrow(QueryException::class);
    });
});
