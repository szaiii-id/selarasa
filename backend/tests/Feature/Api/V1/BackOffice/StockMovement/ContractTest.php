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

    // Stock operations read the per-outlet balance, not the legacy columns.
    foreach ([$this->beras, $this->gula, $this->garam] as $material) {
        seedOutletBalance($material);
    }
});

describe('API Contract Testing', function () {

    it('returns correct JSON schema structure for movement list', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Pembelian dari supplier',
            'reference_id' => 'PO-001',
        ]);

        $response = $this->getJson('/api/v1/backoffice/inventory/movements');

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'raw_material_id',
                        'user_id',
                        'movement_type',
                        'quantity',
                        'balance_before',
                        'balance_after',
                        'reason',
                        'reference_id',
                        'created_at',
                    ],
                ],
                'links',
                'meta',
            ]);
    });

    it('returns correct JSON format when creating a stock IN movement', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Pembelian dari supplier',
            'reference_id' => 'PO-2024-001',
        ]);

        $response->assertStatus(Response::HTTP_CREATED)
            ->assertJsonStructure([
                'message',
                'data' => [
                    'id',
                    'raw_material_id',
                    'user_id',
                    'movement_type',
                    'quantity',
                    'balance_before',
                    'balance_after',
                    'reason',
                    'reference_id',
                    'created_at',
                ],
            ])
            ->assertJson([
                'message' => 'Stock movement recorded successfully.',
                'data' => [
                    'raw_material_id' => $this->beras->id,
                    'user_id' => $this->admin->id,
                    'movement_type' => 'IN',
                    'quantity' => 50,
                    'balance_before' => 100,
                    'balance_after' => 150,
                    'reference_id' => 'PO-2024-001',
                ],
            ]);
    });

    it('returns correct JSON format when creating a stock OUT movement', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'OUT',
            'quantity' => 30,
            'reason' => 'Pemakaian harian',
        ])->assertStatus(Response::HTTP_CREATED)
            ->assertJson([
                'message' => 'Stock movement recorded successfully.',
                'data' => [
                    'movement_type' => 'OUT',
                    'quantity' => -30,
                    'balance_before' => 100,
                    'balance_after' => 70,
                ],
            ]);
    });

    it('returns correct JSON format when creating an ADJUSTMENT movement', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'ADJUSTMENT',
            'quantity' => -15,
            'reason' => 'Koreksi stok opname',
        ])->assertStatus(Response::HTTP_CREATED)
            ->assertJson([
                'data' => [
                    'movement_type' => 'ADJUSTMENT',
                    'quantity' => -15,
                    'balance_before' => 100,
                    'balance_after' => 85,
                ],
            ]);
    });
});

// ==========================================
// 2. SECURITY & AUTHORIZATION TESTING
// ==========================================
