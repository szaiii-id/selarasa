<?php

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\User;
use App\Support\OutletContext;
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

describe('Performance Testing', function () {
    it('responds within acceptable time for material list', function () {
        Sanctum::actingAs($this->admin);

        $startTime = microtime(true);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials');

        $endTime = microtime(true);
        $responseTime = ($endTime - $startTime) * 1000;

        $response->assertStatus(Response::HTTP_OK);

        expect($responseTime)->toBeLessThan(500);
    });

    it('avoids N+1 query problem by eager loading category and outlet balance', function () {
        Sanctum::actingAs($this->admin);

        // Resolve the request-scoped outlet once so both measurements see the
        // same baseline (the second request reuses it).
        app(OutletContext::class)->id();

        RawMaterial::factory()->count(10)->create([
            'category_id' => $this->bahanPokok->id,
        ]);

        DB::enableQueryLog();

        $this->getJson('/api/v1/backoffice/inventory/materials');

        $queriesForTen = count(DB::getQueryLog());

        RawMaterial::factory()->count(10)->create([
            'category_id' => $this->bahanPokok->id,
        ]);

        DB::flushQueryLog();

        $this->getJson('/api/v1/backoffice/inventory/materials');

        $queriesForTwenty = count(DB::getQueryLog());

        // Constant number of queries regardless of N: not 1 + N.
        expect($queriesForTwenty)->toBe($queriesForTen);
    });
});

// ==========================================
// 9. RATE LIMITING & THROTTLING
// ==========================================
