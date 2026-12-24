<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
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
    $this->outlet = Outlet::query()->firstOrCreate(
        ['code' => 'OUTLET-01'],
        ['name' => 'Outlet Utama', 'timezone' => 'Asia/Makassar', 'is_active' => true]
    );

    $this->admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'admin_test',
        'pin_code' => Hash::make('123456'),
    ]);

    $this->manager = User::factory()->create([
        'role' => Role::Manager->value,
        'is_active' => true,
        'username' => 'manager_test',
        'pin_code' => Hash::make('123456'),
    ]);

    UserOutlet::factory()->create([
        'user_id' => $this->manager->id,
        'outlet_id' => $this->outlet->id,
        'is_primary' => true,
    ]);

    $this->cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier_test',
        'pin_code' => Hash::make('123456'),
    ]);

    $this->cashier2 = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'cashier2_test',
        'pin_code' => Hash::make('567890'),
    ]);

    UserOutlet::factory()->create([
        'user_id' => $this->cashier2->id,
        'outlet_id' => $this->outlet->id,
        'is_primary' => true,
    ]);

    $this->inventory = User::factory()->create([
        'role' => Role::Inventory->value,
        'is_active' => true,
        'username' => 'inventory_test',
        'pin_code' => Hash::make('123456'),
    ]);

    $this->morningShift = Shift::factory()->create([
        'name' => 'Morning Shift',
        'start_time' => '08:00:00',
        'end_time' => '16:00:00',
        'is_active' => true,
        'outlet_id' => $this->outlet->id,
    ]);

    $this->eveningShift = Shift::factory()->create([
        'name' => 'Evening Shift',
        'start_time' => '16:00:00',
        'end_time' => '23:59:00',
        'is_active' => true,
        'outlet_id' => $this->outlet->id,
    ]);

    $this->openCashierShift = CashierShift::factory()->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->morningShift->id,
        'opening_balance' => '100000.00',
        'status' => CashierShift::STATUS_OPEN,
        'started_at' => now()->subHours(4),
        'outlet_id' => $this->outlet->id,
    ]);

    $this->idempotencyKey = fn (): string => (string) Str::uuid();

    $this->closePayload = fn (array $overrides = []): array => array_merge([
        'expected_version' => 0,
        'closing_balance' => '100000.00',
        'pin_code' => '123456',
    ], $overrides);

    $this->cashPayload = fn (array $overrides = []): array => array_merge([
        'type' => 'CASH_IN',
        'category' => 'petty_cash',
        'amount' => '50000.00',
        'reason' => 'Tambahan modal receh',
    ], $overrides);
});

// ==========================================
// 1. CURRENT SHIFT / BLIND CLOSE
// ==========================================

describe('current shift', function () {

    it('returns the blind allow-list while the shift is open', function () {
        Sanctum::actingAs($this->cashier);

        $this->getJson('/api/v1/pos/shifts/current')
            ->assertOk()
            ->assertJsonPath('message', 'Active shift session retrieved successfully.')
            ->assertJsonPath('data.id', $this->openCashierShift->id)
            ->assertJsonPath('data.status', CashierShift::STATUS_OPEN)
            ->assertJsonPath('data.opening_balance', '100000.00')
            ->assertJsonPath('data.reconciliation_status', CashierShift::RECONCILIATION_OPEN)
            ->assertJsonMissingPath('data.expected_balance')
            ->assertJsonMissingPath('data.variance')
            ->assertJsonMissingPath('data.closing_balance')
            ->assertJsonPath('reconciliation_policy.blind_close_enabled', true);
    });

    it('applies the blind allow-list to admin and manager too', function () {
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/v1/pos/shifts/current')->assertOk()->assertJsonMissingPath('data.expected_balance');

        Sanctum::actingAs($this->manager);
        $this->getJson('/api/v1/pos/shifts/current')->assertOk()->assertJsonMissingPath('data.expected_balance');
    });

    it('returns null data when there is no active shift', function () {
        Sanctum::actingAs($this->cashier2);

        $this->getJson('/api/v1/pos/shifts/current')
            ->assertOk()
            ->assertJson(['message' => 'No active shift session found.', 'data' => null]);
    });

    it('reveals the full shift only after it is closed', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)())
            ->assertOk();

        $this->getJson('/api/v1/pos/shifts/current')
            ->assertOk()
            ->assertJsonPath('data', null);
    });
});

// ==========================================
// 2. START SHIFT
// ==========================================

