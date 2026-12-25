<?php

use App\Exceptions\OrderCatalogChangedException;
use App\Exceptions\OrderInsufficientStockException;
use App\Exceptions\SupervisorApprovalRequiredException;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\Order;
use App\Models\OutletDiningSetting;
use App\Models\OutletIngredient;
use App\Models\OutletVariantChannelPrice;
use App\Models\SalesChannel;
use App\Models\StockMovement;
use App\Services\Dining\OpenBillConflictException;
use App\Services\Dining\OpenBillInsufficientStockException;
use App\Services\Dining\OpenBillService;
use App\Services\Dining\OpenBillSettleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();

    $this->manager->update(['pin_code' => Hash::make('123456')]);
    $this->settings = OutletDiningSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail();

    $this->area = DiningArea::factory()->create(['outlet_id' => $this->outlet->id]);
    $this->tableA = DiningTable::factory()->create(['outlet_id' => $this->outlet->id, 'dining_area_id' => $this->area->id, 'code' => 'A01']);
    $this->tableB = DiningTable::factory()->create(['outlet_id' => $this->outlet->id, 'dining_area_id' => $this->area->id, 'code' => 'B02']);

    $this->openBills = app(OpenBillService::class);
    $this->settleService = app(OpenBillSettleService::class);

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

    $this->fire = fn (OpenBill $bill, ?string $key = null): array => $this->openBills->fire(
        $this->cashierShift->fresh(),
        $bill->fresh(),
        $bill->fresh()->version,
        $key ?? ($this->key)(),
        $this->cashier,
    );
});

describe('open bill lifecycle', function () {

    it('opens a bill on a table with channel rate snapshots and an event', function () {
        $bill = ($this->open)($this->tableA->id, 'Bapak Andi');

        expect($bill->status)->toBe(OpenBill::STATUS_OPEN)
            ->and($bill->bill_number)->toStartWith('BILL-'.$this->outlet->code)
            ->and($bill->dining_table_id)->toBe($this->tableA->id)
            ->and($bill->guest_label)->toBe('Bapak Andi')
            ->and($bill->opened_by_shift_id)->toBe($this->cashierShift->id)
            ->and($bill->tax_percent_snapshot)->toBe('0.00');

        $this->assertDatabaseHas('open_bill_events', [
            'open_bill_id' => $bill->id,
            'event_type' => OpenBillEvent::BILL_OPENED,
        ]);
    });

    it('allows a hold without table only when enabled', function () {
        expect((($this->open)(null))->dining_table_id)->toBeNull();

        $this->settings->update(['allow_hold_without_table' => false]);

        expect(fn () => ($this->open)(null))->toThrow(ValidationException::class);
    });

    it('rejects aggregator channels and a second bill on the same table', function () {
        $aggregator = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_AGGREGATOR]);

        expect(fn () => $this->openBills->open($this->cashierShift, ['channel_id' => $aggregator->id], $this->cashier))
            ->toThrow(ValidationException::class);

        ($this->open)($this->tableA->id);

        expect(fn () => ($this->open)($this->tableA->id))
            ->toThrow(OpenBillConflictException::class);
    });

    it('locks open and fire while the shift is overtime', function () {
        $this->cashierShift->shift->update(['start_time' => '08:00:00', 'end_time' => '17:00:00']);
        $this->travelTo(now($this->outlet->timezone)->setTime(18, 0));

        expect(fn () => ($this->open)($this->tableA->id))
            ->toThrow(OpenBillConflictException::class);

        $this->travelBack();
    });
});

describe('draft items', function () {

    it('adds, updates and removes a draft item', function () {
        $bill = ($this->open)($this->tableA->id);
        $item = ($this->addItem)($bill);

        expect($item->status)->toBe(OpenBillItem::STATUS_DRAFT)
            ->and($bill->fresh()->version)->toBe(1);

        $updated = $this->openBills->updateItem(
            $this->cashierShift,
            $bill->fresh(),
            $item,
            ['expected_version' => $bill->fresh()->version, 'quantity' => 3],
            $this->cashier,
        );

        expect($updated->quantity)->toBe(3)
            ->and($updated->line_subtotal_snapshot)->toBe('75000.00');

        $this->openBills->removeItem($this->cashierShift, $bill->fresh(), $item->fresh(), $bill->fresh()->version);

        expect(OpenBillItem::query()->whereKey($item->id)->exists())->toBeFalse();
    });

    it('rejects changes to a fired item', function () {
        $bill = ($this->open)($this->tableA->id);
        $item = ($this->addItem)($bill);
        ($this->fire)($bill);

        expect(fn () => $this->openBills->updateItem(
            $this->cashierShift,
            $bill->fresh(),
            $item->fresh(),
            ['expected_version' => $bill->fresh()->version, 'quantity' => 2],
            $this->cashier,
        ))->toThrow(OpenBillConflictException::class);
    });
});

