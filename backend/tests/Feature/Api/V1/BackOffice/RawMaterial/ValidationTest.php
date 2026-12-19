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

describe('Error Handling & Validation', function () {
    it('handles validation errors gracefully when creating material with empty payload', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', []);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['category_id', 'sku', 'name', 'unit', 'minimum_stock']);
    });

    it('handles validation error when category_id is invalid', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'category_id' => 99999,
            'sku' => 'RM-INVALID-CAT',
            'name' => 'Invalid Category',
            'unit' => 'kg',
            'minimum_stock' => 10.00,
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['category_id']);
    });

    it('handles validation error when sku exceeds max length', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'category_id' => $this->bahanPokok->id,
            'sku' => str_repeat('A', 51), // 51 chars, max is 50
            'name' => 'Long SKU',
            'unit' => 'kg',
            'minimum_stock' => 10.00,
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['sku']);
    });

    it('handles validation error when name exceeds max length', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-LONG-NAME',
            'name' => str_repeat('a', 151), // 151 chars, max is 150
            'unit' => 'kg',
            'minimum_stock' => 10.00,
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['name']);
    });

    it('handles validation error when minimum_stock is negative', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-NEG-MIN',
            'name' => 'Negative Min Stock',
            'unit' => 'kg',
            'minimum_stock' => -5.00,
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['minimum_stock']);
    });

    it('handles validation error when minimum_stock is not numeric', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/backoffice/inventory/materials', [
            'category_id' => $this->bahanPokok->id,
            'sku' => 'RM-NON-NUM',
            'name' => 'Non Numeric Min Stock',
            'unit' => 'kg',
            'minimum_stock' => 'not-a-number',
        ]);

        $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['minimum_stock']);
    });

    it('caps per_page at 100 when requesting more', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?per_page=999999');

        $response->assertStatus(Response::HTTP_OK);

        $meta = $response->json('meta');
        expect($meta['per_page'])->toBe(100);
    });

    it('falls back to default per_page when input is invalid string', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?per_page=abc');

        // Should fallback gracefully (default 15), NOT error
        $response->assertStatus(Response::HTTP_OK);

        $meta = $response->json('meta');
        expect($meta['per_page'])->toBeGreaterThan(0);
        expect($meta['per_page'])->toBeLessThanOrEqual(100);
    });

    it('falls back to default per_page when input is zero', function () {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/backoffice/inventory/materials?per_page=0');

        $response->assertStatus(Response::HTTP_OK);

        $meta = $response->json('meta');
        expect($meta['per_page'])->toBeGreaterThan(0);
    });
});

// ==========================================
// 6. CONCURRENCY / RACE CONDITION
// ==========================================
