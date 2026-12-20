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

describe('Non-Idempotent By Design (Audit Trail)', function () {

    it('creates separate movements for repeated identical requests', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Repeated request',
        ];

        $this->postJson('/api/v1/backoffice/inventory/movements', $payload)
            ->assertStatus(Response::HTTP_CREATED);

        $this->postJson('/api/v1/backoffice/inventory/movements', $payload)
            ->assertStatus(Response::HTTP_CREATED);

        $movements = StockMovement::where('raw_material_id', $this->beras->id)
            ->where('movement_type', 'IN')
            ->where('quantity', 50)
            ->get();

        expect($movements->count())->toBe(2);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => 200.00,
        ]);
    });

    it('returns 422 when creating movement with non-existent material', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => 99999,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Non-existent material',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['raw_material_id']);
    });

    it('returns 422 when material is inactive (FormRequest blocks before service)', function () {
        $inactiveMaterial = RawMaterial::factory()->create([
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-INACTIVE',
            'name' => 'Beras Basi',
            'unit' => 'kg',
            'current_stock' => 50.00,
            'minimum_stock' => 10.00,
            'is_active' => false,
        ]);

        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $inactiveMaterial->id,
            'movement_type' => 'IN',
            'quantity' => 10,
            'reason' => 'Test inactive',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['raw_material_id']);
    });

    it('returns 422 when material is soft-deleted', function () {
        $softDeleted = RawMaterial::factory()->create([
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-DELETED',
            'name' => 'Beras Deleted',
            'unit' => 'kg',
            'current_stock' => 50.00,
            'minimum_stock' => 10.00,
            'is_active' => true,
        ]);

        $softDeleted->delete();

        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $softDeleted->id,
            'movement_type' => 'IN',
            'quantity' => 10,
            'reason' => 'Test soft-deleted',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['raw_material_id']);
    });
});

// ==========================================
// 5. ERROR HANDLING & VALIDATION
// ==========================================
