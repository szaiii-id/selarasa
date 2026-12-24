<?php

use App\Enums\Role;
use App\Models\RawMaterialCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]));
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]));
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]));
    $this->category = RawMaterialCategory::factory()->create(['name' => 'Syrup']);
});

dataset('inventory_allowed', [
    'admin' => [fn () => 'admin'],
    'manager' => [fn () => 'manager'],
    'inventory' => [fn () => 'inventory'],
]);

dataset('inventory_forbidden', [
    'cashier' => [fn () => 'cashier'],
]);

it('allows category viewAny for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/inventory/categories')->assertStatus(Response::HTTP_OK);
})->with('inventory_allowed');

it('forbids category viewAny for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/inventory/categories')->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('allows category view for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson("/api/v1/backoffice/inventory/categories/{$this->category->id}")->assertStatus(Response::HTTP_OK);
})->with('inventory_allowed');

it('forbids category view for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson("/api/v1/backoffice/inventory/categories/{$this->category->id}")->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('allows category create for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/inventory/categories', [
        'name' => 'Cat '.$actor(),
        'description' => 'desc',
    ])->assertStatus(Response::HTTP_CREATED);
})->with('inventory_allowed');

it('forbids category create for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/inventory/categories', [
        'name' => 'Cat '.$actor(),
        'description' => 'desc',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('allows category update for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->putJson("/api/v1/backoffice/inventory/categories/{$this->category->id}", [
        'name' => 'Updated '.$actor(),
    ])->assertStatus(Response::HTTP_OK);
})->with('inventory_allowed');

it('forbids category update for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->putJson("/api/v1/backoffice/inventory/categories/{$this->category->id}", [
        'name' => 'Updated '.$actor(),
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');

it('allows category delete for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $cat = RawMaterialCategory::factory()->create(['name' => 'Del '.$actor()]);
    $this->deleteJson("/api/v1/backoffice/inventory/categories/{$cat->id}")->assertStatus(Response::HTTP_OK);
})->with('inventory_allowed');

it('forbids category delete for cashier', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->deleteJson("/api/v1/backoffice/inventory/categories/{$this->category->id}")->assertStatus(Response::HTTP_FORBIDDEN);
})->with('inventory_forbidden');
