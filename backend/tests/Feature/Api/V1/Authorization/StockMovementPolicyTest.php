<?php

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $this->manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]);
    $this->category = RawMaterialCategory::factory()->create(['name' => 'Syrup']);
    $this->material = RawMaterial::factory()->create([
        'category_id' => $this->category->id,
        'sku' => 'MAT-001',
        'name' => 'Sugar',
        'unit' => 'gr',
        'minimum_stock' => 10,
        'is_active' => true,
    ]);
});

dataset('inventory_allowed', [
    'admin' => [fn () => 'admin'],
    'manager' => [fn () => 'manager'],
    'inventory' => [fn () => 'inventory'],
]);

dataset('inventory_forbidden', [
    'cashier' => [fn () => 'cashier'],
]);

it('allows stock movement viewAny for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/inventory/movements')->assertStatus(Response::HTTP_OK);
})->with('inventory_allowed');

it('forbids stock movement viewAny for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/inventory/movements')->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('allows stock movement create for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/inventory/movements', [
        'raw_material_id' => $this->material->id,
        'movement_type' => 'IN',
        'quantity' => 5,
        'reason' => 'Restock',
    ])->assertStatus(Response::HTTP_CREATED);
})->with('inventory_allowed');

it('forbids stock movement create for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/inventory/movements', [
        'raw_material_id' => $this->material->id,
        'movement_type' => 'IN',
        'quantity' => 5,
        'reason' => 'Restock',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');
