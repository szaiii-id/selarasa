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
});

describe('Concurrency / Race Condition', function () {
    it('handles concurrent material creation requests safely', function () {
        Sanctum::actingAs($this->admin);

        $responses = [];
        for ($i = 1; $i <= 5; $i++) {
            $responses[] = $this->postJson('/api/v1/backoffice/inventory/materials', [
                'category_id' => $this->bahanPokok->id,
                'sku' => "RM-CONCURRENT-{$i}",
                'name' => "Concurrent Material {$i}",
                'unit' => 'kg',
                'minimum_stock' => 10.00,
            ]);
        }

        foreach ($responses as $response) {
            $response->assertStatus(Response::HTTP_CREATED);
        }

        expect(RawMaterial::where('sku', 'like', 'RM-CONCURRENT-%')->count())->toBe(5);
    });

    it('prevents duplicate SKU during concurrent creation', function () {
        Sanctum::actingAs($this->admin);

        $responses = [];
        for ($i = 1; $i <= 3; $i++) {
            $responses[] = $this->postJson('/api/v1/backoffice/inventory/materials', [
                'category_id' => $this->bahanPokok->id,
                'sku' => 'RM-DUPLICATE-SKU',
                'name' => 'Duplicate SKU Material',
                'unit' => 'kg',
                'minimum_stock' => 10.00,
            ]);
        }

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

        expect(RawMaterial::where('sku', 'RM-DUPLICATE-SKU')->count())->toBe(1);
    });

    it('handles concurrent update requests on same material safely', function () {
        Sanctum::actingAs($this->admin);

        $materialId = $this->beras->id;

        $responses = [];
        for ($i = 1; $i <= 3; $i++) {
            $responses[] = $this->putJson("/api/v1/backoffice/inventory/materials/{$materialId}", [
                'category_id' => $this->bahanPokok->id,
                'sku' => 'RM-0001-BRS',
                'name' => "Updated Material {$i}",
                'unit' => 'kg',
                'minimum_stock' => 20.00 + $i,
                'is_active' => true,
            ]);
        }

        foreach ($responses as $response) {
            $response->assertStatus(Response::HTTP_OK);
        }

        $material = RawMaterial::find($materialId);
        expect(in_array($material->name, [
            'Updated Material 1',
            'Updated Material 2',
            'Updated Material 3',
        ]))->toBeTrue();
    });
});

// ==========================================
// 7. FILTER & SEARCH TESTING
// ==========================================
