<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

it('returns correct JSON schema for cashier shift history (API Contract)', function () {
    Sanctum::actingAs($this->admin);

    $response = $this->getJson('/api/v1/backoffice/cashier-shifts');

    $response->assertStatus(Response::HTTP_OK)
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id',
                    'user_id',
                    'shift_id',
                    'opening_balance',
                    'closing_balance',
                    'expected_balance',
                    'variance',
                    'status',
                    'started_at',
                    'ended_at',
                    'notes',
                ],
            ],
            'links',
            'meta',
        ]);
});

it('returns paginated results with correct meta (API Contract)', function () {
    Sanctum::actingAs($this->admin);

    // Create additional closed shifts
    CashierShift::factory()->closed()->count(20)->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->morningShift->id,
        'started_at' => now()->subDays(4),
        'ended_at' => now()->subDays(4)->addHours(8),
    ]);

    $response = $this->getJson('/api/v1/backoffice/cashier-shifts?per_page=10&page=1');

    $response->assertStatus(Response::HTTP_OK)
        ->assertJsonCount(10, 'data')
        ->assertJsonStructure([
            'data',
            'links' => [
                'first',
                'last',
                'prev',
                'next',
            ],
            'meta' => [
                'current_page',
                'from',
                'last_page',
                'path',
                'per_page',
                'to',
                'total',
            ],
        ]);
});

// ==========================================
// 2. SECURITY & AUTHORIZATION TESTING
// ==========================================

it('filters cashier shifts by open status (Filter)', function () {
    Sanctum::actingAs($this->admin);

    $response = $this->getJson('/api/v1/backoffice/cashier-shifts?status='.CashierShift::STATUS_OPEN);

    $response->assertStatus(Response::HTTP_OK)
        ->assertJsonCount(1, 'data')
        ->assertJsonFragment([
            'status' => CashierShift::STATUS_OPEN,
        ]);
});

it('filters cashier shifts by closed status (Filter)', function () {
    Sanctum::actingAs($this->admin);

    $response = $this->getJson('/api/v1/backoffice/cashier-shifts?status='.CashierShift::STATUS_CLOSED);

    $response->assertStatus(Response::HTTP_OK)
        ->assertJsonCount(3, 'data'); // closed + forceClosed + varianceShift
});

it('filters cashier shifts by user (Filter)', function () {
    Sanctum::actingAs($this->admin);

    $response = $this->getJson('/api/v1/backoffice/cashier-shifts?user_id='.$this->cashier->id);

    $response->assertStatus(Response::HTTP_OK)
        ->assertJsonCount(3, 'data'); // open + closed + forceClosed
});

it('filters cashier shifts by date (Filter)', function () {
    Sanctum::actingAs($this->admin);

    $today = now()->toDateString();

    $response = $this->getJson('/api/v1/backoffice/cashier-shifts?date='.$today);

    $response->assertStatus(Response::HTTP_OK)
        ->assertJsonCount(1, 'data') // Only the open shift from today
        ->assertJsonFragment([
            'id' => $this->openCashierShift->id,
        ]);
});

it('filters cashier shifts by date range (Filter)', function () {
    Sanctum::actingAs($this->admin);

    $fromDate = now()->subDays(2)->toDateString();
    $toDate = now()->toDateString();

    $response = $this->getJson(
        '/api/v1/backoffice/cashier-shifts?date_from='.$fromDate.'&date_to='.$toDate
    );

    $response->assertStatus(Response::HTTP_OK)
        ->assertJsonCount(3, 'data'); // open (today) + forceClosed (2 days ago) + varianceShift (3 days ago)
});

// ==========================================
// 8. PERFORMANCE TESTING
// ==========================================

it('responds within acceptable time for cashier shift history', function () {
    Sanctum::actingAs($this->admin);

    $startTime = microtime(true);

    $response = $this->getJson('/api/v1/backoffice/cashier-shifts');

    $endTime = microtime(true);
    $responseTime = ($endTime - $startTime) * 1000;

    $response->assertStatus(Response::HTTP_OK);

    expect($responseTime)->toBeLessThan(500);
});

it('caps per_page at 100 on the cashier shift history', function () {
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/backoffice/cashier-shifts?per_page=1000')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 100);
});

it('clamps per_page to at least 1 on the cashier shift history', function () {
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/v1/backoffice/cashier-shifts?per_page=0')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 1);

    $this->getJson('/api/v1/backoffice/cashier-shifts?per_page=-5')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 1);
});
