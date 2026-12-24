<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $outlet = Outlet::query()->firstOrCreate(['code' => 'OUTLET-01'], ['name' => 'Outlet Utama', 'timezone' => 'Asia/Makassar', 'is_active' => true]);

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'pin_code' => Hash::make('123456')]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'pin_code' => Hash::make('123456')]), $outlet);
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'pin_code' => Hash::make('123456')]), $outlet);
    $this->inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true, 'pin_code' => Hash::make('123456')]), $outlet);

    $this->masterShift = Shift::factory()->create(['name' => 'Morning', 'start_time' => '08:00', 'end_time' => '16:00', 'is_active' => true]);
    $this->openShift = CashierShift::factory()->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->masterShift->id,
        'opening_balance' => 100000,
        'status' => CashierShift::STATUS_OPEN,
        'started_at' => now()->subHour(),
    ]);
});

dataset('bo_cashier_shift_allowed', [
    'admin' => [fn () => 'admin'],
    'manager' => [fn () => 'manager'],
]);

dataset('bo_cashier_shift_forbidden', [
    'cashier' => [fn () => 'cashier'],
    'inventory' => [fn () => 'inventory'],
]);

dataset('pos_shift_allowed', [
    'admin' => [fn () => 'admin'],
    'manager' => [fn () => 'manager'],
    'cashier' => [fn () => 'cashier'],
]);

dataset('pos_shift_forbidden', [
    'inventory' => [fn () => 'inventory'],
]);

// Back Office: index
it('allows backoffice cashier-shift viewAny for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/cashier-shifts')->assertStatus(Response::HTTP_OK);
})->with('bo_cashier_shift_allowed');

it('forbids backoffice cashier-shift viewAny for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/backoffice/cashier-shifts')->assertStatus(Response::HTTP_FORBIDDEN);
})->with('bo_cashier_shift_forbidden');

// Back Office: force close
it('allows forceClose for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openShift->id}/force-close", [
            'expected_version' => 0,
            'closing_balance' => '100000.00',
            'notes' => 'Device crash',
        ])->assertStatus(Response::HTTP_OK);
})->with('bo_cashier_shift_allowed');

it('forbids forceClose for forbidden roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson("/api/v1/backoffice/cashier-shifts/{$this->openShift->id}/force-close", [
        'expected_version' => 0,
        'closing_balance' => '100000.00',
        'notes' => 'Device crash',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('bo_cashier_shift_forbidden');

// Direct policy (Gate) checks for the negative cases.
it('denies forceClose at the gate for forbidden roles', function (callable $actor) {
    expect(Gate::forUser($this->{$actor()})->allows('forceClose', $this->openShift))->toBeFalse();
})->with('bo_cashier_shift_forbidden');

it('only lets the owner or a monitor view a shift at the gate', function () {
    $otherCashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]));

    expect(Gate::forUser($this->cashier)->allows('view', $this->openShift))->toBeTrue()
        ->and(Gate::forUser($otherCashier)->allows('view', $this->openShift))->toBeFalse()
        ->and(Gate::forUser($this->inventory)->allows('view', $this->openShift))->toBeFalse();
});

// POS: current
it('allows POS current shift for allowed roles', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/pos/shifts/current')->assertStatus(Response::HTTP_OK);
})->with('pos_shift_allowed');

it('forbids POS current shift for inventory', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->getJson('/api/v1/pos/shifts/current')->assertStatus(Response::HTTP_FORBIDDEN);
})->with('pos_shift_forbidden');

// POS: start
it('allows POS start shift for allowed roles', function (callable $actor) {
    $user = $this->{$actor()};
    Sanctum::actingAs($user);
    $response = $this->postJson('/api/v1/pos/shifts/start', [
        'shift_id' => $this->masterShift->id,
        'opening_balance' => 100000,
        'pin_code' => '123456',
        'notes' => 'start',
    ]);
    expect($response->status())->not->toBe(Response::HTTP_FORBIDDEN);
})->with('pos_shift_allowed');

it('forbids POS start shift for inventory', function (callable $actor) {
    Sanctum::actingAs($this->{$actor()});
    $this->postJson('/api/v1/pos/shifts/start', [
        'shift_id' => $this->masterShift->id,
        'opening_balance' => 100000,
        'pin_code' => '123456',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
})->with('pos_shift_forbidden');

// POS: close (owner is cashier; policy allows pos roles, service enforces ownership)
it('allows POS close shift for owner role (cashier)', function () {
    Sanctum::actingAs($this->cashier);
    $response = $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/pos/shifts/{$this->openShift->id}/close", [
            'expected_version' => 0,
            'closing_balance' => '100000.00',
            'pin_code' => '123456',
        ]);
    expect($response->status())->not->toBe(Response::HTTP_FORBIDDEN);
});

it('forbids POS close shift for inventory', function () {
    Sanctum::actingAs($this->inventory);
    $this->postJson("/api/v1/pos/shifts/{$this->openShift->id}/close", [
        'expected_version' => 0,
        'closing_balance' => '100000.00',
        'pin_code' => '123456',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
});

// POS: handover
it('allows POS handover for owner role (cashier)', function () {
    Sanctum::actingAs($this->cashier);
    $response = $this->postJson("/api/v1/pos/shifts/{$this->openShift->id}/handover", [
        'to_user_id' => $this->manager->id,
        'to_user_pin' => '123456',
        'pin_code' => '123456',
        'amount_counted' => '100000.00',
    ]);
    expect($response->status())->not->toBe(Response::HTTP_FORBIDDEN);
});

it('forbids POS handover for inventory', function () {
    Sanctum::actingAs($this->inventory);
    $this->postJson("/api/v1/pos/shifts/{$this->openShift->id}/handover", [
        'to_user_id' => $this->manager->id,
        'to_user_pin' => '123456',
        'pin_code' => '123456',
        'amount_counted' => '100000.00',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
});
