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
        'username' => 'admin_conversions',
    ]);

    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_conversions',
    ]);
    assignOutlet($this->inventory);

    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_conversions',
    ]);
    assignOutlet($this->cashier);

    $this->gram = Unit::factory()->create(['code' => 'G', 'dimension' => 'mass']);
    $this->kilogram = Unit::factory()->create(['code' => 'KG', 'dimension' => 'mass']);
    $this->milliliter = Unit::factory()->create(['code' => 'ML', 'dimension' => 'volume']);
    $this->kotak = Unit::factory()->create(['code' => 'KOTAK', 'dimension' => 'packaging']);
    $this->ingredient = RawMaterial::factory()->create();

    $this->endpoint = '/api/v1/backoffice/inventory/unit-conversions';

    Cache::flush();
});

describe('authorization', function () {

    it('requires authentication', function () {
        $this->getJson($this->endpoint)->assertStatus(Response::HTTP_UNAUTHORIZED);
    });

    it('forbids cashiers', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson($this->endpoint)->assertForbidden();
        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ])->assertForbidden();
    });

    it('allows inventory staff to manage conversions', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson($this->endpoint)->assertOk();

        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ])->assertStatus(Response::HTTP_CREATED);
    });
});

describe('crud', function () {

    beforeEach(function () {
        Sanctum::actingAs($this->admin);
    });

    it('creates a global conversion', function () {
        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.scope', 'global')
            ->assertJsonPath('data.ingredient_id', null)
            ->assertJsonPath('data.multiplier', '1000.0000')
            ->assertJsonPath('data.from_unit.code', 'KG')
            ->assertJsonPath('data.to_unit.code', 'G');

        $this->assertDatabaseHas('unit_conversions', [
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
        ]);
    });

    it('creates an ingredient-specific conversion', function () {
        $this->postJson($this->endpoint, [
            'ingredient_id' => $this->ingredient->id,
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 500,
        ])
            ->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.scope', 'ingredient')
            ->assertJsonPath('data.ingredient.id', $this->ingredient->id);
    });

    it('allows a global and an ingredient-specific conversion for the same pair', function () {
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
        ]);

        $this->postJson($this->endpoint, [
            'ingredient_id' => $this->ingredient->id,
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 500,
        ])->assertStatus(Response::HTTP_CREATED);
    });

    it('rejects a duplicate global pair', function () {
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
        ]);

        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['from_unit_id']);
    });

    it('lists conversions filtered by scope', function () {
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
        ]);
        UnitConversion::factory()->create([
            'ingredient_id' => $this->ingredient->id,
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
        ]);

        $this->getJson($this->endpoint.'?scope=global')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.scope', 'global');

        $this->getJson($this->endpoint.'?ingredient_id='.$this->ingredient->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.scope', 'ingredient');
    });

    it('lists only ingredient-scoped conversions for scope=ingredient', function () {
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
        ]);
        UnitConversion::factory()->create([
            'ingredient_id' => $this->ingredient->id,
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
        ]);

        $this->getJson($this->endpoint.'?scope=ingredient')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.scope', 'ingredient');
    });

    it('rejects combining ingredient_id and scope filters', function () {
        $this->getJson($this->endpoint.'?scope=global&ingredient_id='.$this->ingredient->id)
            ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('shows and updates a conversion', function () {
        $conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000,
        ]);

        $this->getJson("{$this->endpoint}/{$conversion->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $conversion->id);

        $this->putJson("{$this->endpoint}/{$conversion->id}", [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 1000.5,
        ])
            ->assertOk()
            ->assertJsonPath('data.multiplier', '1000.5000');
    });

    it('deletes a conversion', function () {
        $conversion = UnitConversion::factory()->create();

        $this->deleteJson("{$this->endpoint}/{$conversion->id}")->assertOk();

        $this->assertDatabaseMissing('unit_conversions', ['id' => $conversion->id]);
    });

    it('updates a scoped conversion when a global rule shares the same pair and ingredient_id is omitted', function () {
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 500,
        ]);

        $scoped = UnitConversion::factory()->create([
            'ingredient_id' => $this->ingredient->id,
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 450,
        ]);

        $this->putJson("{$this->endpoint}/{$scoped->id}", [
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 400,
        ])
            ->assertOk()
            ->assertJsonPath('data.multiplier', '400.0000')
            ->assertJsonPath('data.ingredient_id', $this->ingredient->id);

        expect($scoped->fresh()->ingredient_id)->toBe($this->ingredient->id);
    });

    it('returns 404 for an unknown conversion', function () {
        $this->getJson("{$this->endpoint}/999999")->assertNotFound();
    });
});

describe('graph validation', function () {

    beforeEach(function () {
        Sanctum::actingAs($this->admin);
    });

    it('rejects a cross-dimension conversion', function () {
        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->milliliter->id,
            'multiplier' => 1000,
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('allows mass to volume when the rule is ingredient-specific', function () {
        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->milliliter->id,
            'multiplier' => 1000,
            'ingredient_id' => $this->ingredient->id,
        ])->assertStatus(Response::HTTP_CREATED)
            ->assertJsonPath('data.ingredient_id', $this->ingredient->id);
    });

    it('rejects packaging to mass globally', function () {
        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kotak->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => 500,
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('rejects a conversion that closes a cycle', function () {
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
        ]);

        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->gram->id,
            'to_unit_id' => $this->kilogram->id,
            'multiplier' => 0.001,
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });

    it('rejects a non-positive multiplier', function (int $multiplier) {
        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
            'multiplier' => $multiplier,
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['multiplier']);
    })->with([0, -5]);

    it('rejects the same unit on both sides', function () {
        $this->postJson($this->endpoint, [
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->kilogram->id,
            'multiplier' => 1,
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
            ->assertJsonValidationErrors(['to_unit_id']);
    });

    it('rejects an update that would close a cycle', function () {
        UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->kilogram->id,
            'to_unit_id' => $this->gram->id,
        ]);

        $conversion = UnitConversion::factory()->create([
            'ingredient_id' => null,
            'from_unit_id' => $this->gram->id,
            'to_unit_id' => $this->milliliter->id,
        ]);

        $this->putJson("{$this->endpoint}/{$conversion->id}", [
            'from_unit_id' => $this->gram->id,
            'to_unit_id' => $this->kilogram->id,
            'multiplier' => 0.001,
        ])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    });
});
