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

describe('API Contract Testing', function () {
    it('returns correct JSON schema structure for category list', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories');

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'description',
                        'created_at',
                        'updated_at',
                    ],
                ],
                'links',
                'meta',
            ]);
    });

    it('returns correct JSON schema for all categories (dropdown)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?all=true');

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'name',
                        'description',
                        'created_at',
                        'updated_at',
                    ],
                ],
            ]);
    });

    it('returns correct JSON format when creating a category', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'name' => 'Protein Hewani',
            'description' => 'Kategori protein hewani',
        ];

        $response = $this->postJson('/api/v1/backoffice/inventory/categories', $payload);

        $response->assertStatus(Response::HTTP_CREATED)
            ->assertJsonStructure([
                'message',
                'data' => [
                    'id',
                    'name',
                    'description',
                    'created_at',
                    'updated_at',
                ],
            ])
            ->assertJson([
                'message' => 'Raw material category created successfully.',
                'data' => [
                    'name' => 'Protein Hewani',
                    'description' => 'Kategori protein hewani',
                ],
            ]);
    });

    it('returns correct schema for category detail', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson("/api/v1/backoffice/inventory/categories/{$this->bahanPokok->id}");

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'name',
                    'description',
                    'created_at',
                    'updated_at',
                ],
            ]);
    });

    it('returns correct schema when updating a category', function () {
        Sanctum::actingAs($this->admin);

        $payload = [
            'name' => 'Bahan Pokok Updated',
            'description' => 'Deskripsi baru',
        ];

        $response = $this->putJson("/api/v1/backoffice/inventory/categories/{$this->bahanPokok->id}", $payload);

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonStructure([
                'message',
                'data' => [
                    'id',
                    'name',
                    'description',
                    'created_at',
                    'updated_at',
                ],
            ])
            ->assertJson([
                'message' => 'Raw material category updated successfully.',
                'data' => [
                    'name' => 'Bahan Pokok Updated',
                    'description' => 'Deskripsi baru',
                ],
            ]);
    });
});

// ==========================================
// 2. SECURITY & AUTHORIZATION TESTING
// ==========================================
