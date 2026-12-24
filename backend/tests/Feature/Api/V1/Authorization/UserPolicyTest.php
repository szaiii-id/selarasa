<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use App\Models\UserOutlet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $outlet = Outlet::query()->firstOrCreate(
        ['code' => 'OUTLET-01'],
        ['name' => 'Outlet Utama', 'timezone' => 'Asia/Makassar', 'is_active' => true]
    );

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $this->manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]);
    $this->inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]);
    $this->target = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]);

    foreach ([$this->manager, $this->cashier, $this->inventory, $this->target] as $u) {
        UserOutlet::factory()->create(['user_id' => $u->id, 'outlet_id' => $outlet->id, 'is_primary' => true]);
    }
});

dataset('user_management_allowed', [
    'admin' => [fn () => 'admin'],
    'manager' => [fn () => 'manager'],
]);

dataset('user_management_forbidden', [
    'cashier' => [fn () => 'cashier'],
    'inventory' => [fn () => 'inventory'],
]);

it('allows user viewAny for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/users')->assertStatus(Response::HTTP_OK);
})->with('user_management_allowed');

it('forbids user viewAny for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/users')->assertStatus(Response::HTTP_FORBIDDEN);
})->with('user_management_forbidden');

it('allows user view for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson("/api/v1/backoffice/users/{$this->target->id}")->assertStatus(Response::HTTP_OK);
})->with('user_management_allowed');

it('forbids user view for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson("/api/v1/backoffice/users/{$this->target->id}")->assertStatus(Response::HTTP_FORBIDDEN);
})->with('user_management_forbidden');

it('allows user create for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/users', [
        'name' => 'New User',
        'username' => 'new_user_'.$actor(),
        'password' => 'password123',
        'pin_code' => '123456',
        'role' => Role::Cashier->value,
        'is_active' => true,
    ])->assertStatus(Response::HTTP_CREATED);
})->with('user_management_allowed');

it('forbids user create for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/users', [
        'name' => 'New User',
        'username' => 'new_user_'.$actor(),
        'password' => 'password123',
        'pin_code' => '123456',
        'role' => Role::Cashier->value,
        'is_active' => true,
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('user_management_forbidden');

it('allows user update for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->putJson("/api/v1/backoffice/users/{$this->target->id}", [
        'name' => 'Updated Name',
    ])->assertStatus(Response::HTTP_OK);
})->with('user_management_allowed');

it('forbids user update for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->putJson("/api/v1/backoffice/users/{$this->target->id}", [
        'name' => 'Updated Name',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('user_management_forbidden');

it('allows user deactivate for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $target = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]));
    $this->patchJson("/api/v1/backoffice/users/{$target->id}/deactivate")->assertStatus(Response::HTTP_OK);
})->with('user_management_allowed');

it('forbids user deactivate for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->patchJson("/api/v1/backoffice/users/{$this->target->id}/deactivate")->assertStatus(Response::HTTP_FORBIDDEN);
})->with('user_management_forbidden');

it('allows user activate for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $target = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => false]));
    $this->patchJson("/api/v1/backoffice/users/{$target->id}/activate")->assertStatus(Response::HTTP_OK);
})->with('user_management_allowed');

it('forbids user activate for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $target = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => false]);
    $this->patchJson("/api/v1/backoffice/users/{$target->id}/activate")->assertStatus(Response::HTTP_FORBIDDEN);
})->with('user_management_forbidden');

it('allows user delete for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $target = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]));
    $this->deleteJson("/api/v1/backoffice/users/{$target->id}")->assertStatus(Response::HTTP_NO_CONTENT);
})->with('user_management_allowed');

it('forbids user delete for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->deleteJson("/api/v1/backoffice/users/{$this->target->id}")->assertStatus(Response::HTTP_FORBIDDEN);
})->with('user_management_forbidden');

// Direct policy (Gate) checks: the HTTP tests above exercise the routes, these
// pin the policy decision itself for the target-based abilities.
it('denies user target abilities to a cashier at the gate', function (string $ability) {
    expect(Gate::forUser($this->cashier)->allows($ability, $this->target))->toBeFalse();
})->with(['view', 'update', 'deactivate', 'activate', 'delete']);

it('denies user target abilities to an inventory user at the gate', function (string $ability) {
    expect(Gate::forUser($this->inventory)->allows($ability, $this->target))->toBeFalse();
})->with(['view', 'update', 'deactivate', 'activate', 'delete']);
