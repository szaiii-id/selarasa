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

describe('Concurrency / Race Condition', function () {
    it('handles concurrent category creation requests safely', function () {
        Sanctum::actingAs($this->admin);

        // Simulate concurrent requests with unique names
        $responses = [];
        for ($i = 1; $i <= 5; $i++) {
            $responses[] = $this->postJson('/api/v1/backoffice/inventory/categories', [
                'name' => "Concurrent Category {$i}",
                'description' => "Description {$i}",
            ]);
        }

        // All should succeed
        foreach ($responses as $response) {
            $response->assertStatus(Response::HTTP_CREATED);
        }

        // Verify all categories were created
        expect(RawMaterialCategory::where('name', 'like', 'Concurrent Category %')->count())->toBe(5);
    });

    it('handles concurrent update requests on same category safely', function () {
        Sanctum::actingAs($this->admin);

        $categoryId = $this->bahanPokok->id;

        // Simulate concurrent updates
        $responses = [];
        for ($i = 1; $i <= 3; $i++) {
            $responses[] = $this->putJson("/api/v1/backoffice/inventory/categories/{$categoryId}", [
                'name' => "Updated Category {$i}",
                'description' => "Updated {$i}",
            ]);
        }

        // All should succeed
        foreach ($responses as $response) {
            $response->assertStatus(Response::HTTP_OK);
        }

        // Final state should be consistent
        $category = RawMaterialCategory::find($categoryId);
        expect(in_array($category->name, ['Updated Category 1', 'Updated Category 2', 'Updated Category 3']))->toBeTrue();
    });

    it('prevents duplicate names during concurrent creation', function () {
        Sanctum::actingAs($this->admin);

        // Simulate concurrent requests with same name
        $responses = [];
        for ($i = 1; $i <= 3; $i++) {
            $responses[] = $this->postJson('/api/v1/backoffice/inventory/categories', [
                'name' => 'Duplicate Concurrent',
                'description' => 'Attempt to create duplicate',
            ]);
        }

        // Only one should succeed
        $successCount = 0;
        $conflictCount = 0;

        foreach ($responses as $response) {
            if ($response->status() === Response::HTTP_CREATED) {
                $successCount++;
            } elseif ($response->status() === Response::HTTP_UNPROCESSABLE_ENTITY) {
                $conflictCount++;
            }
        }

        expect($successCount)->toBe(1);
        expect($conflictCount)->toBe(2);

        // Only one category should exist with this name
        expect(RawMaterialCategory::where('name', 'Duplicate Concurrent')->count())->toBe(1);
    });
});

// ==========================================
// 7. CACHE TESTING
// ==========================================
