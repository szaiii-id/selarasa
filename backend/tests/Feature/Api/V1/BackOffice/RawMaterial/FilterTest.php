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

    // The API reads stock from the per-outlet balance, never from the legacy
    // material columns.
    foreach ([$this->beras, $this->gula, $this->garam] as $material) {
        seedOutletBalance($material);
    }
});

describe('Filter & Search Testing', function () {
    it('filters materials by keyword (name)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?search='.urlencode('Beras'));

        $response->assertStatus(Response::HTTP_OK);

        $data = $response->json('data');
        expect($data)->toHaveCount(1);
        expect($data[0]['name'])->toBe('Beras Premium');
    });

    it('filters materials by keyword (SKU)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?search='.urlencode('RM-0002'));

        $response->assertStatus(Response::HTTP_OK);

        $data = $response->json('data');
        expect($data)->toHaveCount(1);
        expect($data[0]['sku'])->toBe('RM-0002-GLA');
    });

    it('filters materials by category_id', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson("/api/v1/backoffice/inventory/materials?category_id={$this->bumbuDapur->id}");

        $response->assertStatus(Response::HTTP_OK);

        $data = $response->json('data');
        expect($data)->toHaveCount(1);
        expect($data[0]['name'])->toBe('Garam Halus');
    });

    it('filters materials by is_active = true', function () {
        Sanctum::actingAs($this->admin);

        // Deactivate one material
        $this->gula->update(['is_active' => false]);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?is_active=1');

        $response->assertStatus(Response::HTTP_OK);

        $data = $response->json('data');
        $names = array_column($data, 'name');
        expect($names)->toContain('Beras Premium');
        expect($names)->not->toContain('Gula Pasir');
    });

    it('filters materials by is_active = false (inactive only)', function () {
        Sanctum::actingAs($this->admin);

        // Deactivate one material
        $this->gula->update(['is_active' => false]);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?is_active=0');

        $response->assertStatus(Response::HTTP_OK);

        $data = $response->json('data');
        $names = array_column($data, 'name');
        expect($names)->toContain('Gula Pasir');
        expect($names)->not->toContain('Beras Premium');
    });

    it('filters materials by is_low_stock', function () {
        Sanctum::actingAs($this->admin);

        // Garam: current 5 < min 10 → low stock
        // Beras: current 100.50 > min 20 → not low stock
        $response = $this->getJson('/api/v1/backoffice/inventory/materials?is_low_stock=1');

        $response->assertStatus(Response::HTTP_OK);

        $data = $response->json('data');
        $names = array_column($data, 'name');
        expect($names)->toContain('Garam Halus');
        expect($names)->not->toContain('Beras Premium');
    });

    it('filters materials by is_out_of_stock', function () {
        Sanctum::actingAs($this->admin);

        // Set Garam outlet balance = 0 (the legacy column is ignored).
        $this->garam->currentOutletIngredient->update(['stock_qty' => 0]);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?is_out_of_stock=1');

        $response->assertStatus(Response::HTTP_OK);

        $data = $response->json('data');
        $names = array_column($data, 'name');
        expect($names)->toContain('Garam Halus');
        expect($names)->not->toContain('Beras Premium');
    });

    it('returns paginated results with correct meta', function () {
        Sanctum::actingAs($this->admin);

        // Create additional materials
        RawMaterial::factory()->count(20)->create([
            'category_id' => $this->bahanPokok->id,
        ]);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?per_page=10&page=1');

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
// 8. PERFORMANCE TESTING
// ==========================================
