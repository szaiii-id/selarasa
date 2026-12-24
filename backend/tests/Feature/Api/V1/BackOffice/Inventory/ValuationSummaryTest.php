<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_valuation',
    ]);
    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_valuation',
    ]);
    assignOutlet($this->manager);
    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_valuation',
    ]);
    assignOutlet($this->inventory);
    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_valuation',
    ]);
    assignOutlet($this->cashier);

    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $other = Outlet::factory()->create();

    OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => RawMaterial::factory()->create()->id,
        'stock_qty' => '10',
        'wac_unit_cost' => '15000',
        'inventory_value' => '150000',
        'needs_cost_baseline' => false,
    ]);

    OutletIngredient::factory()->create([
        'outlet_id' => $this->outlet->id,
        'raw_material_id' => RawMaterial::factory()->create()->id,
        'stock_qty' => '0',
        'wac_unit_cost' => '0',
        'inventory_value' => '0',
        'needs_cost_baseline' => true,
    ]);

    // Belongs to another outlet and must never leak into the summary.
    OutletIngredient::factory()->create([
        'outlet_id' => $other->id,
        'raw_material_id' => RawMaterial::factory()->create()->id,
        'stock_qty' => '100',
        'wac_unit_cost' => '9999',
        'inventory_value' => '999900',
    ]);
});

describe('inventory valuation summary', function () {

    it('sums the valuation of the default outlet only', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/valuation-summary')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.outlet_id', $this->outlet->id)
            ->assertJsonPath('data.outlet_code', Outlet::DEFAULT_CODE)
            ->assertJsonPath('data.total_inventory_value', '150000.0000')
            ->assertJsonPath('data.materials_count', 2)
            ->assertJsonPath('data.needs_cost_baseline_count', 1);
    });

    it('allows managers', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/backoffice/inventory/valuation-summary')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.total_inventory_value', '150000.0000');
    });

    it('forbids the inventory role and cashiers (DL-01)', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson('/api/v1/backoffice/inventory/valuation-summary')
            ->assertStatus(Response::HTTP_FORBIDDEN);

        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/backoffice/inventory/valuation-summary')
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });
});
