<?php

use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
});

function createOutletBalanceForReconcileTest(Outlet $outlet, array $attributes = []): OutletIngredient
{
    return OutletIngredient::factory()->create([
        'outlet_id' => $outlet->id,
        'raw_material_id' => RawMaterial::factory()->create()->id,
        'stock_qty' => '10',
        'wac_unit_cost' => '15000',
        'inventory_value' => '150000',
        ...$attributes,
    ]);
}

describe('inventory:reconcile-valuation', function () {

    it('succeeds when every valued balance is consistent', function () {
        createOutletBalanceForReconcileTest($this->outlet);

        $this->artisan('inventory:reconcile-valuation')
            ->expectsOutputToContain('Inventory valuation is consistent')
            ->assertSuccessful();
    });

    it('fails and reports a drifted balance', function () {
        $drifted = createOutletBalanceForReconcileTest($this->outlet, [
            'stock_qty' => '10',
            'wac_unit_cost' => '15000',
            'inventory_value' => '149990',
        ]);

        $this->artisan('inventory:reconcile-valuation')
            ->expectsOutputToContain($drifted->rawMaterial->sku)
            ->assertFailed();
    });

    it('accepts the rounding drift of a non-terminating WAC', function () {
        // 150 x 10.6667 = 1.600.005, while the value keeps the exact 1.600.000.
        createOutletBalanceForReconcileTest($this->outlet, [
            'stock_qty' => '150',
            'wac_unit_cost' => '10666.6667',
            'inventory_value' => '1600000',
        ]);

        $this->artisan('inventory:reconcile-valuation')
            ->expectsOutputToContain('Inventory valuation is consistent')
            ->assertSuccessful();
    });

    it('still fails just outside the rounding tolerance', function () {
        createOutletBalanceForReconcileTest($this->outlet, [
            'stock_qty' => '10',
            'wac_unit_cost' => '15000',
            'inventory_value' => '149999.4',
        ]);

        $this->artisan('inventory:reconcile-valuation')->assertFailed();
    });

    it('skips zero-stock balances', function () {
        createOutletBalanceForReconcileTest($this->outlet, [
            'stock_qty' => '0',
            'wac_unit_cost' => '999',
            'inventory_value' => '0',
        ]);

        $this->artisan('inventory:reconcile-valuation')
            ->expectsOutputToContain('No outlet balance with stock > 0 to check.')
            ->assertSuccessful();
    });

    it('can be limited to one outlet', function () {
        $other = Outlet::factory()->create();
        createOutletBalanceForReconcileTest($this->outlet);
        createOutletBalanceForReconcileTest($other, ['inventory_value' => '1']);

        $this->artisan('inventory:reconcile-valuation', ['--outlet' => $this->outlet->code])
            ->expectsOutputToContain('Inventory valuation is consistent')
            ->assertSuccessful();

        $this->artisan('inventory:reconcile-valuation', ['--outlet' => $other->code])
            ->assertFailed();
    });
});
