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

describe('Filter & Search Testing', function () {
    it('filters categories by keyword', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?keyword='.urlencode('Bahan'));

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonFragment([
                'name' => 'Bahan Pokok',
            ])
            ->assertJsonMissing([
                'name' => 'Minuman',
            ]);
    });

    it('performs case-insensitive search', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?keyword='.urlencode('BAHAN'));

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonFragment([
                'name' => 'Bahan Pokok',
            ]);
    });

    it('returns empty result when no categories match filter', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?keyword='.urlencode('NonexistentCategory'));

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(0, 'data');
    });

    it('returns paginated results with correct meta', function () {
        Sanctum::actingAs($this->admin);

        // Create additional categories
        RawMaterialCategory::factory()->count(20)->create();

        $response = $this->getJson('/api/v1/backoffice/inventory/categories?per_page=10&page=1');

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(10, 'data')
            ->assertJsonStructure([
                'data',
                'links' => [
                    'first',
                    'last',
                    'prev',
                    'next',
                ],
                'meta' => [
                    'current_page',
                    'from',
                    'last_page',
                    'path',
                    'per_page',
                    'to',
                    'total',
                ],
            ]);
    });
});

// ==========================================
// 9. PERFORMANCE TESTING
// ==========================================
