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

beforeEach(function () {
    $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->users = [
        'admin' => User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'admin_valuation']),
        'manager' => assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'manager_valuation']), $outlet),
        'inventory' => assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'username' => 'inventory_valuation']), $outlet),
        'cashier' => assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'cashier_valuation']), $outlet),
    ];

    $this->category = RawMaterialCategory::factory()->create();

    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'RM-VAL-001',
        'name' => 'Beras Valuasi',
        'unit' => 'kg',
        'current_stock' => '10',
        'minimum_stock' => '5',
    ]);

    OutletIngredient::factory()->create([
        'outlet_id' => $outlet->id,
        'raw_material_id' => $this->material->id,
        'stock_qty' => '10',
        'minimum_stock' => '5',
        'wac_unit_cost' => '12500',
        'inventory_value' => '125000',
        'needs_cost_baseline' => true,
    ]);
});

describe('material valuation fields per role', function () {

    it('exposes the valuation to admin', function () {
        Sanctum::actingAs($this->users['admin']);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.wac_unit_cost', '12500.0000')
            ->assertJsonPath('data.0.inventory_value', '125000.0000')
            ->assertJsonPath('data.0.needs_cost_baseline', true);
    });

    it('exposes the valuation to manager', function () {
        Sanctum::actingAs($this->users['manager']);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.wac_unit_cost', '12500.0000')
            ->assertJsonPath('data.inventory_value', '125000.0000')
            ->assertJsonPath('data.needs_cost_baseline', true);
    });

    it('hides the WAC and inventory value from the inventory role', function () {
        Sanctum::actingAs($this->users['inventory']);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.0.needs_cost_baseline', true)
            ->assertJsonMissingPath('data.0.wac_unit_cost')
            ->assertJsonMissingPath('data.0.inventory_value');

        expect($response->json('data.0'))->not->toHaveKey('wac_unit_cost')
            ->and($response->json('data.0'))->not->toHaveKey('inventory_value');
    });

    it('forbids cashiers from the material endpoints', function () {
        Sanctum::actingAs($this->users['cashier']);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('returns null valuation when the material has no outlet balance', function () {
        $other = RawMaterial::factory()->create(['category_id' => $this->category->id]);
        Sanctum::actingAs($this->users['admin']);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$other->id}")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonPath('data.wac_unit_cost', null)
            ->assertJsonPath('data.inventory_value', null)
            ->assertJsonPath('data.needs_cost_baseline', false);
    });
});