describe('start shift', function () {

    it('starts a shift and keeps money as a string', function () {
        Sanctum::actingAs($this->cashier2);

        $this->postJson('/api/v1/pos/shifts/start', [
            'shift_id' => $this->eveningShift->id,
            'opening_balance' => '150000.50',
            'pin_code' => '567890',
            'notes' => 'Evening shift start',
        ])
            ->assertCreated()
            ->assertJsonPath('data.user_id', $this->cashier2->id)
            ->assertJsonPath('data.opening_balance', '150000.50')
            ->assertJsonPath('data.status', CashierShift::STATUS_OPEN);

        $this->assertDatabaseHas('cashier_shifts', [
            'user_id' => $this->cashier2->id,
            'opening_balance' => '150000.50',
        ]);
    });

    it('rejects a second open shift for the same cashier', function () {
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/v1/pos/shifts/start', [
            'shift_id' => $this->eveningShift->id,
            'opening_balance' => '100000.00',
            'pin_code' => '123456',
        ])->assertConflict();
    });

    it('rejects a wrong PIN', function () {
        Sanctum::actingAs($this->cashier2);

        $this->postJson('/api/v1/pos/shifts/start', [
            'shift_id' => $this->eveningShift->id,
            'opening_balance' => '100000.00',
            'pin_code' => '999999',
        ])->assertForbidden()->assertJsonPath('message', 'Invalid PIN code. Access denied.');
    });

    it('validates the payload', function () {
        Sanctum::actingAs($this->cashier2);

        $this->postJson('/api/v1/pos/shifts/start', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shift_id', 'opening_balance', 'pin_code']);
    });

    it('rejects an inactive master shift', function () {
        Sanctum::actingAs($this->cashier2);
        $this->morningShift->update(['is_active' => false]);

        $this->postJson('/api/v1/pos/shifts/start', [
            'shift_id' => $this->morningShift->id,
            'opening_balance' => '100000.00',
            'pin_code' => '567890',
        ])->assertUnprocessable()->assertJsonValidationErrors('shift_id');
    });
});

// ==========================================
// 3. BLIND CLOSE
// ==========================================

describe('close shift', function () {

    it('computes the expected balance on the server and freezes the Z-Report', function () {
        Sanctum::actingAs($this->cashier);

        $response = $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)())
            ->assertOk()
            ->assertJsonPath('data.shift_id', $this->openCashierShift->id)
            ->assertJsonPath('data.expected_balance', '100000.00')
            ->assertJsonPath('data.closing_balance', '100000.00')
            ->assertJsonPath('data.variance', '0.00')
            ->assertJsonPath('data.variance_status', 'balanced')
            ->assertJsonPath('data.requires_variance_note', false)
            ->assertJsonPath('shift.status', CashierShift::STATUS_CLOSED)
            ->assertJsonPath('shift.expected_balance', '100000.00')
            ->assertJsonPath('shift.reconciliation_status', CashierShift::RECONCILIATION_RECONCILED);

        expect($response->headers->get('Idempotent-Replay'))->toBeNull();
    });

    it('reports over and short variances from the server expectation', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)([
                'closing_balance' => '120000.00',
            ]))
            ->assertOk()
            ->assertJsonPath('data.variance', '20000.00')
            ->assertJsonPath('data.variance_status', 'over')
            ->assertJsonPath('data.requires_variance_note', true);
    });

    it('returns a replay for the same key and payload', function () {
        Sanctum::actingAs($this->cashier);
        $key = ($this->idempotencyKey)();

        $first = $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)())
            ->assertOk();

        $second = $this->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)())
            ->assertOk();

        expect($second->headers->get('Idempotent-Replay'))->toBe('true')
            ->and($second->json('data.id'))->toBe($first->json('data.id'));
    });

    it('rejects a second close with a different key', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)())
            ->assertOk();

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)())
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'shift_not_open');
    });

    it('rejects a stale expected_version', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)([
                'expected_version' => 5,
            ]))
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'version_conflict');
    });

    it('rejects a denomination breakdown that does not match the closing balance', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)([
                'denomination_breakdown' => [50000 => 1],
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'denomination_mismatch');
    });

    it('accepts a zero closing balance', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)([
                'closing_balance' => '0',
            ]))
            ->assertOk()
            ->assertJsonPath('data.variance', '-100000.00');
    });

    it('rejects a wrong PIN and another cashier', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)([
                'pin_code' => '999999',
            ]))
            ->assertForbidden();

        Sanctum::actingAs($this->cashier2);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)([
                'pin_code' => '567890',
            ]))
            ->assertForbidden();
    });

    it('validates the payload', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", [
                'closing_balance' => '-1000',
                'pin_code' => '123456',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expected_version', 'closing_balance']);
    });

    it('requires the Idempotency-Key header', function () {
        Sanctum::actingAs($this->cashier);

        $this->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['idempotency_key']);
    });
});

