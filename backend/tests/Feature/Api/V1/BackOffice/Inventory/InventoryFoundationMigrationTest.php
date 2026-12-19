<?php

use App\Models\InventorySetting;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Re-run the outlet-ingredients migration so materials created inside the
    // test go through the same backfill production data went through. DDL is
    // transactional on PostgreSQL, so RefreshDatabase rolls this back.
    $this->rerunOutletIngredientsMigration = function (): void {
        $migration = require database_path(
            'migrations/2026_12_19_000008_create_outlet_ingredients_table.php'
        );

        $migration->down();
        $migration->up();
    };
});

describe('inventory foundation', function () {

    it('creates the default outlet with the Makassar timezone', function () {
        $outlet = Outlet::query()->where('code', 'OUTLET-01')->first();

        expect($outlet)->not->toBeNull()
            ->and($outlet->timezone)->toBe('Asia/Makassar')
            ->and($outlet->is_active)->toBeTrue();
    });

    it('creates the default cost variance threshold setting', function () {
        $outlet = Outlet::query()->where('code', 'OUTLET-01')->firstOrFail();

        $setting = InventorySetting::query()->where('outlet_id', $outlet->id)->first();

        expect($setting)->not->toBeNull()
            ->and($setting->cost_variance_threshold_percent)->toBe('30.00');
    });

    it('backfills outlet balances from raw materials', function () {
        $materialA = RawMaterial::factory()->create([
            'current_stock' => '100.50',
            'minimum_stock' => '20.00',
        ]);
        $materialB = RawMaterial::factory()->create([
            'current_stock' => '50.0000',
            'minimum_stock' => '10.00',
        ]);
        $materialC = RawMaterial::factory()->create([
            'current_stock' => '0',
            'minimum_stock' => '5.00',
        ]);
        $softDeleted = RawMaterial::factory()->create(['current_stock' => '7.25']);
        $softDeleted->delete();

        ($this->rerunOutletIngredientsMigration)();

        $outlet = Outlet::query()->where('code', 'OUTLET-01')->firstOrFail();

        expect(bccomp((string) OutletIngredient::query()->sum('stock_qty'), (string) RawMaterial::withTrashed()->sum('current_stock'), 4))
            ->toBe(0);

        foreach ([$materialA, $materialB, $materialC, $softDeleted] as $material) {
            $balance = OutletIngredient::query()
                ->where('outlet_id', $outlet->id)
                ->where('raw_material_id', $material->id)
                ->first();

            expect($balance)->not->toBeNull()
                ->and(bccomp($balance->stock_qty, (string) $material->current_stock, 4))->toBe(0)
                ->and(bccomp($balance->minimum_stock, (string) $material->minimum_stock, 4))->toBe(0)
                ->and(bccomp($balance->wac_unit_cost, '0', 4))->toBe(0)
                ->and(bccomp($balance->inventory_value, '0', 4))->toBe(0)
                ->and($balance->needs_cost_baseline)->toBe(bccomp((string) $material->current_stock, '0', 4) > 0);
        }
    });

    it('allows only one balance row per outlet and material', function () {
        $outlet = Outlet::query()->where('code', 'OUTLET-01')->firstOrFail();
        $material = RawMaterial::factory()->create();

        OutletIngredient::factory()->create([
            'outlet_id' => $outlet->id,
            'raw_material_id' => $material->id,
        ]);

        expect(fn () => OutletIngredient::factory()->create([
            'outlet_id' => $outlet->id,
            'raw_material_id' => $material->id,
        ]))->toThrow(QueryException::class);
    });

    it('rejects negative balances or values at the database level', function (array $attributes) {
        $outlet = Outlet::query()->where('code', 'OUTLET-01')->firstOrFail();
        $material = RawMaterial::factory()->create();

        expect(fn () => OutletIngredient::factory()->create([
            'outlet_id' => $outlet->id,
            'raw_material_id' => $material->id,
            ...$attributes,
        ]))->toThrow(QueryException::class);
    })->with([
        'negative stock' => [['stock_qty' => '-1']],
        'negative wac' => [['wac_unit_cost' => '-1']],
        'negative value' => [['inventory_value' => '-1']],
        'negative minimum' => [['minimum_stock' => '-1']],
    ]);
});
