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

describe('Error Handling & Validation', function () {
    it('handles validation errors gracefully when creating category', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/categories', []);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['name']);
    });

    it('handles name exceeding max length gracefully', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/categories', [
            'name' => str_repeat('a', 101), // 101 characters, max is 100
            'description' => 'Test',
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['name']);
    });

    it('handles invalid pagination parameter gracefully', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?per_page=999999');

        // Controller validates max:100, so return 422
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['per_page']);
    });

    it('handles negative per_page gracefully', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?per_page=-10');

        // Controller validates min:1, so return 422
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['per_page']);
    });

    it('handles zero per_page gracefully', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?per_page=0');

        // Controller validates min:1, so return 422
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['per_page']);
    });

    it('handles string per_page gracefully', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?per_page=abc');

        // Controller validates integer, so return 422
        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['per_page']);
    });

    it('accepts per_page at boundary max (100)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?per_page=100');

        $response->assertStatus(Response::HTTP_OK);

        $meta = $response->json('meta');
        expect($meta['per_page'])->toBe(100);
    });

    it('accepts per_page at boundary min (1)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?per_page=1');

        $response->assertStatus(Response::HTTP_OK);

        $meta = $response->json('meta');
        expect($meta['per_page'])->toBe(1);
    });

    it('uses default per_page 15 when not provided', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories');

        $response->assertStatus(Response::HTTP_OK);

        $meta = $response->json('meta');
        expect($meta['per_page'])->toBe(15);
    });
});

// ==========================================
// 6. CONCURRENCY / RACE CONDITION
// ==========================================
