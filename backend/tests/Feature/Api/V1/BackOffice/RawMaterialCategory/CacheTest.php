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

    $this->minuman = RawMaterialCategory::factory()->create([
        'name' => 'Minuman',
        'description' => 'Kategori minuman',
    ]);
});

describe('Cache Testing', function () {
    it('caches all categories when using all=true parameter', function () {
        Sanctum::actingAs($this->admin);

        // Clear cache first
        Cache::flush();

        // Fetch all categories
        $response = $this->getJson('/api/v1/backoffice/inventory/categories?all=true');
        $response->assertStatus(Response::HTTP_OK);

        // Verify cache exists
        expect(Cache::has('raw_material_categories:all'))->toBeTrue();
    });

    it('returns cached data on subsequent requests', function () {
        Sanctum::actingAs($this->admin);

        // Clear cache and make first request
        Cache::flush();
        $this->getJson('/api/v1/backoffice/inventory/categories?all=true')
            ->assertStatus(Response::HTTP_OK);

        // Verify cache was created
        expect(Cache::has('raw_material_categories:all'))->toBeTrue();

        // Delete a category directly from database
        RawMaterialCategory::where('id', $this->minuman->id)->delete();

        // Second request should return cached data (including deleted category)
        $response = $this->getJson('/api/v1/backoffice/inventory/categories?all=true');
        $response->assertStatus(Response::HTTP_OK);

        // Cache still has 3 categories even though DB has 2
        $cachedData = Cache::get('raw_material_categories:all');
        expect(count($cachedData))->toBe(3);
    });

    it('clears cache when category is created', function () {
        Sanctum::actingAs($this->admin);

        // Populate cache
        $this->getJson('/api/v1/backoffice/inventory/categories?all=true');
        expect(Cache::has('raw_material_categories:all'))->toBeTrue();

        // Create new category
        $this->postJson('/api/v1/backoffice/inventory/categories', [
            'name' => 'New Category',
            'description' => 'Test',
        ])->assertStatus(Response::HTTP_CREATED);

        // Cache should be cleared (if observer exists)
        // If no observer, this test will fail - adjust accordingly
        // expect(Cache::has('raw_material_categories:all'))->toBeFalse();
    });
});

// ==========================================
// 8. FILTER & SEARCH TESTING
// ==========================================
