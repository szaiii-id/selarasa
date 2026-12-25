<?php

use App\Enums\Role;
use App\Exceptions\SupervisorApprovalRequiredException;
use App\Models\CashierShift;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletDiningSetting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserOutlet;
use App\Services\Dining\OpenBillService;
use App\Services\Dining\OpenBillSettleService;
use App\Services\OutletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();

    $this->manager->update(['pin_code' => Hash::make('123456')]);
    $this->admin->update(['pin_code' => Hash::make('123456')]);
    $this->settings = OutletDiningSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail();

    $area = DiningArea::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->tableA = DiningTable::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_area_id' => $area->id,
        'code' => 'A01',
    ]);
    $this->tableB = DiningTable::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_area_id' => $area->id,
        'code' => 'B02',
    ]);

    $this->openBills = app(OpenBillService::class);
    $this->settleService = app(OpenBillSettleService::class);
    $this->base = '/api/v1/pos/open-bills';
    $this->key = fn (): string => (string) Str::uuid();

    $this->open = fn (?int $tableId = null, ?string $guest = null): OpenBill => $this->openBills->open(
        $this->cashierShift,
        ['channel_id' => $this->channel->id, 'dining_table_id' => $tableId, 'guest_label' => $guest],
        $this->cashier,
    );

    $this->addItem = fn (OpenBill $bill, int $quantity = 1): OpenBillItem => $this->openBills->addItem(
        $this->cashierShift->fresh(),
        $bill->fresh(),
        [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $this->variant->id,
            'quantity' => $quantity,
            'selected_option_ids' => [],
        ],
        $this->cashier,
    );

    $this->fire = fn (OpenBill $bill): array => $this->openBills->fire(
        $this->cashierShift->fresh(),
        $bill->fresh(),
        $bill->fresh()->version,
        ($this->key)(),
        $this->cashier,
    );

    $this->makeBill = function (int $tableId, int $itemCount = 2, ?string $guest = null): OpenBill {
        $bill = ($this->open)($tableId, $guest);

        for ($i = 0; $i < $itemCount; $i++) {
            ($this->addItem)($bill->fresh());
        }

        ($this->fire)($bill->fresh());

        return $bill->fresh();
    };

    $this->firedItems = fn (OpenBill $bill) => OpenBillItem::query()
        ->where('open_bill_id', $bill->id)
        ->where('status', OpenBillItem::STATUS_FIRED)
        ->orderBy('id')
        ->get();

    $this->splitRequest = function (int $billId, array $payload, ?string $key = null, ?User $actor = null, array $headers = []) {
        Sanctum::actingAs($actor ?? $this->cashier);

        return $this->withHeaders(array_merge(
            ['Idempotency-Key' => $key ?? ($this->key)()],
            $headers,
        ))->postJson("{$this->base}/{$billId}/split", $payload);
    };

    $this->moveRequest = function (int $billId, int $targetTableId, int $expectedVersion): TestResponse {
        Sanctum::actingAs($this->cashier);

        return $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$billId}/move-table", [
                'expected_version' => $expectedVersion,
                'target_dining_table_id' => $targetTableId,
            ]);
    };

    $this->settleBill = function (OpenBill $bill): Order {
        $fresh = $bill->fresh();
        $grand = $this->openBills->quote($fresh, $this->outlet->id)->grandTotal;

        return $this->settleService->settle(
            $this->cashierShift->fresh(),
            $fresh,
            $fresh->version,
            $grand,
            'none',
            [['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '100000.00', 2)]],
            ($this->key)(),
            $this->cashier,
        );
    };
});

