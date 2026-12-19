<?php

use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->rerunExtensionMigration = function (): void {
        $migration = require database_path(
            'migrations/2026_12_19_000009_extend_stock_movements_for_wac.php'
        );

        $migration->down();
        $migration->up();
    };
});

describe('stock movement costing extension', function () {

    it('adds the costing and audit columns', function () {
        expect(Schema::hasColumns('stock_movements', [
            'outlet_id',
            'qty_delta',
            'input_unit_id',
            'input_qty',
            'cost_input_mode',
            'gross_total_cost',
            'discount_amount',
            'allocated_extra_cost',
            'net_total_cost',
            'unit_cost_snapshot',
            'wac_before',
            'wac_after',
            'value_before',
            'value_delta',
            'value_after',
            'cost_source',
            'reference_movement_id',
            'approved_by',
            'idempotency_key',
            'request_fingerprint',
        ]))->toBeTrue();
    });

    it('widens quantity and balances to four decimal places', function () {
        $movement = StockMovement::factory()->create([
            'quantity' => '12.3456',
            'balance_before' => '1.2345',
            'balance_after' => '13.5801',
            'qty_delta' => '12.3456',
        ]);

        $fresh = $movement->fresh();

        expect($fresh->quantity)->toBe('12.3456')
            ->and($fresh->balance_before)->toBe('1.2345')
            ->and($fresh->balance_after)->toBe('13.5801')
            ->and($fresh->qty_delta)->toBe('12.3456');
    });

    it('backfills legacy movements with qty delta, outlet and the new types', function () {
        $material = RawMaterial::factory()->create();
        $user = User::factory()->create();

        $in = StockMovement::factory()->create([
            'raw_material_id' => $material->id,
            'user_id' => $user->id,
            'movement_type' => 'IN',
            'quantity' => '10.5',
        ]);
        $out = StockMovement::factory()->create([
            'raw_material_id' => $material->id,
            'user_id' => $user->id,
            'movement_type' => 'OUT',
            'quantity' => '-3',
        ]);
        $adjustment = StockMovement::factory()->create([
            'raw_material_id' => $material->id,
            'user_id' => $user->id,
            'movement_type' => 'ADJUSTMENT',
            'quantity' => '2',
        ]);

        ($this->rerunExtensionMigration)();

        $outlet = Outlet::query()->where('code', 'OUTLET-01')->firstOrFail();

        expect($in->fresh()->movement_type)->toBe('PURCHASE_IN')
            ->and($in->fresh()->qty_delta)->toBe('10.5000')
            ->and($in->fresh()->outlet_id)->toBe($outlet->id)
            ->and($in->fresh()->cost_source)->toBe('legacy_unvalued')
            ->and($out->fresh()->movement_type)->toBe('MANUAL_OUT')
            ->and($out->fresh()->qty_delta)->toBe('-3.0000')
            ->and($adjustment->fresh()->movement_type)->toBe('MANUAL_ADJUST')
            ->and($adjustment->fresh()->qty_delta)->toBe('2.0000');
    });

    it('keeps idempotency keys unique while allowing many nulls', function () {
        $material = RawMaterial::factory()->create();
        $user = User::factory()->create();

        StockMovement::factory()->count(2)->create([
            'raw_material_id' => $material->id,
            'user_id' => $user->id,
            'idempotency_key' => null,
        ]);

        StockMovement::factory()->create([
            'raw_material_id' => $material->id,
            'user_id' => $user->id,
            'idempotency_key' => 'same-key',
        ]);

        expect(fn () => StockMovement::factory()->create([
            'raw_material_id' => $material->id,
            'user_id' => $user->id,
            'idempotency_key' => 'same-key',
        ]))->toThrow(QueryException::class);
    });
});
