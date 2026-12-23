<?php

use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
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

    it('allows only one open bill per table', function () {
        $table = DiningTable::factory()->create();

        $first = OpenBill::factory()->create(['dining_table_id' => $table->id]);

        assertDiningMutationRejected(
            fn () => OpenBill::factory()->create(['dining_table_id' => $table->id])
        );

        // A terminal bill frees the table slot.
        DB::table('open_bills')->where('id', $first->id)->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_reason' => 'demo cancel',
            'updated_at' => now(),
        ]);

        $second = OpenBill::factory()->create(['dining_table_id' => $table->id]);

        expect($second->id)->not->toBe($first->id);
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
        $event = OpenBillEvent::factory()->create();

        assertDiningMutationRejected(fn () => DB::table('open_bill_events')->where('id', $event->id)->update(['reason' => 'tampered']));
        assertDiningMutationRejected(fn () => DB::table('open_bill_events')->where('id', $event->id)->delete());

        expect(DB::table('open_bill_events')->where('id', $event->id)->exists())->toBeTrue();
    });
});
