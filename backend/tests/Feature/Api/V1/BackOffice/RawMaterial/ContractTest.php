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

    // The API reads stock from the per-outlet balance, never from the legacy
    // material columns.
    foreach ([$this->beras, $this->gula, $this->garam] as $material) {
        seedOutletBalance($material);
    }
});

describe('API Contract Testing', function () {
    it('returns correct JSON schema structure for material list', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials');

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'category_id',
                        'sku',
                        'name',
                        'unit',
                        'current_stock',
                        'minimum_stock',
                        'is_active',
                        'is_low_stock',
                        'category' => [
                            'id',
                            'name',
                            'description',
                        ],
                        'created_at',
                        'updated_at',
                    ],
                ],
                'links',
                'meta',
            ]);
    });

    it('returns correct JSON format when creating a material', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-NEW-001',
            'name' => 'Tepung Terigu',
            'unit' => 'kg',
            'minimum_stock' => 15.00,
            'is_active' => true,
        ];

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', $payload);

        $response->assertStatus(Response::HTTP_CREATED)
            ->assertJsonStructure([
                'message',
                'data' => [
                    'id',
                    'category_id',
                    'sku',
                    'name',
                    'unit',
                    'current_stock',
                    'minimum_stock',
                    'is_active',
                    'is_low_stock',
                    'category',
                    'created_at',
                    'updated_at',
                ],
            ])
            ->assertJson([
                'message' => 'Raw material registered successfully. Current stock is 0.',
                'data' => [
                    'sku' => 'RM-NEW-001',
                    'name' => 'Tepung Terigu',
                    'unit' => 'kg',
                    'current_stock' => 0,
                    'minimum_stock' => 15.00,
                    'is_active' => true,
                ],
            ]);
    });

    it('returns correct schema for material detail', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}");

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'category_id',
                    'sku',
                    'name',
                    'unit',
                    'current_stock',
                    'minimum_stock',
                    'is_active',
                    'is_low_stock',
                    'category' => [
                        'id',
                        'name',
                        'description',
                    ],
                    'created_at',
                    'updated_at',
                ],
            ]);
    });

    it('returns correct schema when updating a material', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-0001-BRS',
            'name' => 'Beras Premium Updated',
            'unit' => 'kg',
            'minimum_stock' => 25.00,
            'is_active' => true,
        ];

        $response = $this->putJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}", $payload);

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonStructure([
                'message',
                'data' => [
                    'id',
                    'category_id',
                    'sku',
                    'name',
                    'unit',
                    'current_stock',
                    'minimum_stock',
                    'is_active',
                    'is_low_stock',
                    'category',
                    'created_at',
                    'updated_at',
                ],
            ])
            ->assertJson([
                'message' => 'Raw material profile updated successfully.',
                'data' => [
                    'name' => 'Beras Premium Updated',
                    'minimum_stock' => 25.00,
                ],
            ]);
    });

    it('returns correct is_low_stock flag when stock is below minimum', function () {
        Sanctum::actingAs($this->admin);

        // Garam has current_stock = 5 and minimum_stock = 10
        $response = $this->getJson("/api/v1/backoffice/inventory/materials/{$this->garam->id}");

        $response->assertStatus(Response::HTTP_OK)
            ->assertJson([
                'data' => [
                    'id' => $this->garam->id,
                    'is_low_stock' => true,
                ],
            ]);
    });

    it('returns correct is_low_stock flag when stock is above minimum', function () {
        Sanctum::actingAs($this->admin);

        // Beras has current_stock = 100.50 and minimum_stock = 20
        $response = $this->getJson("/api/v1/backoffice/inventory/materials/{$this->beras->id}");

        $response->assertStatus(Response::HTTP_OK)
            ->assertJson([
                'data' => [
                    'id' => $this->beras->id,
                    'is_low_stock' => false,
                ],
            ]);
    });
});

// ==========================================
// 2. SECURITY & AUTHORIZATION TESTING
// ==========================================
