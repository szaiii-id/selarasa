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

describe('Data Integrity & State Transition', function () {
    it('successfully creates category with all fields', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'name' => 'Sayuran Segar',
            'description' => 'Kategori sayuran segar',
        ];

        $response = $this->postJson('/api/v1/backoffice/inventory/categories', $payload);

        $response->assertStatus(Response::HTTP_CREATED);

        $this->assertDatabaseHas('raw_material_categories', [
            'name' => 'Sayuran Segar',
            'description' => 'Kategori sayuran segar',
        ]);
    });

    it('successfully updates category', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->putJson("/api/v1/backoffice/inventory/categories/{$this->bahanPokok->id}", [
            'name' => 'Bahan Pokok Premium',
            'description' => 'Deskripsi premium',
        ]);

        $response->assertStatus(Response::HTTP_OK);

        $this->assertDatabaseHas('raw_material_categories', [
            'id' => $this->bahanPokok->id,
            'name' => 'Bahan Pokok Premium',
            'description' => 'Deskripsi premium',
        ]);
    });

    it('successfully soft deletes category', function () {
        Sanctum::actingAs($this->admin);

        $categoryToDelete = RawMaterialCategory::factory()->create([
            'name' => 'Category To Delete',
        ]);

        $response = $this->deleteJson("/api/v1/backoffice/inventory/categories/{$categoryToDelete->id}");

        $response->assertStatus(Response::HTTP_OK)
            ->assertJson([
                'message' => 'Raw material category deleted successfully.',
            ]);

        // Since RawMaterialCategory uses SoftDeletes, use assertSoftDeleted
        $this->assertSoftDeleted('raw_material_categories', [
            'id' => $categoryToDelete->id,
        ]);
    });

    it('enforces unique category name constraints', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/categories', [
            'name' => 'Bahan Pokok', // Already exists
            'description' => 'Duplicate name',
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['name']);
    });

    it('allows updating category with same name (no unique violation)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->putJson("/api/v1/backoffice/inventory/categories/{$this->bahanPokok->id}", [
            'name' => 'Bahan Pokok', // Same name
            'description' => 'Updated description',
        ]);

        $response->assertStatus(Response::HTTP_OK);
    });
});

// ==========================================
// 4. IDEMPOTENCY TESTING
// ==========================================
