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
    // Create users with different roles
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

    // Clear cache before each test
    Cache::flush();

    // Create test categories
    $this->bahanPokok = RawMaterialCategory::factory()->create([
        'name' => 'Bahan Pokok',
        'description' => 'Kategori bahan pokok',
    ]);

    $this->bumbuDapur = RawMaterialCategory::factory()->create([
        'name' => 'Bumbu Dapur',
        'description' => 'Kategori bumbu dapur',
    ]);

    // Create test materials
    $this->beras = RawMaterial::factory()->create([
        'category_id' => $this->bahanPokok->id,
        'sku' => 'RM-0001-BRS',
        'name' => 'Beras Premium',
        'unit' => 'kg',
        'current_stock' => 100.50,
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
        'category_id' => $this->bumbuDapur->id,
        'sku' => 'RM-0003-GRM',
        'name' => 'Garam Halus',
        'unit' => 'gr',
        'current_stock' => 5.00,
        'minimum_stock' => 10.00,
        'is_active' => true,
    ]);
});

describe('Data Integrity & State Transition', function () {
    it('successfully creates material with current_stock forced to zero', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-FORCE-ZERO',
            'name' => 'Force Zero Material',
            'unit' => 'kg',
            'minimum_stock' => 10.00,
            'current_stock' => 999, // Should be overridden to 0
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', $payload);

        $response->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('raw_materials', [
            'sku' => 'RM-FORCE-ZERO',
            'current_stock' => 0,
        ]);
    });

    it('successfully updates material without changing current_stock', function () {
        Sanctum::actingAs($this->admin);

        $originalStock = $this->beras->current_stock;

        $payload = [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-0001-BRS',
            'name' => 'Beras Premium Updated',
            'unit' => 'kg',
            'minimum_stock' => 25.00,
            'current_stock' => 999, // Should be ignored
            'is_active' => true,
        ];

        $response = $this->putJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}", $payload);

        $response->assertStatus(Response::HTTP_OK);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'current_stock' => $originalStock,
        ]);
    });

    it('successfully transitions material from active to inactive', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-0001-BRS',
            'name' => 'Beras Premium',
            'unit' => 'kg',
            'minimum_stock' => 20.00,
            'is_active' => false,
        ];

        $response = $this->putJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}", $payload);

        $response->assertStatus(Response::HTTP_OK);

        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'is_active' => false,
        ]);
    });

    it('enforces unique SKU constraints', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-0001-BRS', // Already exists
            'name' => 'Duplicate SKU',
            'unit' => 'kg',
            'minimum_stock' => 10.00,
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['sku']);
    });

    it('allows updating material with same SKU (no unique violation)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->putJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}", [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-0001-BRS', // Same SKU
            'name' => 'Updated Name',
            'unit' => 'kg',
            'minimum_stock' => 20.00,
        ]);

        $response->assertStatus(Response::HTTP_OK);
    });

    it('rejects material creation with soft-deleted category', function () {
        Sanctum::actingAs($this->admin);

        // Soft delete the category
        $this->bumbuDapur->delete();

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'category_id' => $this->bumbuDapur->id,
            'sku' => 'RM-DELETED-CAT',
            'name' => 'Deleted Category Material',
            'unit' => 'kg',
            'minimum_stock' => 10.00,
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['category_id']);

        // Verify category is still soft-deleted
        $this->assertSoftDeleted('raw_material_categories', [
            'id' => $this->bumbuDapur->id,
        ]);
    });
});

// ==========================================
// 4. IDEMPOTENCY TESTING
// ==========================================