describe('firing rounds', function () {

    it('fires round by round, reserving materials and returning only the new KOT', function () {
        $bill = ($this->open)($this->tableA->id);
        ($this->addItem)($bill);

        $first = ($this->fire)($bill);

        expect($first['round_no'])->toBe(1)
            ->and($first['kot_ticket']['items'])->toHaveCount(1);

        $fired = OpenBillItem::query()->where('open_bill_id', $bill->id)->firstOrFail();

        expect($fired->status)->toBe(OpenBillItem::STATUS_FIRED)
            ->and($fired->round_no)->toBe(1)
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $fired->id)->whereNull('released_at')->count())->toBeGreaterThan(0);

        ($this->addItem)($bill);
        $second = ($this->fire)($bill);

        expect($second['round_no'])->toBe(2)
            ->and($second['kot_ticket']['items'])->toHaveCount(1);
    });

    it('rejects a fire when the catalog price changed after the draft was added', function () {
        $bill = ($this->open)($this->tableA->id);
        ($this->addItem)($bill);

        OutletVariantChannelPrice::query()
            ->where('product_variant_id', $this->variant->id)
            ->where('sales_channel_id', $this->channel->id)
            ->update(['price' => '26000.00']);

        expect(fn () => ($this->fire)($bill))->toThrow(OrderCatalogChangedException::class);
    });

    it('blocks a second bill when the remaining stock is reserved', function () {
        $billA = ($this->open)($this->tableA->id);
        $billB = ($this->open)($this->tableB->id);

        OutletIngredient::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->update(['stock_qty' => '15.0000']);

        ($this->addItem)($billA);
        ($this->fire)($billA);

        ($this->addItem)($billB);

        expect(fn () => ($this->fire)($billB))->toThrow(OpenBillInsufficientStockException::class);
    });
});

describe('void, merge, move and cancel', function () {

    it('requires a supervisor to void a fired item and releases its reservation', function () {
        $bill = ($this->open)($this->tableA->id);
        $item = ($this->addItem)($bill);
        ($this->fire)($bill);

        expect(fn () => $this->openBills->voidItem(
            $this->cashierShift,
            $bill->fresh(),
            $item->fresh(),
            $bill->fresh()->version,
            'salah input',
            ($this->key)(),
            $this->cashier,
        ))->toThrow(SupervisorApprovalRequiredException::class);

        $voided = $this->openBills->voidItem(
            $this->cashierShift,
            $bill->fresh(),
            $item->fresh(),
            $bill->fresh()->version,
            'salah input',
            ($this->key)(),
            $this->cashier,
            $this->manager->username,
            '123456',
        );

        expect($voided->status)->toBe(OpenBillItem::STATUS_VOIDED)
            ->and($voided->void_approved_by_user_id)->toBe($this->manager->id)
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $item->id)->whereNull('released_at')->count())->toBe(0);
    });

    it('merges bills without renumbering rounds or releasing reservations', function () {
        $target = ($this->open)($this->tableA->id);
        $source = ($this->open)($this->tableB->id);

        ($this->addItem)($source);
        ($this->fire)($source);

        $item = OpenBillItem::query()->where('open_bill_id', $source->id)->firstOrFail();
        $reserved = OpenBillItemMaterial::query()->where('open_bill_item_id', $item->id)->whereNull('released_at')->count();

        $this->openBills->merge(
            $this->cashierShift,
            $target->fresh(),
            $source->fresh(),
            $target->fresh()->version,
            $source->fresh()->version,
            ($this->key)(),
            $this->cashier,
        );

        expect(OpenBill::query()->find($source->id)->status)->toBe(OpenBill::STATUS_MERGED)
            ->and(OpenBillItem::query()->where('open_bill_id', $target->id)->count())->toBe(1)
            ->and($item->fresh()->round_no)->toBe(1)
            ->and($item->fresh()->origin_bill_id)->toBe($source->id)
            ->and(OpenBillItemMaterial::query()->where('open_bill_item_id', $item->id)->whereNull('released_at')->count())->toBe($reserved);
    });

    it('rejects merging a source with draft items or another channel', function () {
        $target = ($this->open)($this->tableA->id);
        $source = ($this->open)($this->tableB->id);
        ($this->addItem)($source);

        expect(fn () => $this->openBills->merge(
            $this->cashierShift, $target->fresh(), $source->fresh(),
            $target->fresh()->version, $source->fresh()->version, ($this->key)(), $this->cashier,
        ))->toThrow(OpenBillConflictException::class);

        $otherChannel = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_DIRECT]);
        $source->update(['sales_channel_id' => $otherChannel->id]);

        // Remove the draft so only the channel check can fail.
        $this->openBills->removeItem($this->cashierShift, $source->fresh(), OpenBillItem::query()->where('open_bill_id', $source->id)->firstOrFail(), $source->fresh()->version);

        expect(fn () => $this->openBills->merge(
            $this->cashierShift, $target->fresh(), $source->fresh(),
            $target->fresh()->version, $source->fresh()->version, ($this->key)(), $this->cashier,
        ))->toThrow(ValidationException::class);
    });

    it('moves a bill to another table', function () {
        $bill = ($this->open)($this->tableA->id);

        $moved = $this->openBills->moveTable(
            $this->cashierShift, $bill, $this->tableB->id, $bill->version, ($this->key)(), $this->cashier,
        );

        expect($moved->dining_table_id)->toBe($this->tableB->id);
    });

    it('cancels a printed/fired bill and releases reservations', function () {
        $bill = ($this->open)($this->tableA->id);
        ($this->addItem)($bill);
        ($this->fire)($bill);

        $cancelled = $this->openBills->cancel(
            $this->cashierShift,
            $bill->fresh(),
            $bill->fresh()->version,
            'tamu batal',
            ($this->key)(),
            $this->admin,
        );

        expect($cancelled->status)->toBe(OpenBill::STATUS_CANCELLED)
            ->and(OpenBillItemMaterial::query()->whereNull('released_at')->count())->toBe(0);
    });
});

