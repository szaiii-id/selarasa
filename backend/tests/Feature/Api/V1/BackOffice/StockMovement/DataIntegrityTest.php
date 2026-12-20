<?php

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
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

    foreach ([$this->beras, $this->gula, $this->garam] as $material) {
        seedOutletBalance($material);
    }
});

describe('Data Integrity & State Transition', function () {

    it('successfully increases stock with IN movement', function () {
        Sanctum::actingAs($this->admin);

        $originalStock = $this->beras->current_stock;

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Pembelian',
        ])->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => $originalStock + 50,
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'balance_before' => $originalStock,
            'balance_after' => $originalStock + 50,
        ]);
    });

    it('successfully decreases stock with OUT movement', function () {
        Sanctum::actingAs($this->admin);

        $originalStock = $this->beras->current_stock;

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'OUT',
            'quantity' => 30,
            'reason' => 'Pemakaian',
        ])->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => $originalStock - 30,
        ]);

        $this->assertDatabaseHas('stock_movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'OUT',
            'quantity' => -30,
            'balance_after' => $originalStock - 30,
        ]);
    });

    // FIX: negative quantity for IN is INVALID (gt:0 rule)
    // Test name changed to reflect the actual behavior
    it('rejects IN movement with negative quantity (gt:0 rule)', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => -50,
            'reason' => 'Test negative IN rejected',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['quantity']);

        // Verify stock was NOT changed
        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => 100.00,
        ]);
    });

    // FIX: negative quantity for OUT is INVALID (gt:0 rule)
    // Test name changed to reflect the actual behavior
    it('rejects OUT movement with negative quantity (gt:0 rule)', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'OUT',
            'quantity' => -30,
            'reason' => 'Test negative OUT rejected',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['quantity']);

        // Verify stock was NOT changed
        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => 100.00,
        ]);
    });

    it('allows ADJUSTMENT with positive value', function () {
        Sanctum::actingAs($this->admin);

        $originalStock = $this->beras->current_stock;

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'ADJUSTMENT',
            'quantity' => 10,
            'reason' => 'Koreksi positif',
        ])->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => $originalStock + 10,
        ]);
    });

    it('allows ADJUSTMENT with negative value', function () {
        Sanctum::actingAs($this->admin);

        $originalStock = $this->beras->current_stock;

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'ADJUSTMENT',
            'quantity' => -10,
            'reason' => 'Koreksi negatif',
        ])->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => $originalStock - 10,
        ]);
    });

    it('prevents negative stock with OUT movement', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'OUT',
            'quantity' => 99999,
            'reason' => 'Test insufficient stock',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => 100.00,
        ]);
    });

    it('prevents negative stock with ADJUSTMENT', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'ADJUSTMENT',
            'quantity' => -99999,
            'reason' => 'Test negative adjustment',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('allows OUT movement equal to current stock (boundary)', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'OUT',
            'quantity' => 100,
            'reason' => 'Boundary test',
        ])->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => 0,
        ]);
    });

    it('records movement with immutable audit trail (created_at only)', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Audit test',
        ])->assertStatus(Response::HTTP_CREATED);

        $movement = StockMovement::where('raw_material_id', $this->beras->id)
            ->latest()
            ->first();

        expect($movement->created_at)->not->toBeNull();
        expect($movement->updated_at)->toBeNull();
    });

    it('rolls back stock update when business rule fails mid-transaction', function () {
        Sanctum::actingAs($this->admin);

        $originalStock = $this->beras->current_stock;

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'OUT',
            'quantity' => 99999,
            'reason' => 'Trigger rollback',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => $originalStock,
        ]);

        expect(
            StockMovement::where('raw_material_id', $this->beras->id)->count()
        )->toBe(0);
    });
});

// ==========================================
// 4. NON-IDEMPOTENT BY DESIGN (AUDIT TRAIL)
// ==========================================
