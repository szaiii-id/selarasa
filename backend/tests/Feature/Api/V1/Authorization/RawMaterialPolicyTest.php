<?php

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]));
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

it('allows material viewAny for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/inventory/materials')->assertStatus(Response::HTTP_OK);
})->with('inventory_allowed');

it('forbids material viewAny for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/inventory/materials')->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('allows material view for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}")->assertStatus(Response::HTTP_OK);
})->with('inventory_allowed');

it('forbids material view for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson("/api/v1/backoffice/inventory/materials/{$this->material->id}")->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('allows material create for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/inventory/materials', [
        'category_id' => $this->category->id,
        'sku' => 'SKU-'.$actor(),
        'name' => 'Material '.$actor(),
        'unit' => 'gr',
        'minimum_stock' => 5,
        'is_active' => true,
    ])->assertStatus(Response::HTTP_CREATED);
})->with('inventory_allowed');

it('forbids material create for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/inventory/materials', [
        'category_id' => $this->category->id,
        'sku' => 'SKU-'.$actor(),
        'name' => 'Material '.$actor(),
        'unit' => 'gr',
        'minimum_stock' => 5,
        'is_active' => true,
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('allows material update for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
        'category_id' => $this->category->id,
        'sku' => $this->material->sku,
        'name' => 'Updated '.$actor(),
        'unit' => 'gr',
        'minimum_stock' => 10,
        'is_active' => true,
    ])->assertStatus(Response::HTTP_OK);
})->with('inventory_allowed');

it('forbids material update for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->putJson("/api/v1/backoffice/inventory/materials/{$this->material->id}", [
        'category_id' => $this->category->id,
        'sku' => $this->material->sku,
        'name' => 'Updated '.$actor(),
        'unit' => 'gr',
        'minimum_stock' => 10,
        'is_active' => true,
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('denies deleting a material at the gate for cashier', function () {
    expect(Gate::forUser($this->cashier)->allows('delete', $this->material))->toBeFalse();
});
