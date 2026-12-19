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

describe('Idempotency Testing', function () {
    it('returns 404 when deleting a category that has already been deleted', function () {
        Sanctum::actingAs($this->admin);

        $categoryToDelete = RawMaterialCategory::factory()->create([
            'name' => 'Delete Me',
        ]);

        // First delete - should succeed
        $this->deleteJson("/api/v1/backoffice/inventory/categories/{$categoryToDelete->id}")
            ->assertStatus(Response::HTTP_OK);

        // Second delete - should return 404
        $this->deleteJson("/api/v1/backoffice/inventory/categories/{$categoryToDelete->id}")
            ->assertStatus(Response::HTTP_NOT_FOUND);
    });

    it('successfully updates category multiple times with same data', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'name' => 'Bahan Pokok',
            'description' => 'Kategori bahan pokok',
        ];

        // Update twice with same data
        $this->putJson("/api/v1/backoffice/inventory/categories/{$this->bahanPokok->id}", $payload)
            ->assertStatus(Response::HTTP_OK);

        $this->putJson("/api/v1/backoffice/inventory/categories/{$this->bahanPokok->id}", $payload)
            ->assertStatus(Response::HTTP_OK);

        // Verify only one category exists with this name
        expect(RawMaterialCategory::where('name', 'Bahan Pokok')->count())->toBe(1);
    });

    it('returns 404 when updating non-existent category', function () {
        Sanctum::actingAs($this->admin);

        $nonExistentId = 99999;

        $this->putJson("/api/v1/backoffice/inventory/categories/{$nonExistentId}", [
            'name' => 'Non-existent',
            'description' => 'Test',
        ])->assertStatus(Response::HTTP_NOT_FOUND);
    });

    it('returns 404 when showing non-existent category', function () {
        Sanctum::actingAs($this->admin);

        $nonExistentId = 99999;

        $this->getJson("/api/v1/backoffice/inventory/categories/{$nonExistentId}")
            ->assertStatus(Response::HTTP_NOT_FOUND);
    });
});

// ==========================================
// 5. ERROR HANDLING & VALIDATION
// ==========================================
