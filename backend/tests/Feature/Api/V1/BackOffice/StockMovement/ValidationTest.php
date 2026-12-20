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

    foreach ([$this->beras, $this->gula, $this->garam] as $material) {
        seedOutletBalance($material);
    }
});

describe('Error Handling & Validation', function () {

    it('handles validation errors when creating movement with empty payload', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [])
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['raw_material_id', 'movement_type', 'quantity', 'reason']);
    });

    it('handles validation error when movement_type is invalid', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'INVALID_TYPE',
            'quantity' => 50,
            'reason' => 'Test invalid type',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['movement_type']);
    });

    it('normalizes lowercase movement_type to uppercase before validation', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'in',
            'quantity' => 10,
            'reason' => 'Test lowercase',
        ])->assertStatus(Response::HTTP_CREATED)
            ->assertJson(['data' => ['movement_type' => 'IN']]);
    });

    it('normalizes movement_type with whitespace before validation', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => '  out  ',
            'quantity' => 10,
            'reason' => 'Test whitespace',
        ])->assertStatus(Response::HTTP_CREATED)
            ->assertJson(['data' => ['movement_type' => 'OUT']]);
    });

    it('handles validation error when quantity is zero for IN', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 0,
            'reason' => 'Zero quantity',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['quantity']);
    });

    it('handles validation error when quantity is zero for ADJUSTMENT', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'ADJUSTMENT',
            'quantity' => 0,
            'reason' => 'Zero adjustment',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['quantity']);
    });

    it('handles validation error when IN quantity is negative (gt:0 rule)', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => -50,
            'reason' => 'Negative IN',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['quantity']);
    });

    it('handles validation error when reason is missing', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['reason']);
    });

    it('handles validation error when reason is less than 3 characters', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'ab',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['reason']);
    });

    it('handles validation error when reason is whitespace only', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => '     ',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['reason']);
    });

    it('handles validation error when reason exceeds 255 characters', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => str_repeat('a', 256),
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['reason']);
    });

    it('handles validation error when reference_id exceeds 100 characters', function () {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/v1/backoffice/inventory/movements', [
            'raw_material_id' => $this->beras->id,
            'movement_type' => 'IN',
            'quantity' => 50,
            'reason' => 'Test reference',
            'reference_id' => str_repeat('a', 101),
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['reference_id']);
    });

    it('handles invalid pagination parameter gracefully', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movements?per_page=999999')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['per_page']);
    });

    it('handles string per_page gracefully', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movements?per_page=abc')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['per_page']);
    });

    it('handles negative per_page gracefully', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movements?per_page=-10')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['per_page']);
    });

    it('handles zero per_page gracefully', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movements?per_page=0')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['per_page']);
    });

    it('accepts per_page at boundary max (100)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/movements?per_page=100');

        $response->assertStatus(Response::HTTP_OK);
        expect($response->json('meta.per_page'))->toBe(100);
    });

    it('accepts per_page at boundary min (1)', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/movements?per_page=1');

        $response->assertStatus(Response::HTTP_OK);
        expect($response->json('meta.per_page'))->toBe(1);
    });

    it('uses default per_page 15 when not provided', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/movements');

        $response->assertStatus(Response::HTTP_OK);
        expect($response->json('meta.per_page'))->toBe(15);
    });

    it('handles invalid start_date format', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movements?start_date=2024/01/01')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['start_date']);
    });

    it('handles end_date before start_date', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/movements?start_date=2024-12-31&end_date=2024-01-01')
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['end_date']);
    });
});

// ==========================================
// 6. FILTER & SEARCH TESTING
// ==========================================
