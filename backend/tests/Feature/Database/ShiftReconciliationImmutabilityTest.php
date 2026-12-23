<?php

use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
use App\Models\CashierShiftHandover;
use App\Models\CashierShiftReconciliation;
use App\Models\CashierShiftReconciliationNote;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Run a mutation expected to be rejected by a trigger/constraint. The nested
 * transaction is a savepoint, so the surrounding test transaction survives
 * the PostgreSQL aborted-transaction state.
 */
function assertShiftMutationRejected(callable $mutation): void
{
    try {
        DB::transaction($mutation);
    } catch (QueryException) {
        return;
    }

    throw new RuntimeException('The database must reject this mutation.');
}

describe('shift reconciliation immutability', function () {

    it('rejects cash movement mutations', function () {
        $movement = CashierShiftCashMovement::factory()->create();

        assertShiftMutationRejected(
            fn () => DB::table('cashier_shift_cash_movements')->where('id', $movement->id)->update(['amount' => '1.00'])
        );
        assertShiftMutationRejected(
            fn () => DB::table('cashier_shift_cash_movements')->where('id', $movement->id)->delete()
        );

        expect(DB::table('cashier_shift_cash_movements')->where('id', $movement->id)->exists())->toBeTrue();
    });

    it('rejects reconciliation mutations', function () {
        $reconciliation = CashierShiftReconciliation::factory()->create();

        assertShiftMutationRejected(
            fn () => DB::table('cashier_shift_reconciliations')
                ->where('id', $reconciliation->id)
                ->update(['variance' => '0.00'])
        );
        assertShiftMutationRejected(
            fn () => DB::table('cashier_shift_reconciliations')->where('id', $reconciliation->id)->delete()
        );

        expect(DB::table('cashier_shift_reconciliations')->where('id', $reconciliation->id)->exists())->toBeTrue();
    });

    it('rejects reconciliation note mutations', function () {
        $note = CashierShiftReconciliationNote::factory()->create();

        assertShiftMutationRejected(
            fn () => DB::table('cashier_shift_reconciliation_notes')->where('id', $note->id)->update(['note' => 'tampered'])
        );
        assertShiftMutationRejected(
            fn () => DB::table('cashier_shift_reconciliation_notes')->where('id', $note->id)->delete()
        );

        expect(DB::table('cashier_shift_reconciliation_notes')->where('id', $note->id)->exists())->toBeTrue();
    });

    it('rejects handover mutations', function () {
        $handover = CashierShiftHandover::factory()->create();

        assertShiftMutationRejected(
            fn () => DB::table('cashier_shift_handovers')->where('id', $handover->id)->update(['amount_counted' => '1.00'])
        );
        assertShiftMutationRejected(
            fn () => DB::table('cashier_shift_handovers')->where('id', $handover->id)->delete()
        );

        expect(DB::table('cashier_shift_handovers')->where('id', $handover->id)->exists())->toBeTrue();
    });

    it('restricts deleting a shift that has handovers', function () {
        $handover = CashierShiftHandover::factory()->create();

        assertShiftMutationRejected(
            fn () => DB::table('cashier_shifts')->where('id', $handover->cashier_shift_id)->delete()
        );

        expect(CashierShift::query()->whereKey($handover->cashier_shift_id)->exists())->toBeTrue()
            ->and(DB::table('cashier_shift_handovers')->where('id', $handover->id)->exists())->toBeTrue();
    });
});

describe('shift reconciliation constraints', function () {

    it('validates cashier shift status, reconciliation status and version', function () {
        $shift = CashierShift::factory()->create();

        expect(fn () => DB::table('cashier_shifts')->where('id', $shift->id)->update(['status' => 'paused']))
            ->toThrow(QueryException::class);
        expect(fn () => DB::table('cashier_shifts')->where('id', $shift->id)->update(['reconciliation_status' => 'done']))
            ->toThrow(QueryException::class);
        expect(fn () => DB::table('cashier_shifts')->where('id', $shift->id)->update(['version' => -1]))
            ->toThrow(QueryException::class);
    });

    it('validates cash movement type and amount', function () {
        $movement = CashierShiftCashMovement::factory()->create();

        expect(fn () => DB::table('cashier_shift_cash_movements')->where('id', $movement->id)->update(['amount' => '0.00']))
            ->toThrow(QueryException::class);
        expect(fn () => DB::table('cashier_shift_cash_movements')->where('id', $movement->id)->update(['type' => 'CASH_ADJUST']))
            ->toThrow(QueryException::class);
    });
});
