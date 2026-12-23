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

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'admin_test']);
    $this->manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'manager_test']);
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'cashier_test']);

    $this->morningShift = Shift::factory()->create([
        'name' => 'Morning Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'is_active' => true,
    ]);

    $this->openCashierShift = CashierShift::factory()->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->morningShift->id,
        'opening_balance' => '100000.00',
        'status' => CashierShift::STATUS_OPEN,
        'started_at' => now()->subHours(4),
    ]);

    $this->closedCashierShift = CashierShift::factory()->closed()->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->morningShift->id,
        'started_at' => now()->subDays(1)->subHours(4),
        'ended_at' => now()->subDays(1),
    ]);

    $this->key = fn (): string => (string) Str::uuid();

    $this->forceClose = fn (array $overrides = [], ?string $key = null, int $shiftId = 0) => $this
        ->withHeader('Idempotency-Key', $key ?? ($this->key)())
        ->postJson(
            '/api/v1/backoffice/cashier-shifts/'.($shiftId ?: $this->openCashierShift->id).'/force-close',
            array_merge([
                'expected_version' => 0,
                'closing_balance' => '100000.00',
                'notes' => 'Force close test',
            ], $overrides),
        );
});

describe('force close', function () {

    it('returns the Z-Report contract for a counted force close', function () {
        Sanctum::actingAs($this->admin);

        ($this->forceClose)()
            ->assertOk()
            ->assertJsonPath('message', 'Shift has been forcefully closed by manager.')
            ->assertJsonPath('data.shift_id', $this->openCashierShift->id)
            ->assertJsonPath('data.reconciliation_type', 'force_close_counted')
            ->assertJsonPath('data.expected_balance', '100000.00')
            ->assertJsonPath('data.closing_balance', '100000.00')
            ->assertJsonPath('data.variance', '0.00')
            ->assertJsonPath('data.blind_close_applied', false)
            ->assertJsonPath('shift.status', CashierShift::STATUS_CLOSED)
            ->assertJsonPath('shift.reconciliation_status', CashierShift::RECONCILIATION_RECONCILED);
    });

    it('records a shortage from the server expectation', function () {
        Sanctum::actingAs($this->admin);

        ($this->forceClose)(['closing_balance' => '85000.00'])->assertOk();

        $this->assertDatabaseHas('cashier_shifts', [
            'id' => $this->openCashierShift->id,
            'status' => CashierShift::STATUS_CLOSED,
            'closing_balance' => '85000.00',
            'expected_balance' => '100000.00',
            'variance' => '-15000.00',
            'closed_by_user_id' => $this->admin->id,
        ]);
    });

    it('cuts the session into pending_count when the drawer is not counted', function () {
        Sanctum::actingAs($this->admin);

        ($this->forceClose)(['closing_balance' => null, 'notes' => 'Cashier unreachable'])
            ->assertOk()
            ->assertJsonPath('shift.status', CashierShift::STATUS_CLOSED)
            ->assertJsonPath('shift.reconciliation_status', CashierShift::RECONCILIATION_PENDING_COUNT)
            ->assertJsonPath('shift.closing_balance', null)
            ->assertJsonPath('shift.expected_balance', null)
            ->assertJsonPath('data.id', $this->openCashierShift->id);

        expect($this->openCashierShift->fresh()->ended_at)->not->toBeNull();
    });

    it('prepends the manager prefix to notes', function () {
        Sanctum::actingAs($this->admin);

        ($this->forceClose)(['notes' => 'Emergency situation'])->assertOk();

        expect((string) $this->openCashierShift->fresh()->notes)
            ->toContain('FORCE CLOSED BY MANAGER:')
            ->toContain('Emergency situation');
    });

    it('rejects an already closed shift', function () {
        Sanctum::actingAs($this->admin);

        ($this->forceClose)([], null, $this->closedCashierShift->id)
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'shift_not_open');
    });

    it('returns 404 for a non-existent shift', function () {
        Sanctum::actingAs($this->admin);

        ($this->forceClose)([], null, 99999)->assertNotFound();
    });

    it('rejects a stale expected_version', function () {
        Sanctum::actingAs($this->admin);

        ($this->forceClose)(['expected_version' => 3])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'version_conflict');
    });

    it('replays the same key and payload', function () {
        Sanctum::actingAs($this->admin);
        $key = ($this->key)();

        $first = ($this->forceClose)([], $key)->assertOk();
        $second = ($this->forceClose)([], $key)->assertOk();

        expect($second->headers->get('Idempotent-Replay'))->toBe('true')
            ->and($second->json('data.id'))->toBe($first->json('data.id'));
    });

    it('validates the payload', function () {
        Sanctum::actingAs($this->admin);

        $this->withHeader('Idempotency-Key', ($this->key)())
            ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/force-close", [
                'closing_balance' => '-1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_version', 'notes', 'closing_balance']);
    });

    it('handles two sequential force closes safely', function () {
        Sanctum::actingAs($this->admin);

        $first = ($this->forceClose)();
        $second = ($this->forceClose)();

        expect($first->getStatusCode())->toBe(Response::HTTP_OK)
            ->and($second->getStatusCode())->toBe(Response::HTTP_CONFLICT);
    });

    it('responds within an acceptable time', function () {
        Sanctum::actingAs($this->admin);

        $start = microtime(true);
        ($this->forceClose)()->assertOk();
        $elapsed = (microtime(true) - $start) * 1000;

        expect($elapsed)->toBeLessThan(500);
    });
});

describe('reconcile', function () {

    it('completes a pending_count shift once and rejects a second reconcile', function () {
        Sanctum::actingAs($this->admin);

        ($this->forceClose)(['closing_balance' => null])->assertOk();

        $shift = $this->openCashierShift->fresh();

        $this->withHeader('Idempotency-Key', ($this->key)())
            ->postJson("/api/v1/backoffice/cashier-shifts/{$shift->id}/reconcile", [
                'expected_version' => $shift->version,
                'closing_balance' => '95000.00',
                'notes' => 'Hitung fisik selesai',
            ])
            ->assertOk()
            ->assertJsonPath('data.reconciliation_type', 'force_close_reconciled')
            ->assertJsonPath('data.closing_balance', '95000.00')
            ->assertJsonPath('data.variance', '-5000.00')
            ->assertJsonPath('shift.reconciliation_status', CashierShift::RECONCILIATION_RECONCILED);

        $this->withHeader('Idempotency-Key', ($this->key)())
            ->postJson("/api/v1/backoffice/cashier-shifts/{$shift->id}/reconcile", [
                'expected_version' => $shift->fresh()->version,
                'closing_balance' => '95000.00',
            ])
            ->assertStatus(Response::HTTP_CONFLICT);
    });

    it('rejects reconciling an open shift', function () {
        Sanctum::actingAs($this->admin);

        $this->withHeader('Idempotency-Key', ($this->key)())
            ->postJson("/api/v1/backoffice/cashier-shifts/{$this->openCashierShift->id}/reconcile", [
                'expected_version' => 0,
                'closing_balance' => '100000.00',
            ])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'invalid_reconciliation_state');
    });
});
