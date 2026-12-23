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

    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_test',
    ]);

    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_test',
    ]);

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

it('handles validation error when expected version is missing', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
            'notes' => 'Missing expected version',
        ])
        ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
        ->assertJsonValidationErrors(['expected_version']);
});

it('handles validation error when notes are missing', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
            'expected_version' => 0,
        ])
        ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
        ->assertJsonValidationErrors(['notes']);
});

it('handles validation error when closing balance is negative', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
            'expected_version' => 0,
            'closing_balance' => '-5000',
            'notes' => 'Negative closing balance',
        ])
        ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
        ->assertJsonValidationErrors(['closing_balance']);
});

it('handles validation error when notes exceed max length', function () {
    Sanctum::actingAs($this->admin);

    $this->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
            'expected_version' => 0,
            'notes' => str_repeat('a', 501),
        ])
        ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY)
        ->assertJsonValidationErrors(['notes']);
});

// ==========================================
// 6. CONCURRENCY / RACE CONDITION
// ==========================================
