<?php

use App\Enums\Role;
use App\Models\Shift;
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
    $this->shift = Shift::factory()->create(['name' => 'Morning', 'start_time' => '08:00', 'end_time' => '16:00', 'is_active' => true]);
});

dataset('shift_allowed', [
    'admin' => [fn () => 'admin'],
    'manager' => [fn () => 'manager'],
]);

dataset('shift_forbidden', [
    'cashier' => [fn () => 'cashier'],
    'inventory' => [fn () => 'inventory'],
]);

it('allows shift viewAny for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/shifts')->assertStatus(Response::HTTP_OK);
})->with('shift_allowed');

it('forbids shift viewAny for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/shifts')->assertStatus(Response::HTTP_FORBIDDEN);
})->with('shift_forbidden');

it('allows shift active list for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/shifts/active')->assertStatus(Response::HTTP_OK);
})->with('shift_allowed');

it('forbids shift active list for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/shifts/active')->assertStatus(Response::HTTP_FORBIDDEN);
})->with('shift_forbidden');

it('allows shift create for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/shifts', [
        'name' => 'Shift '.$actor(),
        'start_time' => '09:00',
        'end_time' => '17:00',
        'is_active' => true,
    ])->assertStatus(Response::HTTP_CREATED);
})->with('shift_allowed');

it('forbids shift create for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/backoffice/shifts', [
        'name' => 'Shift '.$actor(),
        'start_time' => '09:00',
        'end_time' => '17:00',
        'is_active' => true,
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('shift_forbidden');

it('allows shift update for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->putJson("/api/v1/backoffice/shifts/{$this->shift->id}", [
        'name' => 'Updated '.$actor(),
        'start_time' => '08:00',
        'end_time' => '16:00',
        'is_active' => true,
    ])->assertStatus(Response::HTTP_OK);
})->with('shift_allowed');

it('forbids shift update for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->putJson("/api/v1/backoffice/shifts/{$this->shift->id}", [
        'name' => 'Updated '.$actor(),
        'start_time' => '08:00',
        'end_time' => '16:00',
        'is_active' => true,
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('shift_forbidden');

it('allows shift delete for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $shift = Shift::factory()->create(['name' => 'Del '.$actor(), 'start_time' => '10:00', 'end_time' => '18:00']);
    $this->deleteJson("/api/v1/backoffice/shifts/{$shift->id}")->assertStatus(Response::HTTP_NO_CONTENT);
})->with('shift_allowed');

it('forbids shift delete for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->deleteJson("/api/v1/backoffice/shifts/{$this->shift->id}")->assertStatus(Response::HTTP_FORBIDDEN);
})->with('shift_forbidden');

it('denies viewing a shift at the gate for forbidden roles', function (callable $actor) {
    expect(Gate::forUser($this->{$actor()})->allows('view', $this->shift))->toBeFalse();
})->with('shift_forbidden');