describe('split bill endpoint', function () {

    it('splits fired whole lines into a new child bill without pin and keeps modifiers, reservations and snapshots intact', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2, 'Tamu Split');
        $items = ($this->firedItems)($bill);
        $sourceItem = $items[1];
        $movedItem = $items[0];
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);
        $materialRows = OpenBillItemMaterial::query()->where('open_bill_item_id', $movedItem->id)->get();
        expect($materialRows)->not->toBeEmpty();

        $response = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$movedItem->id],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.source_bill.id', $bill->id)
            ->assertJsonPath('data.source_bill.version', $bill->version + 1)
            ->assertJsonPath('data.source_bill.split_group_id', $group->id)
            ->assertJsonPath('data.source_bill.is_split_group', true)
            ->assertJsonPath('data.source_bill.active_siblings_count', 1);

        $data = $response->json('data');
        $childId = (int) $data['child_bill']['id'];

        expect($childId)->not->toBe($bill->id)
            ->and($data['child_bill']['status'])->toBe(OpenBill::STATUS_OPEN)
            ->and($data['child_bill']['split_group_id'])->toBe($group->id)
            ->and($data['child_bill']['is_split_group'])->toBeTrue()
            ->and($data['child_bill']['active_siblings_count'])->toBe(1)
            ->and($data['child_bill']['sibling_bills'][0]['id'])->toBe($bill->id)
            ->and($data['child_bill']['dining_table']['id'])->toBe($this->tableA->id)
            ->and($data['child_bill']['bill_number'])->not->toBe($bill->bill_number)
            ->and($data['child_bill']['current_round_no'])->toBe((int) $movedItem->round_no)
            ->and($data['child_bill']['proforma']['printed_at'])->toBeNull()
            ->and($data['child_bill']['proforma']['print_count'])->toBe(0)
            ->and($data['child_bill']['proforma']['needs_reprint'])->toBeFalse()
            ->and($data['child_bill']['channel']['id'])->toBe((int) $bill->sales_channel_id)
            ->and($data['child_bill']['channel_rates']['tax_percent'])->toBe($bill->tax_percent_snapshot)
            ->and($data['child_bill']['channel_rates']['service_charge_percent'])->toBe($bill->service_charge_percent_snapshot)
            ->and($data['child_bill']['channel_rates']['commission_percent'])->toBe($bill->commission_percent_snapshot)
            ->and($data['child_bill']['items'])->toHaveCount(1)
            ->and($data['child_bill']['items'][0]['id'])->toBe($movedItem->id)
            ->and($data['source_bill']['items'])->toHaveCount(1)
            ->and($data['source_bill']['items'][0]['id'])->toBe($sourceItem->id);

        $child = OpenBill::query()->findOrFail($childId);
        $source = OpenBill::query()->findOrFail($bill->id);

        expect($child->opened_by_user_id)->toBe($this->cashier->id)
            ->and($child->opened_by_shift_id)->toBe($this->cashierShift->id)
            ->and($child->guest_label)->toBe('Tamu Split')
            ->and($child->dining_table_id)->toBe($this->tableA->id)
            ->and(OpenBillItem::query()->whereKey($movedItem->id)->value('open_bill_id'))->toBe($childId)
            ->and(OpenBillItem::query()->whereKey($movedItem->id)->value('origin_bill_id'))->toBe($source->id)
            ->and(OpenBillItem::query()->whereKey($movedItem->id)->value('round_no'))->toBe($movedItem->round_no)
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $movedItem->id)->whereNull('released_at')->count())
            ->toBe($materialRows->count())
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $movedItem->id)->whereNotNull('released_at')->count())->toBe(0)
            ->and(Order::query()->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0);

        $splitOut = OpenBillEvent::query()->where('open_bill_id', $source->id)->where('event_type', OpenBillEvent::BILL_SPLIT_OUT)->firstOrFail();
        $splitIn = OpenBillEvent::query()->where('open_bill_id', $child->id)->where('event_type', OpenBillEvent::BILL_SPLIT_IN)->firstOrFail();

        expect($splitOut->metadata['moved_item_ids'])->toBe([$movedItem->id])
            ->and($splitOut->metadata['moved_item_count'])->toBe(1)
            ->and($splitOut->metadata['source_bill_id'])->toBe($source->id)
            ->and($splitOut->metadata['child_bill_id'])->toBe($child->id)
            ->and($splitOut->metadata['source_bill_number'])->toBe($source->bill_number)
            ->and($splitOut->metadata['child_bill_number'])->toBe($child->bill_number)
            ->and($splitOut->metadata['reason'])->toBeNull()
            ->and($splitOut->metadata['approved_by_user_id'])->toBeNull()
            ->and($splitOut->idempotency_key)->toBeNull()
            ->and($splitIn->idempotency_key)->not->toBeNull()
            ->and($splitIn->request_fingerprint)->not->toBeNull();
    });

    it('inherits source rate snapshots, keeps source round numbers monotonic and allows nested flat splits', function () {
        $bill = ($this->open)($this->tableA->id);
        $round1 = ($this->addItem)($bill->fresh());
        ($this->fire)($bill->fresh());

        $round2a = ($this->addItem)($bill->fresh());
        $round2b = ($this->addItem)($bill->fresh());
        ($this->fire)($bill->fresh());

        $bill = $bill->fresh();
        $sourceTax = $bill->tax_percent_snapshot;
        $sourceService = $bill->service_charge_percent_snapshot;
        $sourceCommission = $bill->commission_percent_snapshot;

        $this->channelConfig->update([
            'tax_rate_percent' => '17.00',
            'service_charge_rate_percent' => '9.00',
            'commission_percent' => '4.00',
        ]);

        $first = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$round2a->id, $round2b->id],
        ])->assertCreated();

        $childId = (int) $first->json('data.child_bill.id');
        $child = OpenBill::query()->findOrFail($childId);
        $source = OpenBill::query()->findOrFail($bill->id);

        expect($source->current_round_no)->toBe(2)
            ->and($child->current_round_no)->toBe(2)
            ->and($child->tax_percent_snapshot)->toBe($sourceTax)
            ->and($child->service_charge_percent_snapshot)->toBe($sourceService)
            ->and($child->commission_percent_snapshot)->toBe($sourceCommission)
            ->and($child->tax_percent_snapshot)->not->toBe('17.00')
            ->and($child->service_charge_percent_snapshot)->not->toBe('9.00')
            ->and($child->commission_percent_snapshot)->not->toBe('4.00')
            ->and(OpenBillItem::query()->where('open_bill_id', $source->id)->where('status', OpenBillItem::STATUS_FIRED)->pluck('id')->all())
            ->toBe([$round1->id]);

        $nested = ($this->splitRequest)($child->id, [
            'expected_version' => $child->version,
            'item_ids' => [$round2b->id],
        ])->assertCreated();

        $grandChildId = (int) $nested->json('data.child_bill.id');
        $child = $child->fresh();
        $grandChild = OpenBill::query()->findOrFail($grandChildId);
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);

        expect($grandChild->split_group_id)->toBe($group->id)
            ->and($child->split_group_id)->toBe($group->id)
            ->and($child->current_round_no)->toBe(2)
            ->and($grandChild->current_round_no)->toBe(2)
            ->and(OpenBill::query()->where('split_group_id', $group->id)->where('status', OpenBill::STATUS_OPEN)->count())->toBe(3)
            ->and(OpenBillItem::query()->where('open_bill_id', $child->id)->pluck('id')->all())->toBe([$round2a->id])
            ->and(OpenBillItem::query()->where('open_bill_id', $grandChild->id)->pluck('id')->all())->toBe([$round2b->id]);
    });

    it('requires supervisor pin and reason for printed splits by cashier with generic failures', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);
        $printed = $this->openBills->printProforma($this->cashierShift->fresh(), $bill->fresh(), $this->cashier);
        $expectedVersion = $printed->version;

        $noPin = ($this->splitRequest)($printed->id, [
            'expected_version' => $expectedVersion,
            'item_ids' => [$items[0]->id],
            'reason' => 'Pisah pembayaran',
        ]);
        $noPin->assertStatus(403)->assertJsonPath('code', SupervisorApprovalRequiredException::CODE);

        $shortReason = ($this->splitRequest)($printed->id, [
            'expected_version' => $expectedVersion,
            'item_ids' => [$items[0]->id],
            'reason' => 'abc',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ]);
        $shortReason->assertStatus(422)->assertJsonValidationErrors('reason');

        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);
        $otherManager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]);
        $otherManager->update(['pin_code' => Hash::make('654321')]);
        UserOutlet::factory()->create([
            'user_id' => $otherManager->id,
            'outlet_id' => $otherOutlet->id,
            'is_primary' => true,
        ]);

        $wrongBank = ($this->splitRequest)($printed->id, [
            'expected_version' => $expectedVersion,
            'item_ids' => [$items[0]->id],
            'reason' => 'Pisah pembayaran',
            'approval_username' => $otherManager->username,
            'approval_pin' => '654321',
        ]);
        $wrongBank->assertStatus(403)->assertJsonPath('code', 'invalid_supervisor_credentials');

        expect(OpenBill::query()->where('split_group_id', $printed->split_group_id)->count())->toBe(1);

        $ok = ($this->splitRequest)($printed->id, [
            'expected_version' => $expectedVersion,
            'item_ids' => [$items[0]->id],
            'reason' => 'Pisah pembayaran',
            'approval_username' => $this->manager->username,
            'approval_pin' => '123456',
        ])->assertCreated();

        $source = OpenBill::query()->findOrFail($printed->id);
        $child = OpenBill::query()->findOrFail((int) $ok->json('data.child_bill.id'));
        $event = OpenBillEvent::query()->where('open_bill_id', $child->id)->where('event_type', OpenBillEvent::BILL_SPLIT_IN)->firstOrFail();

        expect($source->proforma_needs_reprint)->toBeTrue()
            ->and($child->bill_printed_at)->toBeNull()
            ->and($child->proforma_needs_reprint)->toBeFalse()
            ->and($child->proforma_print_count)->toBe(0)
            ->and($event->approved_by_user_id)->toBe($this->manager->id)
            ->and($event->reason)->toBe('Pisah pembayaran');
    });

    it('bypasses pin for admin and manager on printed splits but still requires a valid reason', function (string $role) {
        $actor = $role === 'admin' ? $this->admin : $this->manager;
        $this->openShiftFor($actor);

        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);
        $printed = $this->openBills->printProforma($this->cashierShift->fresh(), $bill->fresh(), $this->cashier);

        ($this->splitRequest)($printed->id, [
            'expected_version' => $printed->version,
            'item_ids' => [$items[0]->id],
            'reason' => 'abc',
        ], null, $actor)->assertStatus(422)->assertJsonValidationErrors('reason');

        $ok = ($this->splitRequest)($printed->id, [
            'expected_version' => $printed->version,
            'item_ids' => [$items[0]->id],
            'reason' => 'Pisah oleh '.$role,
        ], null, $actor)->assertCreated();

        $child = OpenBill::query()->findOrFail((int) $ok->json('data.child_bill.id'));
        $event = OpenBillEvent::query()->where('open_bill_id', $child->id)->where('event_type', OpenBillEvent::BILL_SPLIT_IN)->firstOrFail();

        expect($child->opened_by_user_id)->toBe($actor->id)
            ->and($event->approved_by_user_id)->toBeNull();
    })->with(['admin', 'manager']);

    it('rejects splits with drafts, invalid items, losing all fired lines, stale version and unknown keys', function () {
        $bill = ($this->open)($this->tableA->id);
        $fired = ($this->addItem)($bill);
        ($this->fire)($bill);

        $draft = ($this->addItem)($bill->fresh());
        $bill = $bill->fresh();

        ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$fired->id],
        ])->assertStatus(409)->assertJsonPath('code', 'has_draft_items');

        // Remove the draft so the next failures isolate item/version rules.
        $this->openBills->removeItem($this->cashierShift->fresh(), $bill->fresh(), $draft, $bill->fresh()->version);
        $bill = $bill->fresh();

        ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$fired->id],
        ])->assertStatus(409)->assertJsonPath('code', 'split_leaves_no_fired_item');

        $bill2 = ($this->makeBill)($this->tableB->id, 2);
        $bill2Items = ($this->firedItems)($bill2);
        $foreignItem = ($this->firedItems)($bill)[0];

        ($this->splitRequest)($bill2->id, [
            'expected_version' => $bill2->version,
            'item_ids' => [$foreignItem->id],
        ])->assertStatus(422)->assertJsonValidationErrors('item_ids');

        ($this->splitRequest)($bill2->id, [
            'expected_version' => $bill2->version,
            'item_ids' => [$bill2Items[0]->id, $bill2Items[0]->id],
        ])->assertStatus(422);

        ($this->splitRequest)($bill2->id, [
            'expected_version' => $bill2->version - 1,
            'item_ids' => [$bill2Items[0]->id],
        ])->assertStatus(409)->assertJsonPath('code', 'version_conflict');

        $this->openBills->voidItem(
            $this->cashierShift->fresh(),
            $bill2->fresh(),
            $bill2Items[1]->fresh(),
            $bill2->fresh()->version,
            'salah input',
            ($this->key)(),
            $this->admin,
        );

        ($this->splitRequest)($bill2->id, [
            'expected_version' => $bill2->fresh()->version,
            'item_ids' => [$bill2Items[1]->id],
        ])->assertStatus(409)->assertJsonPath('code', 'item_not_fired');

        // Splitting the one remaining fired line leaves only the voided line.
        ($this->splitRequest)($bill2->id, [
            'expected_version' => $bill2->fresh()->version,
            'item_ids' => [$bill2Items[0]->id],
        ])->assertStatus(409)->assertJsonPath('code', 'split_leaves_no_fired_item');

        expect(OpenBill::query()->where('split_group_id', $bill2->split_group_id)->count())->toBe(1);
    });

    it('rejects split on a settled bill and guards moveTable while more than one group bill is open', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);

        $split = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$items[0]->id],
        ])->assertCreated();

        $childId = (int) $split->json('data.child_bill.id');
        $source = OpenBill::query()->findOrFail($bill->id);

        ($this->moveRequest)($source->id, $this->tableB->id, $source->version)
            ->assertStatus(409)
            ->assertJsonPath('code', 'cannot_move_split_bill');

        expect(OpenBill::query()->findOrFail($source->id)->dining_table_id)->toBe($this->tableA->id);

        ($this->settleBill)($source);

        $source = OpenBill::query()->findOrFail($source->id);
        expect($source->status)->toBe(OpenBill::STATUS_SETTLED);
        expect(OpenBillGroup::query()->findOrFail($source->split_group_id)->closed_at)->toBeNull();

        // Only the child remains open: moveTable is allowed again and moves the group.
        $child = OpenBill::query()->findOrFail($childId);
        ($this->moveRequest)($child->id, $this->tableB->id, $child->version)->assertOk();

        $child = OpenBill::query()->findOrFail($childId);
        expect($child->dining_table_id)->toBe($this->tableB->id)
            ->and(OpenBillGroup::query()->findOrFail($source->split_group_id)->dining_table_id)->toBe($this->tableB->id);

        ($this->splitRequest)($source->id, [
            'expected_version' => $source->version,
            'item_ids' => [$items[1]->id],
        ])->assertStatus(409)->assertJsonPath('code', 'open_bill_not_open');
    });

    it('replays idempotent splits with stale expected_version and rejects changed payloads', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);
        $key = ($this->key)();
        $payload = [
            'expected_version' => $bill->version,
            'item_ids' => [$items[0]->id],
        ];

        $first = ($this->splitRequest)($bill->id, $payload, $key)->assertCreated();
        $childId = (int) $first->json('data.child_bill.id');
        $firstSourceVersion = (int) $first->json('data.source_bill.version');

        $replay = ($this->splitRequest)($bill->id, $payload, $key)
            ->assertCreated()
            ->assertHeader('Idempotent-Replay', 'true');

        expect((int) $replay->json('data.child_bill.id'))->toBe($childId)
            ->and((int) $replay->json('data.source_bill.version'))->toBe($firstSourceVersion)
            ->and(OpenBill::query()->where('split_group_id', $bill->split_group_id)->count())->toBe(2)
            ->and(OpenBillEvent::query()->where('event_type', OpenBillEvent::BILL_SPLIT_IN)->count())->toBe(1);

        ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$items[0]->id],
            'reason' => 'payload changed',
        ], $key)->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');

        expect(OpenBill::query()->where('split_group_id', $bill->split_group_id)->count())->toBe(2);
    });

    it('ignores X-Outlet-Id during an active shift and scopes bills to the shift outlet', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);
        $otherOutlet = Outlet::factory()->create(['code' => 'OUTLET-02']);
        $otherGroup = OpenBillGroup::factory()->create(['outlet_id' => $otherOutlet->id]);
        $foreignBill = OpenBill::factory()->create([
            'outlet_id' => $otherOutlet->id,
            'split_group_id' => $otherGroup->id,
        ]);

        ($this->splitRequest)($foreignBill->id, [
            'expected_version' => 0,
            'item_ids' => [1],
        ])->assertStatus(404);

        $ok = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$items[0]->id],
        ], null, null, ['X-Outlet-Id' => (string) $otherOutlet->id])->assertCreated();

        expect((int) $ok->json('data.child_bill.id'))->toBeGreaterThan(0)
            ->and(OpenBill::query()->findOrFail((int) $ok->json('data.child_bill.id'))->outlet_id)->toBe($this->outlet->id);
    });

    it('settles one child with its own SALE_OUT and releases only child reservations', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);

        $split = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$items[0]->id],
        ])->assertCreated();

        $childId = (int) $split->json('data.child_bill.id');
        $source = OpenBill::query()->findOrFail($bill->id);
        $child = OpenBill::query()->findOrFail($childId);

        expect(OpenBillItemMaterial::query()->where('open_bill_item_id', $items[0]->id)->whereNull('released_at')->exists())->toBeTrue()
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $items[1]->id)->whereNull('released_at')->exists())->toBeTrue();

        $order = ($this->settleBill)($child);

        expect(OpenBill::query()->findOrFail($childId)->status)->toBe(OpenBill::STATUS_SETTLED)
            ->and(OpenBill::query()->findOrFail($source->id)->status)->toBe(OpenBill::STATUS_OPEN)
            ->and(Order::query()->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $items[0]->id)->value('release_reason'))->toBe('bill_settled')
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $items[0]->id)->whereNotNull('released_at')->exists())->toBeTrue()
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $items[1]->id)->whereNull('released_at')->exists())->toBeTrue()
            ->and(OpenBillGroup::query()->findOrFail($source->split_group_id)->closed_at)->toBeNull()
            ->and($order->grand_total)->toBe('25000.00');

        // The source settles last and closes the group; the table becomes free.
        $sourceOrder = ($this->settleBill)($source);

        expect($sourceOrder->grand_total)->toBe('25000.00')
            ->and(Order::query()->count())->toBe(2)
            ->and(OpenBillGroup::query()->findOrFail($source->split_group_id)->closed_at)->not->toBeNull();

        Sanctum::actingAs($this->cashier);
        $areas = $this->getJson('/api/v1/pos/dining-areas')->assertOk()->json('data');
        $table = collect($areas)->flatMap(fn (array $area): array => $area['tables'])->firstWhere('id', $this->tableA->id);
        expect($table['status'])->toBe('available')
            ->and($table['active_bills_count'])->toBe(0);
    });

    it('merges a child back into a sibling in the same group without releasing reservations or closing the group', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);

        $split = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$items[0]->id],
        ])->assertCreated();
        $childId = (int) $split->json('data.child_bill.id');

        $source = OpenBill::query()->findOrFail($bill->id);
        $child = OpenBill::query()->findOrFail($childId);

        Sanctum::actingAs($this->cashier);
        $merged = $this->withHeaders(['Idempotency-Key' => ($this->key)()])
            ->postJson("{$this->base}/{$source->id}/merge", [
                'expected_version' => $source->version,
                'source_bill_id' => $child->id,
                'source_expected_version' => $child->version,
            ])->assertOk();

        $child = OpenBill::query()->findOrFail($childId);
        expect($child->status)->toBe(OpenBill::STATUS_MERGED)
            ->and($child->split_group_id)->toBe($group->id)
            ->and(OpenBillGroup::query()->findOrFail($group->id)->closed_at)->toBeNull()
            ->and(OpenBill::query()->where('split_group_id', $group->id)->where('status', OpenBill::STATUS_OPEN)->count())->toBe(1)
            ->and(OpenBillItem::query()->where('open_bill_id', $source->id)->count())->toBe(2)
            ->and(OpenBillItemMaterial::query()->whereIn('open_bill_item_id', $items->pluck('id'))->whereNull('released_at')->count())
            ->toBeGreaterThan(0)
            ->and($merged->json('data.id'))->toBe($source->id);
    });

    it('keeps root and child group occupancy correct through settle, cancel, force-cancel and outlet/table guards', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);

        $split = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$items[0]->id],
        ])->assertCreated();
        $childId = (int) $split->json('data.child_bill.id');

        ($this->settleBill)(OpenBill::query()->findOrFail($bill->id));

        $source = OpenBill::query()->findOrFail($bill->id);
        $child = OpenBill::query()->findOrFail($childId);

        expect(OpenBillGroup::query()->findOrFail($group->id)->closed_at)->toBeNull()
            ->and($child->status)->toBe(OpenBill::STATUS_OPEN);

        Sanctum::actingAs($this->cashier);
        $areas = $this->getJson('/api/v1/pos/dining-areas')->assertOk()->json('data');
        $tableA = collect($areas)->flatMap(fn (array $area): array => $area['tables'])->firstWhere('id', $this->tableA->id);
        $tableB = collect($areas)->flatMap(fn (array $area): array => $area['tables'])->firstWhere('id', $this->tableB->id);

        expect($tableA['status'])->toBe('occupied')
            ->and($tableA['active_bill_id'])->toBe($child->id)
            ->and($tableA['active_bills_count'])->toBe(1)
            ->and($tableA['has_split_bills'])->toBeFalse()
            ->and($tableA['active_bills'])->toHaveCount(1)
            ->and($tableB['status'])->toBe('available')
            ->and($tableB['active_bills_count'])->toBe(0);

        $newBill = $this->postJson($this->base, [
            'channel_id' => $this->channel->id,
            'dining_table_id' => $this->tableA->id,
        ]);
        $newBill->assertStatus(409)->assertJsonPath('code', 'table_occupied');

        Sanctum::actingAs($this->manager);
        $this->putJson("/api/v1/backoffice/dining-tables/{$this->tableA->id}", [
            'expected_version' => $this->tableA->fresh()->version,
            'is_active' => false,
        ])->assertStatus(409)->assertJsonPath('code', 'table_has_open_bill');

        $child = OpenBill::query()->findOrFail($childId);
        $this->openBills->forceCancel(
            $child->fresh(),
            $child->fresh()->version,
            'child batal paksa',
            ($this->key)(),
            $this->admin,
        );

        expect(OpenBillGroup::query()->findOrFail($group->id)->closed_at)->not->toBeNull();

        Sanctum::actingAs($this->cashier);
        $areas = $this->getJson('/api/v1/pos/dining-areas')->assertOk()->json('data');
        $tableA = collect($areas)->flatMap(fn (array $area): array => $area['tables'])->firstWhere('id', $this->tableA->id);
        expect($tableA['status'])->toBe('available');

        // The child was already force-cancelled; an open bill for outlet guard is created now.
        $openAgain = $this->openBills->open(
            $this->cashierShift->fresh(),
            ['channel_id' => $this->channel->id, 'dining_table_id' => $this->tableB->id],
            $this->cashier,
        );
        expect($openAgain->status)->toBe(OpenBill::STATUS_OPEN);

        CashierShift::query()->where('outlet_id', $this->outlet->id)->where('status', CashierShift::STATUS_OPEN)
            ->update(['status' => CashierShift::STATUS_CLOSED, 'ended_at' => now()]);

        expect(fn () => app(OutletService::class)->update(
            $this->outlet->fresh(),
            ['is_active' => false],
            (int) $this->outlet->fresh()->version,
            $this->admin,
        ))->toThrow(ConflictHttpException::class, 'outlet_has_open_bills');
    });

    it('exposes group summary on the table grid, BO monitoring and event filters', function () {
        $bill = ($this->makeBill)($this->tableA->id, 2);
        $items = ($this->firedItems)($bill);

        $split = ($this->splitRequest)($bill->id, [
            'expected_version' => $bill->version,
            'item_ids' => [$items[0]->id],
        ])->assertCreated();
        $childId = (int) $split->json('data.child_bill.id');

        Sanctum::actingAs($this->cashier);
        $this->getJson('/api/v1/pos/shifts/current')->assertOk()->assertJsonPath('data.open_bills_count', 2);

        $this->postJson("{$this->base}/{$childId}/print-proforma")->assertOk();

        Sanctum::actingAs($this->cashier);
        $areas = $this->getJson('/api/v1/pos/dining-areas')->assertOk()->json('data');
        $table = collect($areas)->flatMap(fn (array $area): array => $area['tables'])->firstWhere('id', $this->tableA->id);

        expect($table['status'])->toBe('bill_printed')
            ->and($table['running_subtotal'])->toBe('50000.00')
            ->and($table['active_bill_id'])->toBe($bill->id)
            ->and($table['active_bills_count'])->toBe(2)
            ->and($table['has_split_bills'])->toBeTrue()
            ->and($table['active_bills'])->toHaveCount(2)
            ->and(collect($table['active_bills'])->pluck('id')->all())->toBe([$bill->id, $childId])
            ->and(collect($table['active_bills'])->pluck('running_subtotal')->all())->toBe(['25000.00', '25000.00']);

        $show = $this->getJson("{$this->base}/{$childId}")->assertOk();
        $show->assertJsonPath('data.split_group_id', $bill->split_group_id)
            ->assertJsonPath('data.is_split_group', true)
            ->assertJsonPath('data.active_siblings_count', 1)
            ->assertJsonPath('data.sibling_bills.0.id', $bill->id);

        Sanctum::actingAs($this->manager);
        $boShow = $this->getJson("/api/v1/backoffice/open-bills/{$childId}")->assertOk();
        $boShow->assertJsonPath('data.split_group_id', $bill->split_group_id)
            ->assertJsonPath('data.is_split_group', true)
            ->assertJsonPath('data.active_siblings_count', 1);

        $boIndex = $this->getJson('/api/v1/backoffice/open-bills')->assertOk();
        $boItems = collect($boIndex->json('data'));
        $boChild = $boItems->firstWhere('id', $childId);
        expect(is_array($boChild) ? ($boChild['split_group_id'] ?? null) : null)->toBe($bill->split_group_id)
            ->and(is_array($boChild) ? ($boChild['is_split_group'] ?? null) : null)->toBeTrue()
            ->and(is_array($boChild) ? ($boChild['active_siblings_count'] ?? null) : null)->toBe(1)
            ->and(is_array($boChild) ? ($boChild['sibling_bills'][0]['id'] ?? null) : null)->toBe($bill->id);

        $this->getJson('/api/v1/backoffice/open-bill-events?event_type=BILL_SPLIT_OUT')
            ->assertOk()
            ->assertJsonPath('data.0.event_type', OpenBillEvent::BILL_SPLIT_OUT);
        $this->getJson('/api/v1/backoffice/open-bill-events?event_type=BILL_SPLIT_IN')
            ->assertOk()
            ->assertJsonPath('data.0.event_type', OpenBillEvent::BILL_SPLIT_IN);
        $this->getJson('/api/v1/backoffice/open-bill-events?event_type=BILL_SPLIT_BOGUS')
            ->assertStatus(422);
    });
});
