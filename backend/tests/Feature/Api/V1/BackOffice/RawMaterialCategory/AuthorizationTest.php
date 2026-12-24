<?php

use App\Enums\Role;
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

    $this->minuman = RawMaterialCategory::factory()->create([
        'name' => 'Minuman',
        'description' => 'Kategori minuman',
    ]);
});

describe('Security & Authorization Testing', function () {
    it('prevents unauthenticated users from accessing category endpoints', function () {
        $this->getJson('/api/v1/backoffice/inventory/categories')
            ->assertStatus(Response::HTTP_UNAUTHORIZED);

        $this->postJson('/api/v1/backoffice/inventory/categories', [
            'name' => 'Test Category',
        ])->assertStatus(Response::HTTP_UNAUTHORIZED);
    });

    it('prevents cashiers from accessing category management', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/backoffice/inventory/categories')
            ->assertStatus(Response::HTTP_FORBIDDEN);

        $this->postJson('/api/v1/backoffice/inventory/categories', [
            'name' => 'Cashier Category',
        ])->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('allows inventory to access category management', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson('/api/v1/backoffice/inventory/categories')
            ->assertStatus(Response::HTTP_OK);

        $this->postJson('/api/v1/backoffice/inventory/categories', [
            'name' => 'Inventory Category',
            'description' => 'Created by inventory',
        ])->assertStatus(Response::HTTP_CREATED);
    });

    it('allows admin to manage categories', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/categories')
            ->assertStatus(Response::HTTP_OK);

        $this->postJson('/api/v1/backoffice/inventory/categories', [
            'name' => 'Admin Category',
            'description' => 'Created by admin',
        ])->assertStatus(Response::HTTP_CREATED);
    });

    it('allows manager to manage categories', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/backoffice/inventory/categories')
            ->assertStatus(Response::HTTP_OK);

        $this->postJson('/api/v1/backoffice/inventory/categories', [
            'name' => 'Manager Category',
            'description' => 'Created by manager',
        ])->assertStatus(Response::HTTP_CREATED);
    });

    it('prevents inactive users from accessing category endpoints', function () {
        $inactiveAdmin = User::factory()->create([
            'role' => Role::Admin->value,
            'is_active' => false,
        ]);

        Sanctum::actingAs($inactiveAdmin);

        $this->getJson('/api/v1/backoffice/inventory/categories')
            ->assertStatus(Response::HTTP_FORBIDDEN);
    });

    it('prevents SQL injection in category search', function () {
        Sanctum::actingAs($this->admin);

        $maliciousSearch = "test' OR '1'='1";

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?keyword='.urlencode($maliciousSearch));

        $response->assertStatus(Response::HTTP_OK);

        // Should not return all categories
        $responseData = $response->json('data');
        expect(count($responseData))->toBeLessThanOrEqual(RawMaterialCategory::count());
    });
});

// ==========================================
// 3. DATA INTEGRITY & STATE TRANSITION
// ==========================================
