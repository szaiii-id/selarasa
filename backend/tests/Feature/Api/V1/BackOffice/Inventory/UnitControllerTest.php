<?php

use App\Enums\Role;
use App\Models\RawMaterial;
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
        'username' => 'admin_units',
    ]);

    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_units',
    ]);
    assignOutlet($this->inventory);

    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_units',
    ]);
    assignOutlet($this->cashier);

    Cache::flush();
});

describe('authorization', function () {

    it('requires authentication', function () {
        $this->getJson('/api/v1/backoffice/inventory/units')
            ->assertStatus(Response::HTTP_UNAUTHORIZED);
    });

    it('forbids cashiers from managing units', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/backoffice/inventory/units')->assertForbidden();
        $this->postJson('/api/v1/backoffice/inventory/units', [
            'code' => 'DUS',
            'name' => 'Dus',
            'dimension' => 'packaging',
        ])->assertForbidden();
    });

    it('allows inventory staff to manage units', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson('/api/v1/backoffice/inventory/units')->assertOk();

        $this->postJson('/api/v1/backoffice/inventory/units', [
            'code' => 'DUS',
            'name' => 'Dus',
            'dimension' => 'packaging',
        ])->assertStatus(Response::HTTP_CREATED);
    });
});

describe('crud', function () {

    beforeEach(function () {
        Sanctum::actingAs($this->admin);
    });

    it('lists units with pagination metadata', function () {
        Unit::factory()->count(3)->create();

        $this->getJson('/api/v1/backoffice/inventory/units')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [['id', 'code', 'name', 'dimension', 'is_active']],
                'links',
                'meta',
            ]);
    });

    it('filters units by dimension and active flag', function () {
        Unit::factory()->create(['code' => 'KGX', 'dimension' => 'mass']);
        Unit::factory()->create(['code' => 'MLX', 'dimension' => 'volume']);
        Unit::factory()->inactive()->create(['code' => 'OLDX', 'dimension' => 'mass']);

        $response = $this->getJson('/api/v1/backoffice/inventory/units?dimension=mass&is_active=true');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'KGX');
    });

    it('returns every unit when all=true', function () {
        Unit::factory()->count(20)->create();

        $this->getJson('/api/v1/backoffice/inventory/units?all=true')
            ->assertOk()
            ->assertJsonCount(20, 'data');
    });

    it('creates a unit and uppercases its code', function () {
        $this->postJson('/api/v1/backoffice/inventory/units', [
            'code' => ' dus ',
            'name' => 'Dus',
            'dimension' => 'packaging',
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.code', 'DUS')
            ->assertJsonPath('message', 'Unit created successfully.');

        $this->assertDatabaseHas('units', ['code' => 'DUS', 'dimension' => 'packaging']);
    });

    it('rejects a duplicate code', function () {
        Unit::factory()->create(['code' => 'KG']);

        $this->postJson('/api/v1/backoffice/inventory/units', [
            'code' => 'kg',
            'name' => 'Kilogram',
            'dimension' => 'mass',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['code']);
    });

    it('rejects an unknown dimension', function () {
        $this->postJson('/api/v1/backoffice/inventory/units', [
            'code' => 'XYZ',
            'name' => 'Unknown',
            'dimension' => 'weight',
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['dimension']);
    });

    it('shows a unit', function () {
        $unit = Unit::factory()->create(['code' => 'SHOW']);

        $this->getJson("/api/v1/backoffice/inventory/units/{$unit->id}")
            ->assertOk()
            ->assertJsonPath('data.code', 'SHOW');
    });

    it('returns 404 for an unknown unit', function () {
        $this->getJson('/api/v1/backoffice/inventory/units/999999')
            ->assertNotFound();
    });

    it('updates a unit', function () {
        $unit = Unit::factory()->create(['code' => 'UPD', 'name' => 'Old name']);

        $this->putJson("/api/v1/backoffice/inventory/units/{$unit->id}", [
            'code' => 'UPD',
            'name' => 'New name',
            'dimension' => $unit->dimension,
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'New name')
            ->assertJsonPath('data.is_active', false);
    });

    it('deletes an unused unit', function () {
        $unit = Unit::factory()->create();

        $this->deleteJson("/api/v1/backoffice/inventory/units/{$unit->id}")
            ->assertOk();

        $this->assertDatabaseMissing('units', ['id' => $unit->id]);
    });

    it('refuses to delete a unit referenced by a material unit column', function (string $column) {
        $unit = Unit::factory()->create(['code' => 'LOCKED']);
        // The legacy string deliberately does NOT match, so only the FK column
        // can trip the guard.
        RawMaterial::factory()->create(['unit' => 'kg', $column => $unit->id]);

        $this->deleteJson("/api/v1/backoffice/inventory/units/{$unit->id}")
            ->assertStatus(Response::HTTP_CONFLICT);
    })->with(['base_unit_id', 'default_purchase_unit_id', 'default_recipe_unit_id']);

    it('refuses to delete a unit referenced by a soft-deleted material', function () {
        $unit = Unit::factory()->create(['code' => 'TRASHED']);
        $material = RawMaterial::factory()->create(['unit' => 'kg', 'base_unit_id' => $unit->id]);
        $material->delete();

        $this->deleteJson("/api/v1/backoffice/inventory/units/{$unit->id}")
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('refuses to delete a unit used by the legacy material unit column', function () {
        $unit = Unit::factory()->create(['code' => 'LEGACY']);
        RawMaterial::factory()->create(['unit' => 'legacy']);

        $this->deleteJson("/api/v1/backoffice/inventory/units/{$unit->id}")
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('refuses to delete a unit used by a conversion', function () {
        $unit = Unit::factory()->create(['code' => 'CONV']);
        UnitConversion::factory()->create(['from_unit_id' => $unit->id]);

        $this->deleteJson("/api/v1/backoffice/inventory/units/{$unit->id}")
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('refuses to change the dimension of a unit that is in use', function () {
        $unit = Unit::factory()->create(['code' => 'DIM', 'dimension' => 'mass']);
        UnitConversion::factory()->create(['from_unit_id' => $unit->id]);

        $this->putJson("/api/v1/backoffice/inventory/units/{$unit->id}", [
            'code' => 'DIM',
            'name' => $unit->name,
            'dimension' => 'volume',
        ])->assertStatus(Response::HTTP_CONFLICT);
    });
});
