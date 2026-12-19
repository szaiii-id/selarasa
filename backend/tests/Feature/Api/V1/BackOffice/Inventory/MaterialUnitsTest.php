<?php

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\UnitConversion;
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
        'username' => 'admin_material_units',
    ]);

    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_material_units',
    ]);

    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->piece = Unit::factory()->create(['code' => 'PCS', 'dimension' => 'count']);

    $this->category = RawMaterialCategory::factory()->create();

    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'unit' => 'kg',
        'base_unit_id' => $this->kilogram->id,
        'default_purchase_unit_id' => $this->kilogram->id,
        'default_recipe_unit_id' => $this->gram->id,
    ]);

    Cache::flush();
});

describe('valid units per material', function () {

    it('lists the base unit, reachable units and their defaults', function () {
        Sanctum::actingAs($this->admin);

        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->gram->id,
            'to_unit_id' => $this->kilogram->id,
            'multiplier' => '0.001',
        ]);

        $response = $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}/units")
            ->assertOk();

        $units = collect($response->json('data'))->keyBy('code');

        expect($units)->toHaveCount(2)
            ->and($units['KG']['is_base_unit'])->toBeTrue()
            ->and($units['KG']['is_default_purchase_unit'])->toBeTrue()
            ->and($units['KG']['factor_to_base'])->toBe('1')
            ->and($units['G']['is_default_recipe_unit'])->toBeTrue()
            ->and($units['G']['factor_to_base'])->toBe('0.001')
            ->and($units->has('PCS'))->toBeFalse();
    });

    it('forbids cashiers', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}/units")
            ->assertForbidden();
    });

    it('returns 404 for an unknown material', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/v1/backoffice/inventory/materials/999999/units')
            ->assertNotFound();
    });
});

describe('base unit locking', function () {

    it('rejects changing the base unit once the material has movements', function () {
        Sanctum::actingAs($this->admin);

        StockMovement::factory()->create(['raw_material_id' => $this->material->id]);

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
            'category_id' => $this->category->id,
            'sku' => $this->material->sku,
            'name' => $this->material->name,
            'unit' => 'kg',
            'minimum_stock' => 10,
            'base_unit_id' => $this->gram->id,
        ])->assertStatus(Response::HTTP_CONFLICT);
    });

    it('allows changing the base unit while the material has no movements', function () {
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
            'category_id' => $this->category->id,
            'sku' => $this->material->sku,
            'name' => $this->material->name,
            'unit' => 'kg',
            'minimum_stock' => 10,
            'base_unit_id' => $this->gram->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.base_unit_id', $this->gram->id);
    });
});