// ==========================================
// 4. HANDOVER
// ==========================================

describe('handover', function () {

    it('freezes the segment snapshot and transfers ownership', function () {
        Sanctum::actingAs($this->cashier);

        $response = $this->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/handover", [
            'to_user_id' => $this->cashier2->id,
            'pin_code' => '123456',
            'to_user_pin' => '567890',
            'amount_counted' => '100000.00',
            'notes' => 'Emergency handover',
        ])->assertOk();

        // Blind close: the outgoing cashier gets no expected/variance figure.
        expect($response->json('data.expected_balance'))->toBeNull()
            ->and($response->json('data.handovers'))->toBeNull();

        $this->assertDatabaseHas('cashier_shifts', [
            'id' => $this->openCashierShift->id,
            'user_id' => $this->cashier2->id,
            'status' => CashierShift::STATUS_OPEN,
            'version' => 1,
        ]);

        $this->assertDatabaseHas('cashier_shift_handovers', [
            'cashier_shift_id' => $this->openCashierShift->id,
            'from_user_id' => $this->cashier->id,
            'to_user_id' => $this->cashier2->id,
            'amount_counted' => '100000.00',
            'expected_at_handover' => '100000.00',
            'variance_at_handover' => '0.00',
            'blind_close_applied' => true,
        ]);
    });

    it('rejects handing over to yourself', function () {
        Sanctum::actingAs($this->cashier);

        $this->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/handover", [
            'to_user_id' => $this->cashier->id,
            'pin_code' => '123456',
            'to_user_pin' => '123456',
            'amount_counted' => '100000.00',
        ])->assertConflict()->assertJsonPath('message', 'Cannot hand over a shift to yourself.');
    });

    it('rejects a receiver with an existing active shift', function () {
        CashierShift::factory()->create([
            'user_id' => $this->cashier2->id,
            'shift_id' => $this->eveningShift->id,
            'status' => CashierShift::STATUS_OPEN,
        ]);

        Sanctum::actingAs($this->cashier);

        $this->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/handover", [
            'to_user_id' => $this->cashier2->id,
            'pin_code' => '123456',
            'to_user_pin' => '567890',
            'amount_counted' => '100000.00',
        ])->assertConflict();
    });

    it('returns 404 for a non-existent shift', function () {
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/v1/pos/shifts/99999/handover', [
            'to_user_id' => $this->cashier2->id,
            'pin_code' => '123456',
            'to_user_pin' => '567890',
            'amount_counted' => '100000.00',
        ])->assertNotFound();
    });
});

// ==========================================
// 5. CASH MOVEMENTS
// ==========================================

describe('cash movements', function () {

    it('records, lists and reverses a cash movement', function () {
        Sanctum::actingAs($this->cashier);

        $created = $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)())
            ->assertCreated()
            ->assertJsonPath('data.type', 'CASH_IN')
            ->assertJsonPath('data.amount', '50000.00');

        $this->getJson('/api/v1/pos/shifts/current/cash-movements')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/current/cash-movements/{$created->json('data.id')}/reverse", [
                'reason' => 'Salah input nominal',
            ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'CASH_OUT')
            ->assertJsonPath('data.reverses_movement_id', $created->json('data.id'));
    });

    it('rejects a double reversal', function () {
        Sanctum::actingAs($this->cashier);

        $movement = CashierShiftCashMovement::factory()->create([
            'outlet_id' => $this->openCashierShift->outlet_id,
            'cashier_shift_id' => $this->openCashierShift->id,
            'type' => 'CASH_IN',
            'amount' => '50000.00',
        ]);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/current/cash-movements/{$movement->id}/reverse", [
                'reason' => 'Salah input nominal',
            ])->assertCreated();

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/current/cash-movements/{$movement->id}/reverse", [
                'reason' => 'Salah input nominal',
            ])->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'already_reversed');
    });

    it('requires supervisor credentials for a large cash-out', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)([
                'type' => 'CASH_OUT',
                'amount' => '120000.00',
            ]))
            ->assertForbidden()
            ->assertJsonPath('code', 'supervisor_approval_required');
    });

    it('accepts a large cash-out with manager credentials', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)([
                'amount' => '100000.00',
            ]))->assertCreated();

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)([
                'type' => 'CASH_OUT',
                'amount' => '120000.00',
                'approval_username' => $this->manager->username,
                'approval_pin' => '123456',
            ]))
            ->assertCreated()
            ->assertJsonPath('data.type', 'CASH_OUT')
            ->assertJsonPath('data.approved_by_user_id', $this->manager->id);
    });

    it('does not need approval for a small cash-out', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)([
                'type' => 'CASH_OUT',
                'amount' => '10000.00',
            ]))
            ->assertCreated();
    });

    it('rejects a cash-out above the drawer balance without leaking it', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)([
                'type' => 'CASH_OUT',
                'amount' => '150000.00',
                'approval_username' => $this->manager->username,
                'approval_pin' => '123456',
            ]))
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'insufficient_drawer_cash')
            ->assertJsonMissingPath('errors');
    });

    it('replays the same Idempotency-Key without a second row', function () {
        Sanctum::actingAs($this->cashier);
        $key = ($this->idempotencyKey)();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)())
            ->assertCreated();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)())
            ->assertCreated();

        expect(CashierShiftCashMovement::query()->count())->toBe(1);
    });

    it('rejects the same key with a different payload', function () {
        Sanctum::actingAs($this->cashier);
        $key = ($this->idempotencyKey)();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)())
            ->assertCreated();

        $this->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/pos/shifts/current/cash-movements', ($this->cashPayload)(['amount' => '60000.00']))
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'idempotency_conflict');
    });
});

