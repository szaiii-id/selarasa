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
    assignOutlet($this->manager);

    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_test',
    ]);
    assignOutlet($this->cashier);

    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_test',
    ]);
    assignOutlet($this->inventory);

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

describe('Security & Authorization Testing', function () {
    it('prevents unauthenticated users from accessing material endpoints', function () {
        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_UNAUTHORIZED);

        $this->postJson('/api/v1/backoffice/inventory/materials', [
            'sku' => 'RM-TEST-001',
            'name' => 'Test Material',
            'unit' => 'kg',
            'minimum_stock' => 10,
            'category_id' => $this->bahanPokok->id,
        ])->assertStatus(Response::HTTP_UNAUTHORIZED);
    });

    it('prevents cashiers from accessing material management', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_FORBIDDEN);

        $this->postJson('/api/v1/backoffice/inventory/materials', [
            'sku' => 'RM-TEST-002',
            'name' => 'Cashier Material',
            'unit' => 'kg',
            'minimum_stock' => 10,
            'category_id' => $this->bahanPokok->id,
        ])->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('allows inventory to manage materials', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'sku' => 'RM-INV-001',
            'name' => 'Inventory Material',
            'unit' => 'kg',
            'minimum_stock' => 10,
            'category_id' => $this->bahanPokok->id,
        ]);

        $response->assertStatus(Response::HTTP_CREATED);
    });

    it('allows admin to manage materials', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'sku' => 'RM-ADM-001',
            'name' => 'Admin Material',
            'unit' => 'kg',
            'minimum_stock' => 10,
            'category_id' => $this->bahanPokok->id,
        ]);

        $response->assertStatus(Response::HTTP_CREATED);
    });

    it('allows manager to manage materials', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_OK);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'sku' => 'RM-MGR-001',
            'name' => 'Manager Material',
            'unit' => 'kg',
            'minimum_stock' => 10,
            'category_id' => $this->bahanPokok->id,
        ]);

        $response->assertStatus(Response::HTTP_CREATED);
    });

    it('prevents inactive users from accessing material endpoints', function () {
        $inactiveAdmin = User::factory()->create([
            'role' => Role::Admin->value,
            'is_active' => false,
        ]);

        Sanctum::actingAs($inactiveAdmin);

        $this->getJson('/api/v1/backoffice/inventory/materials')
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('prevents SQL injection in material search', function () {
        Sanctum::actingAs($this->admin);

        $maliciousSearch = "test' OR '1'='1";

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?search='.urlencode($maliciousSearch));

        $response->assertStatus(Response::HTTP_OK);

        // Should not return all materials — should only return 0 because no name/sku contains this
        $responseData = $response->json('data');
        expect(count($responseData))->toBe(0);
    });
});

// ==========================================
// 3. DATA INTEGRITY & STATE TRANSITION
// ==========================================
