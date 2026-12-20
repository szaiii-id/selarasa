<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

/**
 * B-3: stock fields and low/out-of-stock filters must read the
 * outlet_ingredients row of the OutletContext outlet only. The legacy
 * raw_materials columns are a deprecated mirror and must never win.
 */
beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_outlet_isolation',
    ]);

    Sanctum::actingAs($this->admin);

    $this->outletA = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->outletB = Outlet::factory()->create(['code' => 'OUTLET-02']);

    // The legacy columns deliberately disagree with both balances: reading
    // them would make the material look empty at every outlet.
    $this->material = RawMaterial::factory()->create([
        'category_id' => RawMaterialCategory::factory()->create()->id,
        'sku' => 'RM-OUTLET-ISO-001',
        'name' => 'Beras Isolasi Outlet',
        'unit' => 'kg',
        'current_stock' => '0',
        'minimum_stock' => '0',
        'is_active' => true,
    ]);

    // Outlet A: healthy stock.
    OutletIngredient::factory()->create([
        'outlet_id' => $this->outletA->id,
        'raw_material_id' => $this->material->id,
        'stock_qty' => '10',
        'minimum_stock' => '5',
    ]);

    // Outlet B: empty stock, above the alert level.
    OutletIngredient::factory()->create([
        'outlet_id' => $this->outletB->id,
        'raw_material_id' => $this->material->id,
        'stock_qty' => '0',
        'minimum_stock' => '8',
    ]);

    $this->actAsOutlet = function (Outlet $outlet): void {
        config(['outlet.default_code' => $outlet->code]);
        app()->forgetScopedInstances();
    };
});

describe('stock isolation per outlet', function () {

    it('reads current_stock, minimum_stock and is_low_stock from the OutletContext outlet', function () {
        ($this->actAsOutlet)($this->outletA);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.current_stock', 10)
            ->assertJsonPath('data.0.minimum_stock', 5)
            ->assertJsonPath('data.0.is_low_stock', false);

        ($this->actAsOutlet)($this->outletB);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.current_stock', 0)
            ->assertJsonPath('data.minimum_stock', 8)
            ->assertJsonPath('data.is_low_stock', true);
    });

    it('filters low and out of stock from the OutletContext outlet only', function () {
        // Outlet A is healthy even though the legacy columns say 0/0.
        ($this->actAsOutlet)($this->outletA);

        $this->getJson('/api/v1/backoffice/inventory/materials?is_low_stock=1')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/backoffice/inventory/materials?is_out_of_stock=1')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(0, 'data');

        // Outlet B is empty, so both filters match it.
        ($this->actAsOutlet)($this->outletB);

        $this->getJson('/api/v1/backoffice/inventory/materials?is_low_stock=1')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->material->id);

        $this->getJson('/api/v1/backoffice/inventory/materials?is_out_of_stock=1')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->material->id);
    });
});
