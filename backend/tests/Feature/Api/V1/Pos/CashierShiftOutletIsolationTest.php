<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\Shift;
use App\Models\User;
use App\Models\UserOutlet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    $pin = Hash::make('123456');

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'pin_code' => $pin]);
    $this->cashierA = User::factory()->create(['role' => Role::Cashier->value, 'pin_code' => $pin]);
    $this->cashierB = User::factory()->create(['role' => Role::Cashier->value, 'pin_code' => $pin]);
    $this->receiver = User::factory()->create(['role' => Role::Cashier->value, 'pin_code' => $pin]);

    foreach ([$this->cashierA, $this->cashierB, $this->receiver] as $u) {
        // assigned later per outlet in tests; default to outletA below
    }

    $this->outletA = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->outletB = Outlet::factory()->create(['code' => 'OUTLET-02']);

    foreach ([$this->cashierA, $this->cashierB, $this->receiver] as $u) {
        UserOutlet::factory()->create([
            'user_id' => $u->id,
            'outlet_id' => $this->outletA->id,
            'is_primary' => true,
        ]);
        UserOutlet::factory()->create([
            'user_id' => $u->id,
            'outlet_id' => $this->outletB->id,
            'is_primary' => false,
        ]);
    }

    $this->shiftA = Shift::factory()->create(['outlet_id' => $this->outletA->id, 'is_active' => true]);
    $this->shiftB = Shift::factory()->create(['outlet_id' => $this->outletB->id, 'is_active' => true]);

    $this->shift = $this->shiftA;

    $this->useOutlet = function (Outlet $outlet): void {
        config(['outlet.default_code' => $outlet->code]);
        $this->app->forgetScopedInstances();
    };

    $this->startShift = fn (User $user, ?Shift $shift = null) => $this->postJson('/api/v1/pos/shifts/start', [
        'shift_id' => ($shift ?? $this->shift)->id,
        'opening_balance' => 100000,
        'pin_code' => '123456',
    ]);
});

it('records the outlet of the current context when a shift starts', function (string $outletKey) {
    $outlet = $this->{$outletKey};

    Sanctum::actingAs($this->cashierA);
    ($this->useOutlet)($outlet);

    $shift = $outlet === $this->outletA ? $this->shiftA : $this->shiftB;
    ($this->startShift)($this->cashierA, $shift)->assertCreated();

    $this->assertDatabaseHas('cashier_shifts', [
        'user_id' => $this->cashierA->id,
        'outlet_id' => $outlet->id,
    ]);
})->with(['outletA', 'outletB']);

it('resumes the shift with its own outlet', function () {
    $shift = CashierShift::factory()->create([
        'user_id' => $this->cashierA->id,
        'outlet_id' => $this->outletB->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    Sanctum::actingAs($this->cashierA);

    $this->getJson('/api/v1/pos/shifts/current')
        ->assertOk()
        ->assertJsonPath('data.id', $shift->id);

    expect($shift->fresh()->outlet_id)->toBe($this->outletB->id);
});

it('preserves the outlet across a handover', function () {
    $shift = CashierShift::factory()->create([
        'user_id' => $this->cashierA->id,
        'outlet_id' => $this->outletA->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    Sanctum::actingAs($this->cashierA);
    ($this->useOutlet)($this->outletA);

    $this->postJson("/api/v1/pos/shifts/{$shift->id}/handover", [
        'to_user_id' => $this->receiver->id,
        'pin_code' => '123456',
        'to_user_pin' => '123456',
        'amount_counted' => '100000.00',
        'notes' => 'Handover',
    ])->assertOk();

    $this->assertDatabaseHas('cashier_shifts', [
        'id' => $shift->id,
        'user_id' => $this->receiver->id,
        'outlet_id' => $this->outletA->id,
    ]);
    $this->assertDatabaseHas('cashier_shift_handovers', ['cashier_shift_id' => $shift->id]);
});

it('rejects a handover when the shift belongs to another outlet', function () {
    $shift = CashierShift::factory()->create([
        'user_id' => $this->cashierA->id,
        'outlet_id' => $this->outletA->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    Sanctum::actingAs($this->cashierA);
    ($this->useOutlet)($this->outletB);

    $this->postJson("/api/v1/pos/shifts/{$shift->id}/handover", [
        'to_user_id' => $this->receiver->id,
        'pin_code' => '123456',
        'to_user_pin' => '123456',
        'amount_counted' => '100000.00',
        'notes' => 'Handover',
    ])->assertStatus(Response::HTTP_CONFLICT)
        ->assertJsonPath('message', 'Handover failed: the shift belongs to another outlet.');
});

it('preserves the outlet on a force close', function () {
    $shift = CashierShift::factory()->create([
        'user_id' => $this->cashierA->id,
        'outlet_id' => $this->outletB->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    Sanctum::actingAs($this->admin);
    ($this->useOutlet)($this->outletB);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/backoffice/cashier-shifts/{$shift->id}/force-close", [
            'expected_version' => 0,
            'closing_balance' => '100000.00',
            'notes' => 'Device crash',
        ])->assertOk();

    $this->assertDatabaseHas('cashier_shifts', [
        'id' => $shift->id,
        'status' => CashierShift::STATUS_CLOSED,
        'outlet_id' => $this->outletB->id,
    ]);
});
