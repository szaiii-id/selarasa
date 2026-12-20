<?php

use App\Models\StockMovement;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->movement = StockMovement::factory()->create([
        'movement_type' => 'PURCHASE_IN',
        'reason' => 'Pembelian awal',
    ]);
});

describe('stock movement database immutability', function () {

    it('rejects an UPDATE at the database level', function () {
        try {
            DB::transaction(function () {
                DB::table('stock_movements')
                    ->where('id', $this->movement->id)
                    ->update(['reason' => 'tampered']);
            });

            $this->fail('The database trigger must reject updates to stock_movements.');
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('immutable');
        }

        // The savepoint rollback leaves the outer test transaction usable.
        expect(DB::table('stock_movements')->where('id', $this->movement->id)->value('reason'))
            ->toBe('Pembelian awal');
    });

    it('rejects a DELETE at the database level', function () {
        try {
            DB::transaction(function () {
                DB::table('stock_movements')->where('id', $this->movement->id)->delete();
            });

            $this->fail('The database trigger must reject deletes on stock_movements.');
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('immutable');
        }

        expect(DB::table('stock_movements')->where('id', $this->movement->id)->exists())->toBeTrue();
    });

    it('still allows INSERT of new ledger rows', function () {
        $new = StockMovement::factory()->create([
            'movement_type' => 'MANUAL_OUT',
            'reason' => 'Pemakaian',
        ]);

        expect(DB::table('stock_movements')->where('id', $new->id)->exists())->toBeTrue();
    });
});
