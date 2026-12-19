<?php

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_test',
    ]);

    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_test',
    ]);

    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_test',
    ]);

    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_test',
    ]);

    Cache::flush();

    $this->bahanPokok = RawMaterialCategory::factory()->create([
        'name' => 'Bahan Pokok',
        'description' => 'Kategori bahan pokok',
    ]);

    $this->beras = RawMaterial::factory()->create([
        'category_id' => $this->bahanPokok->id,
        'sku' => 'RM-0001-BRS',
        'name' => 'Beras Premium',
        'unit' => 'kg',
        'current_stock' => 100.00,
        'minimum_stock' => 20.00,
        'is_active' => true,
    ]);

    $this->gula = RawMaterial::factory()->create([
        'category_id' => $this->bahanPokok->id,
        'sku' => 'RM-0002-GLA',
        'name' => 'Gula Pasir',
        'unit' => 'kg',
        'current_stock' => 50.00,
        'minimum_stock' => 10.00,
        'is_active' => true,
    ]);

    $this->garam = RawMaterial::factory()->create([
        'category_id' => $this->bahanPokok->id,
        'sku' => 'RM-0003-GRM',
        'name' => 'Garam Halus',
        'unit' => 'gr',
        'current_stock' => 5.00,
        'minimum_stock' => 10.00,
        'is_active' => true,
    ]);
});

describe('Security & Authorization Testing', function () {

    it('prevents unauthenticated users from accessing movement endpoints', function () {
        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_UNAUTHORIZED);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Test',
        ])->assertStatus(Response::HTTP_UNAUTHORIZED);
    });

    it('prevents cashiers from accessing movement management', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_FORBIDDEN);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Cashier Test',
        ])->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('allows inventory to manage movements', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Inventory Test',
        ])->assertStatus(Response::HTTP_CREATED)
            ->assertJson([
                'data' => ['user_id' => $this->inventory->id],
            ]);
    });

    it('allows admin to manage movements', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Admin Test',
        ])->assertStatus(Response::HTTP_CREATED);
    });

    it('allows manager to manage movements', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_OK);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Manager Test',
        ])->assertStatus(Response::HTTP_CREATED);
    });

    it('prevents inactive users from accessing movement endpoints', function () {
        $inactiveAdmin = User::factory()->create([
            'role' => Role::Admin->value,
            'is_active' => false,
        ]);

        Sanctum::actingAs($inactiveAdmin);

        $this->getJson('/api/v1/backoffice/inventory/movements')
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('automatically uses authenticated user id for movement', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Test user id',
        ])->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('stock_movements', [
            'user_id' => $this->inventory->id,
            'raw_material_id' => $this->beras->id,
        ]);
    });

    it('ignores user_id provided in request body (uses authenticated user)', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Test',
            'user_id' => $this->admin->id,
        ])->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('stock_movements', [
            'raw_material_id' => $this->beras->id,
            'user_id' => $this->inventory->id,
        ]);

        $this->assertDatabaseMissing('stock_movements', [
            'raw_material_id' => $this->beras->id,
            'user_id' => $this->admin->id,
        ]);
    });
});

// ==========================================
// 3. DATA INTEGRITY & STATE TRANSITION
// ==========================================
