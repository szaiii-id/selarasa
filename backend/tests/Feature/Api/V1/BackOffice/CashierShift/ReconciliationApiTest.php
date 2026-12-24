<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\SalesChannel;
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

    $outlet = Outlet::query()->firstOrCreate(['code' => 'OUTLET-01'], ['name' => 'Outlet Utama', 'timezone' => 'Asia/Makassar', 'is_active' => true]);

    $this->admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true, 'username' => 'admin_test', 'pin_code' => bcrypt('123456')]);
    $this->manager = assignOutlet(User::factory()->create(['role' => Role::Manager->value, 'is_active' => true, 'username' => 'manager_test', 'pin_code' => bcrypt('123456')]), $outlet);
    $this->cashier = assignOutlet(User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true, 'username' => 'cashier_test']), $outlet);

    $this->masterShift = Shift::factory()->create(['is_active' => true]);

    $this->shift = CashierShift::factory()->create([
        'user_id' => $this->cashier->id,
        'shift_id' => $this->masterShift->id,
        'opening_balance' => '100000.00',
        'status' => CashierShift::STATUS_OPEN,
        'started_at' => now()->subHours(2),
    ]);

    $this->key = fn (): string => (string) Str::uuid();
});

describe('reconciliation settings', function () {

    it('lets managers read and only admins update', function () {
        Sanctum::actingAs($this->manager);

        $this->getJson('/api/v1/backoffice/cashier-shifts/reconciliation-settings')
            ->assertOk()
            ->assertJsonPath('data.cash_out_approval_threshold', '100000.00')
            ->assertJsonPath('data.blind_close_enabled', true);

        $this->putJson('/api/v1/backoffice/cashier-shifts/reconciliation-settings', [
            'expected_version' => 0,
            'cash_out_approval_threshold' => '150000.00',
            'variance_note_threshold' => '5000.00',
            'blind_close_enabled' => false,
            'enforce_cash_out_balance_guard' => true,
        ])->assertForbidden();

        Sanctum::actingAs($this->admin);

        $this->putJson('/api/v1/backoffice/cashier-shifts/reconciliation-settings', [
            'expected_version' => 0,
            'cash_out_approval_threshold' => '150000.00',
            'variance_note_threshold' => '5000.00',
            'blind_close_enabled' => false,
            'enforce_cash_out_balance_guard' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.cash_out_approval_threshold', '150000.00')
            ->assertJsonPath('data.version', 1);

        $this->putJson('/api/v1/backoffice/cashier-shifts/reconciliation-settings', [
            'expected_version' => 0,
            'cash_out_approval_threshold' => '200000.00',
            'variance_note_threshold' => '0.00',
            'blind_close_enabled' => true,
            'enforce_cash_out_balance_guard' => true,
        ])->assertStatus(Response::HTTP_CONFLICT)->assertJsonPath('code', 'version_conflict');
    });

    it('denies cashiers and inventory', function () {
        foreach ([$this->cashier] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/backoffice/cashier-shifts/reconciliation-settings')->assertForbidden();
        }

        $inventory = assignOutlet(User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]));
        Sanctum::actingAs($inventory);
        $this->getJson('/api/v1/backoffice/cashier-shifts/reconciliation-settings')->assertForbidden();
    });
});

describe('cash movements (BO)', function () {

    it('records and lists a drawer movement', function () {
        Sanctum::actingAs($this->admin);

        $this->withHeader('Idempotency-Key', ($this->key)())
            ->postJson("/api/v1/backoffice/cashier-shifts/{$this->shift->id}/cash-movements", [
                'type' => 'CASH_IN',
                'category' => 'float',
                'amount' => '50000.00',
                'reason' => 'Tambahan modal receh',
            ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'CASH_IN');

        $this->getJson("/api/v1/backoffice/cashier-shifts/{$this->shift->id}/cash-movements")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('rejects a movement on a closed shift', function () {
        $this->shift->update(['status' => CashierShift::STATUS_CLOSED]);
        Sanctum::actingAs($this->admin);

        $this->withHeader('Idempotency-Key', ($this->key)())
            ->postJson("/api/v1/backoffice/cashier-shifts/{$this->shift->id}/cash-movements", [
                'type' => 'CASH_IN',
                'category' => 'float',
                'amount' => '50000.00',
                'reason' => 'Tambahan modal receh',
            ])
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'shift_not_open');
    });
});

describe('X/Z report (BO)', function () {

    it('serves the live X-Report for an open shift', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/v1/backoffice/cashier-shifts/{$this->shift->id}/x-report")
            ->assertOk()
            ->assertJsonPath('data.shift_id', $this->shift->id)
            ->assertJsonPath('data.expected_balance', '100000.00')
            ->assertJsonPath('data.handover_segments', []);
    });

    it('serves the Z-Report with a dynamic post-close void block', function () {
        Sanctum::actingAs($this->admin);

        $this->withHeader('Idempotency-Key', ($this->key)())
            ->postJson("/api/v1/backoffice/cashier-shifts/{$this->shift->id}/force-close", [
                'expected_version' => 0,
                'closing_balance' => '100000.00',
                'notes' => 'Device crash',
            ])->assertOk();

        $shift = $this->shift->fresh();
        $endedAt = $shift->ended_at;

        $order = Order::factory()->create([
            'outlet_id' => $shift->outlet_id,
            'cashier_shift_id' => $shift->id,
            'cashier_user_id' => $this->cashier->id,
            'sales_channel_id' => SalesChannel::factory(),
            'completed_at' => $endedAt->copy()->subMinutes(10),
            'voided_at' => $endedAt->copy()->addMinutes(10),
            'void_reason' => 'Koreksi pasca tutup',
            'voided_by' => $this->manager->id,
            'version' => 1,
            'grand_total' => '50000.00',
        ]);
        OrderPayment::factory()->create([
            'order_id' => $order->id,
            'payment_method' => 'cash',
            'amount' => '50000.00',
        ]);

        $this->getJson("/api/v1/backoffice/cashier-shifts/{$shift->id}/z-report")
            ->assertOk()
            ->assertJsonPath('data.post_close_voids.has_post_close_void', true)
            ->assertJsonPath('data.post_close_voids.cash_total', '50000.00')
            ->assertJsonPath('data.post_close_voids.net_cash_sales_after_post_close_void', '-50000.00')
            ->assertJsonPath('data.post_close_voids.orders.0.order_id', $order->id);

        // The frozen snapshot is untouched by the dynamic correction.
        expect($shift->reconciliation->fresh()->cash_sales_gross)->toBe('0.00');
    });

    it('returns 409 when no Z-Report exists yet', function () {
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/v1/backoffice/cashier-shifts/{$this->shift->id}/z-report")
            ->assertStatus(Response::HTTP_CONFLICT)
            ->assertJsonPath('code', 'reconciliation_required');
    });
});
