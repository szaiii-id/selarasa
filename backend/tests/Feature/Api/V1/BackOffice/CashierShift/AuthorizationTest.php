<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    // Create users with different roles
    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_test',
    ]);

    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_test',
    ]);
    assignOutlet($this->manager);

    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_test',
    ]);
    assignOutlet($this->cashier);

    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_test',
    ]);
    assignOutlet($this->inventory);

    $this->cashier2 = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier2_test',
    ]);

    // Create shift master data
    $this->morningShift = Shift::factory()->create([
        'name' => 'Morning Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'is_active' => true,
    ]);

    // Create open cashier shift
    $this->openCashierShift = CashierShift::factory()->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->morningShift->id,
        'opening_balance' => 100000,
        'status' => CashierShift::STATUS_OPEN,
        'started_at' => now()->subHours(4),
    ]);

    // Create closed cashier shift (normal close)
    $this->closedCashierShift = CashierShift::factory()->closed()->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->morningShift->id,
        'opening_balance' => 100000,
        'started_at' => now()->subDays(1)->subHours(4),
        'ended_at' => now()->subDays(1),
    ]);

    // Create force closed shift
    $this->forceClosedShift = CashierShift::factory()->forceClosed()->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->morningShift->id,
        'opening_balance' => 100000,
        'started_at' => now()->subDays(2)->subHours(4),
    ]);

    // Create shift with variance
    $this->varianceShift = CashierShift::factory()->withVariance(-15000)->create([
        'user_id' => $this->cashier2->id,
        'shift_id' => $this->morningShift->id,
        'opening_balance' => 100000,
        'started_at' => now()->subDays(3)->subHours(4),
    ]);
});

it('prevents unauthenticated users from accessing cashier shift history (Security)', function () {
    $this->getJson('/api/v1/backoffice/cashier-shifts')
        ->assertStatus(Response::HTTP_UNAUTHORIZED);
});

it('prevents unauthenticated users from force closing shifts (Security)', function () {
    $this->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
        'expected_version' => 0,
        'notes' => 'Test',
    ])->assertStatus(Response::HTTP_UNAUTHORIZED);
});

it('prevents cashiers from accessing backoffice cashier shift history (Authorization)', function () {
    Sanctum::actingAs($this->cashier);

    $this->getJson('/api/v1/backoffice/cashier-shifts')
        ->assertStatus(Response::HTTP_FORBIDDEN);
});

it('prevents cashiers from force closing shifts (Authorization)', function () {
    Sanctum::actingAs($this->cashier);

    $this->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
        'expected_version' => 0,
        'notes' => 'Test',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
});

it('prevents inventory from accessing cashier shift management (Authorization)', function () {
    Sanctum::actingAs($this->inventory);

    $this->getJson('/api/v1/backoffice/cashier-shifts')
        ->assertStatus(Response::HTTP_FORBIDDEN);

    $this->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
        'expected_version' => 0,
        'notes' => 'Test',
    ])->assertStatus(Response::HTTP_FORBIDDEN);
});

it('allows admin to access and force close shifts (Authorization)', function () {
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/backoffice/cashier-shifts')
        ->assertStatus(Response::HTTP_OK);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
            'expected_version' => 0,
            'closing_balance' => '90000.00',
            'notes' => 'Admin force close',
        ])->assertStatus(Response::HTTP_OK);
});

it('allows manager to access and force close shifts (Authorization)', function () {
    Sanctum::actingAs($this->manager);

    $this->getJson('/api/v1/backoffice/cashier-shifts')
        ->assertStatus(Response::HTTP_OK);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
            'expected_version' => 0,
            'closing_balance' => '90000.00',
            'notes' => 'Manager force close',
        ])->assertStatus(Response::HTTP_OK);
});

it('prevents inactive admin from accessing cashier shift endpoints (Security)', function () {
    $inactiveAdmin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => false,
    ]);

    Sanctum::actingAs($inactiveAdmin);

    $this->getJson('/api/v1/backoffice/cashier-shifts')
        ->assertStatus(Response::HTTP_FORBIDDEN);
});

// ==========================================
// 3. DATA INTEGRITY & STATE TRANSITION
// ==========================================
