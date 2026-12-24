<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_cost_history',
    ]);
    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_cost_history',
    ]);
    assignOutlet($this->manager);
    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_cost_history',
    ]);
    assignOutlet($this->inventory);
    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_cost_history',
    ]);
    assignOutlet($this->cashier);

    $this->material = RawMaterial::factory()->create([
        'category_id' => RawMaterialCategory::factory()->create()->id,
    ]);
    $this->otherMaterial = RawMaterial::factory()->create([
        'category_id' => RawMaterialCategory::factory()->create()->id,
    ]);
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    $this->older = StockMovement::factory()->create([
        'raw_material_id' => $this->material->id,
        'outlet_id' => $this->outlet->id,
        'movement_type' => 'PURCHASE_IN',
        'qty_delta' => '10',
        'net_total_cost' => '150000',
        'unit_cost_snapshot' => '15000',
        'wac_before' => '0',
        'wac_after' => '15000',
        'value_before' => '0',
        'value_delta' => '150000',
        'value_after' => '150000',
        'cost_source' => 'purchase',
        'created_at' => now()->subDays(3),
    ]);

    $this->newer = StockMovement::factory()->create([
        'raw_material_id' => $this->material->id,
        'outlet_id' => $this->outlet->id,
        'movement_type' => 'MANUAL_OUT',
        'qty_delta' => '-4',
        'wac_before' => '15000',
        'wac_after' => '15000',
        'value_before' => '150000',
        'value_delta' => '-60000',
        'value_after' => '90000',
        'cost_source' => 'wac',
        'created_at' => now()->subDay(),
    ]);

    StockMovement::factory()->create([
        'raw_material_id' => $this->otherMaterial->id,
        'outlet_id' => $this->outlet->id,
        'movement_type' => 'PURCHASE_IN',
        'created_at' => now(),
    ]);
});

describe('material cost history', function () {

    it('returns the cost trail of one material, newest first', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $this->newer->id)
            ->assertJsonPath('data.1.id', $this->older->id)
            ->assertJsonPath('data.1.movement_type', 'PURCHASE_IN')
            ->assertJsonPath('data.1.unit_cost_snapshot', '15000.0000')
            ->assertJsonPath('data.1.wac_after', '15000.0000')
            ->assertJsonPath('data.1.value_after', '150000.0000');
    });

    it('allows managers to read the cost history', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history")
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(2, 'data');
    });

    it('forbids the inventory role and cashiers', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history")
            ->assertStatus(Response::HTTP_FORBIDDEN);

        Sanctum::actingAs($this->cashier);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history")
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('filters by date range', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson(
            "/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history".
            '?start_date='.now()->subDays(2)->toDateString().
            '&end_date='.now()->toDateString()
        )
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->newer->id);
    });

    it('paginates the trail', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson(
            "/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history?per_page=1"
        )
            ->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);
    });

    it('rejects an invalid date range', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson(
            "/api/v1/backoffice/inventory/materials/{$this->material->id}/cost-history".
            '?start_date=2026-12-10&end_date=2026-12-01'
        )
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['end_date']);
    });

    it('returns 404 for an unknown material', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/materials/999999/cost-history')
            ->assertStatus(Response::HTTP_NOT_FOUND);
    });
});
