<?php

use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\OpenBillItemModifier;
use App\Models\Outlet;
use App\Models\OutletDiningSetting;
use Database\Seeders\DiningSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function assertDiningMutationRejected(callable $mutation): void
{
    try {
        DB::transaction($mutation);
    } catch (QueryException) {
        return;
    }

    throw new RuntimeException('The database must reject this mutation.');
}

describe('dining schema', function () {

    it('backfills dining settings for the default outlet', function () {
        $outletId = (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');
        $settings = OutletDiningSetting::query()->where('outlet_id', $outletId)->firstOrFail();

        expect($settings->enforce_stock_soft_check)->toBeTrue()
            ->and($settings->require_pin_for_reprint)->toBeFalse()
            ->and($settings->allow_hold_without_table)->toBeTrue()
            ->and($settings->version)->toBe(0);
    });

    it('seeds the demo floor plan idempotently', function () {
        $this->seed(DiningSeeder::class);
        $this->seed(DiningSeeder::class);

        expect(DiningArea::query()->count())->toBe(3)
            ->and(DiningTable::query()->count())->toBe(12);
    });

    it('allows one active group per table while allowing split bills inside it', function () {
        $table = DiningTable::factory()->create();
        $group = OpenBillGroup::factory()->forTable($table)->create();

        $first = OpenBill::factory()->create([
            'outlet_id' => $table->outlet_id,
            'dining_table_id' => $table->id,
            'split_group_id' => $group->id,
        ]);
        $second = OpenBill::factory()->create([
            'outlet_id' => $table->outlet_id,
            'dining_table_id' => $table->id,
            'split_group_id' => $group->id,
        ]);

        expect(OpenBill::query()
            ->where('split_group_id', $group->id)
            ->where('status', OpenBill::STATUS_OPEN)
            ->count())->toBe(2)
            ->and($first->split_group_id)->toBe($group->id)
            ->and($second->split_group_id)->toBe($group->id);

        // A second active group on the same table is rejected even though
        // multiple open bills in the first group are allowed.
        assertDiningMutationRejected(
            fn () => OpenBillGroup::factory()->forTable($table)->create()
        );
        assertDiningMutationRejected(
            fn () => OpenBill::factory()->create([
                'outlet_id' => $table->outlet_id,
                'dining_table_id' => $table->id,
            ])
        );

        // Once the group is closed, a new active group on that table works.
        DB::table('open_bill_groups')->where('id', $group->id)->update([
            'closed_at' => now(),
            'updated_at' => now(),
        ]);

        $nextGroup = OpenBillGroup::factory()->forTable($table)->create();
        expect($nextGroup->fresh()->closed_at)->toBeNull();

        // Holds without a table are exempt from the active-table uniqueness.
        $holdA = OpenBillGroup::factory()->create(['outlet_id' => $table->outlet_id, 'dining_table_id' => null]);
        $holdB = OpenBillGroup::factory()->create(['outlet_id' => $table->outlet_id, 'dining_table_id' => null]);
        expect($holdA->id)->not->toBe($holdB->id);
    });

    it('requires split_group_id and keeps its foreign key restricted', function () {
        $bill = OpenBill::factory()->create();

        assertDiningMutationRejected(
            fn () => DB::table('open_bills')->where('id', $bill->id)->update(['split_group_id' => null])
        );
        assertDiningMutationRejected(
            fn () => DB::table('open_bill_groups')->where('id', $bill->split_group_id)->delete()
        );

        expect(DB::table('open_bill_groups')->where('id', $bill->split_group_id)->exists())->toBeTrue()
            ->and(OpenBill::query()->whereKey($bill->id)->value('split_group_id'))->toBe($bill->split_group_id);
    });

    it('enforces the terminal state check', function () {
        $bill = OpenBill::factory()->create();

        expect(fn () => DB::table('open_bills')->where('id', $bill->id)->update([
            'status' => 'settled',
            'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });
});

describe('open bill immutability', function () {

    it('locks fired items but lets drafts change', function () {
        $draft = OpenBillItem::factory()->create();
        $draft->update(['quantity' => 2]);
        expect($draft->fresh()->quantity)->toBe(2);

        $fired = OpenBillItem::factory()->fired(1)->create();

        assertDiningMutationRejected(fn () => DB::table('open_bill_items')->where('id', $fired->id)->update(['unit_price_snapshot' => '1.00']));
        assertDiningMutationRejected(fn () => DB::table('open_bill_items')->where('id', $fired->id)->delete());
        expect(DB::table('open_bill_items')->where('id', $fired->id)->exists())->toBeTrue();

        // fired -> voided with the audit fields is the only allowed change.
        $fired->update([
            'status' => OpenBillItem::STATUS_VOIDED,
            'voided_at' => now(),
            'void_reason' => 'salah input',
        ]);
        expect($fired->fresh()->status)->toBe(OpenBillItem::STATUS_VOIDED);
    });

    it('rejects modifier mutations after fire', function () {
        $draftModifier = OpenBillItemModifier::factory()->create();
        DB::table('open_bill_item_modifiers')->where('id', $draftModifier->id)->delete();

        $fired = OpenBillItem::factory()->fired(1)->create();
        $modifier = OpenBillItemModifier::factory()->create(['open_bill_item_id' => $fired->id]);

        assertDiningMutationRejected(fn () => DB::table('open_bill_item_modifiers')->where('id', $modifier->id)->update(['price_delta_snapshot' => '1.00']));
        assertDiningMutationRejected(fn () => DB::table('open_bill_item_modifiers')->where('id', $modifier->id)->delete());

        expect(DB::table('open_bill_item_modifiers')->where('id', $modifier->id)->exists())->toBeTrue();
    });

    it('keeps material reservations immutable except a single release', function () {
        $material = OpenBillItemMaterial::factory()->create();

        assertDiningMutationRejected(fn () => DB::table('open_bill_item_materials')->where('id', $material->id)->update(['reserved_qty' => '1.0000']));
        assertDiningMutationRejected(fn () => DB::table('open_bill_item_materials')->where('id', $material->id)->delete());

        DB::table('open_bill_item_materials')->where('id', $material->id)->update([
            'released_at' => now(),
            'release_reason' => OpenBillItemMaterial::RELEASE_ITEM_VOIDED,
        ]);

        assertDiningMutationRejected(fn () => DB::table('open_bill_item_materials')->where('id', $material->id)->update([
            'release_reason' => OpenBillItemMaterial::RELEASE_BILL_SETTLED,
        ]));

        expect(DB::table('open_bill_item_materials')->where('id', $material->id)->value('release_reason'))
            ->toBe(OpenBillItemMaterial::RELEASE_ITEM_VOIDED);
    });

    it('keeps the event ledger append-only', function () {
        $event = OpenBillEvent::factory()->create(['event_type' => OpenBillEvent::BILL_SPLIT_IN]);
        $splitOut = OpenBillEvent::factory()->create(['event_type' => OpenBillEvent::BILL_SPLIT_OUT]);

        assertDiningMutationRejected(fn () => DB::table('open_bill_events')->where('id', $splitOut->id)->update(['reason' => 'tampered']));
        assertDiningMutationRejected(fn () => DB::table('open_bill_events')->where('id', $splitOut->id)->delete());

        expect(DB::table('open_bill_events')->where('id', $splitOut->id)->exists())->toBeTrue()
            ->and(OpenBillEvent::query()->whereKey($event->id)->value('event_type'))->toBe(OpenBillEvent::BILL_SPLIT_IN);
    });

    it('rejects unknown open bill event types', function () {
        assertDiningMutationRejected(
            fn () => OpenBillEvent::factory()->create(['event_type' => 'BILL_SPLIT_UNKNOWN'])
        );

        expect(OpenBillEvent::query()->where('event_type', 'BILL_SPLIT_UNKNOWN')->exists())->toBeFalse();
    });
});
