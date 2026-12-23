<?php

use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\Order;
use App\Models\SalesChannel;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();

    $this->manager->update(['pin_code' => Hash::make('123456')]);

    $area = DiningArea::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->table = DiningTable::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_area_id' => $area->id,
        'code' => 'A01',
    ]);

    $this->key = fn (): string => (string) Str::uuid();
    $this->base = '/api/v1/pos/open-bills';
    $this->openBill = fn (): array => $this->postJson($this->base, [
        'channel_id' => $this->channel->id,
        'dining_table_id' => $this->table->id,
        'guest_label' => 'Tamu A',
    ])->assertCreated()->json('data');

    Sanctum::actingAs($this->cashier);
});

describe('open bill access', function () {

    it('serves the table grid to POS roles and denies inventory', function () {
        $this->getJson('/api/v1/pos/dining-areas')->assertOk();

        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/pos/dining-areas')->assertForbidden();
    });

    it('rejects aggregator channels', function () {
        $aggregator = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_AGGREGATOR]);

        $this->postJson($this->base, ['channel_id' => $aggregator->id])
            ->assertUnprocessable();
    });
});

describe('open bill journey', function () {

    it('opens, fires, voids with a supervisor, quotes and settles into an order', function () {
        $bill = ($this->openBill)();

        expect($bill['bill_number'])->toStartWith('BILL-'.$this->outlet->code);

        $item = $this->postJson("{$this->base}/{$bill['id']}/items", [
            'expected_version' => $bill['version'],
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ])->assertCreated()->json('data');

        $this->postJson("{$this->base}/{$bill['id']}/rounds/fire", ['expected_version' => $bill['version'] + 1], [
            'Idempotency-Key' => ($this->key)(),
        ])->assertOk()->assertJsonPath('data.round_no', 1);

        $this->postJson("{$this->base}/{$bill['id']}/items", [
            'expected_version' => $bill['version'] + 2,
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ])->assertCreated();

        $this->postJson("{$this->base}/{$bill['id']}/rounds/fire", ['expected_version' => $bill['version'] + 3], [
            'Idempotency-Key' => ($this->key)(),
        ])->assertOk()->assertJsonPath('data.round_no', 2);

        // Voiding a fired item requires the supervisor PIN for a cashier.
        $detail = $this->getJson("{$this->base}/{$bill['id']}")->assertOk()->json('data');
        $firedItem = collect($detail['items'])->firstWhere('status', 'fired');

        $this->postJson("{$this->base}/{$bill['id']}/items/{$firedItem['id']}/void", [
            'expected_version' => $detail['version'],
            'reason' => 'salah input',
        ], ['Idempotency-Key' => ($this->key)()])
            ->assertForbidden()
            ->assertJsonPath('code', 'supervisor_approval_required');

        $this->postJson("{$this->base}/{$bill['id']}/items/{$firedItem['id']}/void", [
            'expected_version' => $detail['version'],
            'reason' => 'salah input',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ], ['Idempotency-Key' => ($this->key)()])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        $quote = $this->postJson("{$this->base}/{$bill['id']}/quote")->assertOk()->json('data');
        $grand = $quote['grand_total'];

        $settleKey = ($this->key)();
        $settlePayload = [
            'expected_version' => $this->getJson("{$this->base}/{$bill['id']}")->json('data.version'),
            'expected_grand_total' => $grand,
            'expected_rounding_mode' => 'none',
            'payments' => [
                ['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '100000.00', 2)],
            ],
        ];

        $settled = $this->withHeader('Idempotency-Key', $settleKey)
            ->postJson("{$this->base}/{$bill['id']}/settle", $settlePayload)
            ->assertCreated()
            ->assertJsonPath('data.grand_total', $grand);

        $orderId = (int) $settled->json('data.id');

        expect(OpenBill::query()->find($bill['id'])->status)->toBe(OpenBill::STATUS_SETTLED)
            ->and(OpenBill::query()->find($bill['id'])->settled_order_id)->toBe($orderId)
            ->and(Order::query()->whereKey($orderId)->exists())->toBeTrue()
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->exists())->toBeTrue();

        // Same key + payload replays without a second order.
        $this->withHeader('Idempotency-Key', $settleKey)
            ->postJson("{$this->base}/{$bill['id']}/settle", $settlePayload)
            ->assertCreated()
            ->assertHeader('Idempotent-Replay', 'true');

        expect(Order::query()->count())->toBe(1);
    });

    it('rejects a stale bill version', function () {
        $bill = ($this->openBill)();

        $this->postJson("{$this->base}/{$bill['id']}/items", [
            'expected_version' => 99,
            'variant_id' => $this->variant->id,
            'quantity' => 1,
        ])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    });

    it('locks opening while the shift is overtime', function () {
        $this->cashierShift->shift->update(['start_time' => '08:00:00', 'end_time' => '17:00:00']);
        $this->travelTo(now($this->outlet->timezone)->setTime(18, 0));

        $this->postJson($this->base, ['channel_id' => $this->channel->id])
            ->assertStatus(409)
            ->assertJsonPath('code', 'shift_overtime_locked');

        $this->travelBack();
    });
});
