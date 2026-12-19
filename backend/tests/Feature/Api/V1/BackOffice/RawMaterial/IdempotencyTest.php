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

describe('Idempotency Testing', function () {
    it('successfully updates material multiple times with same data', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-0001-BRS',
            'name' => 'Beras Premium',
            'unit' => 'kg',
            'minimum_stock' => 20.00,
            'is_active' => true,
        ];

        // Update twice with same data
        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}", $payload)
            ->assertStatus(Response::HTTP_OK);

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}", $payload)
            ->assertStatus(Response::HTTP_OK);

        // Verify only one material exists with this SKU
        expect(RawMaterial::where('sku', 'RM-0001-BRS')->count())->toBe(1);
    });

    it('returns 404 when updating non-existent material', function () {
        Sanctum::actingAs($this->admin);

        $nonExistentId = 99999;

        $this->putJson("/api/v1/backoffice/inventory/materials/{$nonExistentId}", [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-NONEXISTENT',
            'name' => 'Non-existent',
            'unit' => 'kg',
            'minimum_stock' => 10.00,
        ])->assertStatus(Response::HTTP_NOT_FOUND);
    });

    it('returns 404 when showing non-existent material', function () {
        Sanctum::actingAs($this->admin);

        $nonExistentId = 99999;

        $this->getJson("/api/v1/backoffice/inventory/materials/{$nonExistentId}")
            ->assertStatus(Response::HTTP_NOT_FOUND);
    });

    it('returns 404 or 405 when attempting to delete via API (destroy excluded)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->deleteJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}");

        expect(in_array($response->status(), [
            Response::HTTP_NOT_FOUND,
            Response::HTTP_METHOD_NOT_ALLOWED,
        ]))->toBeTrue();

        // Verify material still exists
        $this->assertDatabaseHas('raw_materials', [
            'id' => $this->beras->id,
            'deleted_at' => null,
        ]);
    });
});

// ==========================================
// 5. ERROR HANDLING & VALIDATION
// ==========================================
