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

describe('Performance Testing', function () {
    it('responds within acceptable time for category list', function () {
        Sanctum::actingAs($this->admin);

        $startTime = microtime(true);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories');

        $endTime = microtime(true);
        $responseTime = ($endTime - $startTime) * 1000;

        $response->assertStatus(Response::HTTP_OK);

        expect($responseTime)->toBeLessThan(500);
    });

    it('cached category list responds faster than uncached', function () {
        Sanctum::actingAs($this->admin);

        // Clear cache for first request
        Cache::flush();

        // First request (uncached)
        $startTime = microtime(true);
        $this->getJson('/api/v1/backoffice/inventory/categories?all=true')
            ->assertStatus(Response::HTTP_OK);
        $uncachedTime = (microtime(true) - $startTime) * 1000;

        // Second request (cached)
        $startTime = microtime(true);
        $this->getJson('/api/v1/backoffice/inventory/categories?all=true')
            ->assertStatus(Response::HTTP_OK);
        $cachedTime = (microtime(true) - $startTime) * 1000;

        expect($cachedTime)->toBeLessThanOrEqual($uncachedTime + 5);
    });
});

// ==========================================
// 10. RATE LIMITING & THROTTLING
// ==========================================