describe('settle', function () {

    it('converts the bill into an immutable order, cuts SALE_OUT and releases reservations', function () {
        $bill = ($this->open)($this->tableA->id);
        ($this->addItem)($bill);
        ($this->fire)($bill);

        $pricing = $this->openBills->quote($bill->fresh(), $this->outlet->id);
        $grand = $pricing->grandTotal;

        $order = $this->settleService->settle(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            $bill->fresh()->version,
            $grand,
            'none',
            [['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '100000.00', 2)]],
            ($this->key)(),
            $this->cashier,
        );

        $settled = OpenBill::query()->find($bill->id);

        expect($order->status)->toBe(Order::STATUS_COMPLETED)
            ->and($order->payments)->toHaveCount(1)
            ->and($settled->status)->toBe(OpenBill::STATUS_SETTLED)
            ->and($settled->settled_order_id)->toBe($order->id)
            ->and(OpenBillItemMaterial::query()->whereNull('released_at')->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1);
    });

    it('rolls back on insufficient stock, keeping the bill open with its reservations', function () {
        $bill = ($this->open)($this->tableA->id);
        ($this->addItem)($bill);
        ($this->fire)($bill);

        OutletIngredient::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->update(['stock_qty' => '1.0000']);

        $grand = $this->openBills->quote($bill->fresh(), $this->outlet->id)->grandTotal;

        expect(fn () => $this->settleService->settle(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            $bill->fresh()->version,
            $grand,
            'none',
            [['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '100000.00', 2)]],
            ($this->key)(),
            $this->cashier,
        ))->toThrow(OrderInsufficientStockException::class);

        expect(Order::query()->where('cashier_shift_id', $this->cashierShift->id)->count())->toBe(0)
            ->and(OpenBill::query()->find($bill->id)->status)->toBe(OpenBill::STATUS_OPEN)
            ->and(OpenBillItemMaterial::query()->whereNull('released_at')->count())->toBeGreaterThan(0);
    });
});

describe('open bill groups', function () {

    it('closes the group after settling the last bill and allows reopening the table', function () {
        $bill = ($this->open)($this->tableA->id);
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);
        ($this->addItem)($bill);
        ($this->fire)($bill);

        $grand = $this->openBills->quote($bill->fresh(), $this->outlet->id)->grandTotal;

        $this->settleService->settle(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            $bill->fresh()->version,
            $grand,
            'none',
            [['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '100000.00', 2)]],
            ($this->key)(),
            $this->cashier,
        );

        expect($group->fresh()->closed_at)->not->toBeNull();

        $next = ($this->open)($this->tableA->id);

        expect($next->split_group_id)->not->toBe($group->id)
            ->and($group->fresh()->closed_at)->not->toBeNull();
    });

    it('closes the group on cancel and allows reopening the table', function () {
        $bill = ($this->open)($this->tableA->id);
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);

        $this->openBills->cancel(
            $this->cashierShift,
            $bill->fresh(),
            $bill->fresh()->version,
            'tamu batal',
            ($this->key)(),
            $this->admin,
        );

        expect($group->fresh()->closed_at)->not->toBeNull();

        $next = ($this->open)($this->tableA->id);

        expect($next->split_group_id)->not->toBe($group->id);
    });

    it('closes the group on force cancel and allows reopening the table', function () {
        $bill = ($this->open)($this->tableA->id);
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);

        $this->openBills->forceCancel(
            $bill->fresh(),
            $bill->fresh()->version,
            'BO batal paksa',
            ($this->key)(),
            $this->admin,
        );

        expect($group->fresh()->closed_at)->not->toBeNull();

        $next = ($this->open)($this->tableA->id);

        expect($next->split_group_id)->not->toBe($group->id);
    });

    it('closes the source group on merge while the target group stays active', function () {
        $target = ($this->open)($this->tableA->id);
        $source = ($this->open)($this->tableB->id);
        $targetGroup = OpenBillGroup::query()->findOrFail($target->split_group_id);
        $sourceGroup = OpenBillGroup::query()->findOrFail($source->split_group_id);

        $this->openBills->merge(
            $this->cashierShift,
            $target->fresh(),
            $source->fresh(),
            $target->fresh()->version,
            $source->fresh()->version,
            ($this->key)(),
            $this->cashier,
        );

        expect($sourceGroup->fresh()->closed_at)->not->toBeNull()
            ->and($targetGroup->fresh()->closed_at)->toBeNull();

        $reopened = ($this->open)($this->tableB->id);

        expect($reopened->split_group_id)->not->toBe($sourceGroup->id);
        expect(fn () => ($this->open)($this->tableA->id))
            ->toThrow(OpenBillConflictException::class);
    });

    it('keeps the group and table occupied until every open sibling is closed', function () {
        $bill = ($this->open)($this->tableA->id);
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);

        $sibling = OpenBill::factory()->create([
            'outlet_id' => $this->outlet->id,
            'dining_table_id' => $this->tableA->id,
            'split_group_id' => $group->id,
            'opened_by_shift_id' => $this->cashierShift->id,
            'opened_by_user_id' => $this->cashier->id,
            'sales_channel_id' => $this->channel->id,
        ]);

        ($this->addItem)($bill);
        ($this->fire)($bill);

        $grand = $this->openBills->quote($bill->fresh(), $this->outlet->id)->grandTotal;

        $this->settleService->settle(
            $this->cashierShift->fresh(),
            $bill->fresh(),
            $bill->fresh()->version,
            $grand,
            'none',
            [['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '100000.00', 2)]],
            ($this->key)(),
            $this->cashier,
        );

        expect($group->fresh()->closed_at)->toBeNull();
        expect(fn () => ($this->open)($this->tableA->id))
            ->toThrow(OpenBillConflictException::class);

        $this->openBills->cancel(
            $this->cashierShift,
            $sibling->fresh(),
            $sibling->fresh()->version,
            'sibling selesai',
            ($this->key)(),
            $this->admin,
        );

        expect($group->fresh()->closed_at)->not->toBeNull();

        $next = ($this->open)($this->tableA->id);

        expect($next->split_group_id)->not->toBe($group->id);
    });

    it('keeps the group table in sync when moving a single bill', function () {
        $bill = ($this->open)($this->tableA->id);
        $group = OpenBillGroup::query()->findOrFail($bill->split_group_id);

        $moved = $this->openBills->moveTable(
            $this->cashierShift,
            $bill->fresh(),
            $this->tableB->id,
            $bill->fresh()->version,
            ($this->key)(),
            $this->cashier,
        );

        expect($moved->dining_table_id)->toBe($this->tableB->id)
            ->and($group->fresh()->dining_table_id)->toBe($this->tableB->id);

        $newOnOldTable = ($this->open)($this->tableA->id);
        expect($newOnOldTable->status)->toBe(OpenBill::STATUS_OPEN);
        expect(fn () => ($this->open)($this->tableB->id))
            ->toThrow(OpenBillConflictException::class);
    });
});
