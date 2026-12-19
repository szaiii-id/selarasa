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

    Cache::flush();

    $this->bahanPokok = RawMaterialCategory::factory()->create([
        'name' => 'Bahan Pokok',
        'description' => 'Kategori bahan pokok',
    ]);

    $this->beras = RawMaterial::factory()->create([
        'category_id' => $this->bahanPokok->id,
        'sku' => 'RM-0001-BRS',
        'name' => 'Beras Premium',
        'unit' => 'kg',
        'current_stock' => 100.00,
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
        'category_id' => $this->bahanPokok->id,
        'sku' => 'RM-0003-GRM',
        'name' => 'Garam Halus',
        'unit' => 'gr',
        'current_stock' => 5.00,
        'minimum_stock' => 10.00,
        'is_active' => true,
    ]);
});

describe('Filter & Search Testing', function () {

    beforeEach(function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Pembelian beras',
        ]);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->gula->id,
            'movement_type' => 'IN',
            'quantity' => 30,
            'reason' => 'Pembelian gula',
        ]);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'OUT',
            'quantity' => 10,
            'reason' => 'Pemakaian beras',
        ]);
    });

    it('filters movements by raw_material_id', function () {
        $response = $this->getJson(
            "/api/v1/backoffice/inventory/movements?raw_material_id={$this->beras->id}"
        );

        $response->assertStatus(Response::HTTP_OK);

        foreach ($response->json('data') as $movement) {
            expect($movement['raw_material_id'])->toBe($this->beras->id);
        }
    });

    it('filters movements by movement_type', function () {
        $response = $this->getJson('/api/v1/backoffice/inventory/movements?movement_type=IN');

        $response->assertStatus(Response::HTTP_OK);

        foreach ($response->json('data') as $movement) {
            expect($movement['movement_type'])->toBe('IN');
        }
    });

    it('filters movements by user_id', function () {
        $response = $this->getJson(
            "/api/v1/backoffice/inventory/movements?user_id={$this->admin->id}"
        );

        $response->assertStatus(Response::HTTP_OK);

        foreach ($response->json('data') as $movement) {
            expect($movement['user_id'])->toBe($this->admin->id);
        }
    });

    it('filters movements by date range', function () {
        $response = $this->getJson(
            '/api/v1/backoffice/inventory/movements?start_date='.now()->toDateString()
            .'&end_date='.now()->toDateString()
        );

        $response->assertStatus(Response::HTTP_OK);
        expect($response->json('data'))->not->toBeEmpty();
    });

    it('returns paginated results with correct meta', function () {
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/backoffice/inventory/movements', [
                'raw_material_id' => $this->beras->id,
                'movement_type' => 'IN',
                'quantity' => 1,
                'reason' => "Bulk movement {$i}",
            ]);
        }

        $response = $this->getJson('/api/v1/backoffice/inventory/movements?per_page=10&page=1');

        $response->assertStatus(Response::HTTP_OK)
            ->assertJsonCount(10, 'data')
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'from', 'last_page', 'path', 'per_page', 'to', 'total'],
            ]);
    });

    it('returns movements in descending order (latest first)', function () {
        $response = $this->getJson('/api/v1/backoffice/inventory/movements');

        $response->assertStatus(Response::HTTP_OK);

        $data = $response->json('data');

        if (count($data) > 1) {
            expect($data[0]['id'])->toBeGreaterThan($data[1]['id']);
        }
    });

    it('rejects SQL injection attempt in raw_material_id filter', function () {
        $response = $this->getJson(
            '/api/v1/backoffice/inventory/movements?raw_material_id=1%20OR%201%3D1'
        );

        // Harus 200 atau 422 — BUKAN 500
        expect($response->status())->toBeIn([
            Response::HTTP_OK,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        ]);
    });
});

// ==========================================
// 7. RATE LIMITING & THROTTLING
// ==========================================
