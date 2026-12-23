<?php

use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\OutletReconciliationSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

describe('shift reconciliation schema', function () {

    it('upgrades every boundary timestamp to microsecond precision', function () {
        $rows = DB::select(
            "select table_name, column_name, datetime_precision
             from information_schema.columns
             where (table_name = 'cashier_shifts' and column_name in ('started_at','ended_at'))
                or (table_name = 'orders' and column_name in ('completed_at','voided_at'))
             order by table_name, column_name"
        );

        $actual = collect($rows)
            ->mapWithKeys(fn (object $row): array => ["{$row->table_name}.{$row->column_name}" => (int) $row->datetime_precision])
            ->all();

        expect($actual)->toBe([
            'cashier_shifts.ended_at' => 6,
            'cashier_shifts.started_at' => 6,
            'orders.completed_at' => 6,
            'orders.voided_at' => 6,
        ]);
    });

    it('backfills reconciliation settings for the default outlet', function () {
        $outletId = (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');
        $settings = OutletReconciliationSetting::query()->where('outlet_id', $outletId)->firstOrFail();

        expect($settings->cash_out_approval_threshold)->toBe('100000.00')
            ->and($settings->variance_note_threshold)->toBe('0.00')
            ->and($settings->blind_close_enabled)->toBeTrue()
            ->and($settings->enforce_cash_out_balance_guard)->toBeTrue()
            ->and($settings->version)->toBe(0);
    });

    it('backfills legacy closed shifts as legacy_unreconciled', function () {
        $closed = CashierShift::factory()->create(['status' => CashierShift::STATUS_CLOSED]);
        $open = CashierShift::factory()->create(['status' => CashierShift::STATUS_OPEN]);

        // Re-run the migration against a simulated pre-migration schema; the
        // surrounding RefreshDatabase transaction rolls the DDL back.
        $migration = require database_path('migrations/2026_12_23_000011_extend_cashier_shifts_for_reconciliation.php');
        $migration->down();
        $migration->up();

        expect($closed->fresh()->reconciliation_status)->toBe(CashierShift::RECONCILIATION_LEGACY)
            ->and($open->fresh()->reconciliation_status)->toBe(CashierShift::RECONCILIATION_OPEN);
    });

    it('adds the post-close void partial index without duplicating the completed_at index', function () {
        $indexes = collect(DB::select("select indexname from pg_indexes where tablename = 'orders'"))
            ->pluck('indexname')
            ->all();

        expect($indexes)->toContain('orders_cashier_shift_voided_at_index')
            ->and(array_count_values($indexes)['orders_cashier_shift_id_completed_at_index'] ?? 0)->toBe(1);
    });
});