// ==========================================
// 6. X-REPORT / Z-REPORT / NOTES
// ==========================================

describe('reports', function () {

    it('requires supervisor credentials for a cashier X-Report', function () {
        Sanctum::actingAs($this->cashier);

        $this->postJson('/api/v1/pos/shifts/current/x-report', [])
            ->assertForbidden()
            ->assertJsonPath('code', 'supervisor_approval_required');

        $this->postJson('/api/v1/pos/shifts/current/x-report', [
            'approval_username' => $this->cashier->username,
            'approval_pin' => '123456',
        ])->assertForbidden()->assertJsonPath('code', 'invalid_supervisor_credentials');

        $this->postJson('/api/v1/pos/shifts/current/x-report', [
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ])->assertOk()->assertJsonPath('data.shift_id', $this->openCashierShift->id);
    });

    it('allows admin and manager X-Report without credentials', function () {
        Sanctum::actingAs($this->manager);

        CashierShift::factory()->create([
            'user_id' => $this->manager->id,
            'shift_id' => $this->morningShift->id,
            'opening_balance' => '100000.00',
            'status' => CashierShift::STATUS_OPEN,
        ]);

        $this->postJson('/api/v1/pos/shifts/current/x-report', [])
            ->assertOk()
            ->assertJsonPath('data.expected_balance', '100000.00');
    });

    it('serves the Z-Report after close without an open shift', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)([
                'closing_balance' => '90000.00',
            ]))->assertOk();

        $this->getJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/z-report")
            ->assertOk()
            ->assertJsonPath('data.expected_balance', '100000.00')
            ->assertJsonPath('data.closing_balance', '90000.00')
            ->assertJsonPath('data.variance', '-10000.00')
            ->assertJsonPath('data.requires_variance_note', true)
            ->assertJsonPath('data.post_close_voids.has_post_close_void', false);
    });

    it('accepts one closing note and rejects a second', function () {
        Sanctum::actingAs($this->cashier);

        $this->withHeader('Idempotency-Key', ($this->idempotencyKey)())
            ->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/close", ($this->closePayload)([
                'closing_balance' => '90000.00',
            ]))->assertOk();

        $this->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/closing-note", [
            'closing_note' => 'Uang koin hilang saat hitung',
        ])->assertCreated();

        $this->postJson("/api/v1/pos/shifts/{$this->openCashierShift->id}/closing-note", [
            'closing_note' => 'Uang koin hilang saat hitung',
        ])->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'variance_note_already_submitted');
    });
});

// ==========================================
// 7. SECURITY / RBAC
// ==========================================

describe('access', function () {

    it('requires authentication', function () {
        $this->getJson('/api/v1/pos/shifts/current')->assertUnauthorized();
    });

    it('denies inventory', function () {
        Sanctum::actingAs($this->inventory);

        $this->getJson('/api/v1/pos/shifts/current')->assertForbidden();
    });

    it('denies inactive users', function () {
        $inactive = User::factory()->create([
            'role' => Role::Cashier->value,
            'is_active' => false,
            'pin_code' => Hash::make('123456'),
        ]);

        Sanctum::actingAs($inactive);

        $this->getJson('/api/v1/pos/shifts/current')->assertForbidden();
    });
});

// ==========================================
// 8. PERFORMANCE
// ==========================================

describe('performance', function () {

    it('responds within an acceptable time', function () {
        Sanctum::actingAs($this->cashier);

        $start = microtime(true);
        $this->getJson('/api/v1/pos/shifts/current')->assertOk();
        $elapsed = (microtime(true) - $start) * 1000;

        expect($elapsed)->toBeLessThan(500);
    });
});
