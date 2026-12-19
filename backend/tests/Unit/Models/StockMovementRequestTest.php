<?php

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Models\StockMovement;
use App\Models\StockMovementRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

describe('StockMovementRequest model', function () {

    it('creates a pending request through its factory', function () {
        $request = StockMovementRequest::factory()->create();

        expect($request->fresh())
            ->status->toBe(StockMovementRequest::STATUS_PENDING)
            ->and($request->idempotency_key)->toBeNull()
            ->and($request->payload)->toBeArray()
            ->and($request->payload['input_qty'])->toBe('10')
            ->and($request->request_fingerprint)->toHaveLength(64);
    });

    it('casts the payload to an array and keeps decimal strings intact', function () {
        $request = StockMovementRequest::factory()->create([
            'payload' => [
                'raw_material_id' => 1,
                'movement_type' => 'PURCHASE_IN',
                'input_qty' => '10.5000',
                'gross_total_cost' => '150000.00',
            ],
        ]);

        expect($request->fresh()->payload)
            ->toEqual([
                'raw_material_id' => 1,
                'movement_type' => 'PURCHASE_IN',
                'input_qty' => '10.5000',
                'gross_total_cost' => '150000.00',
            ]);
    });

    it('casts review context columns to four decimals', function () {
        $request = StockMovementRequest::factory()->create([
            'variance_percent' => '100',
            'unit_cost_snapshot' => '30000',
            'wac_before' => '15000',
        ]);

        expect($request->fresh())
            ->variance_percent->toBe('100.00')
            ->and($request->unit_cost_snapshot)->toBe('30000.0000')
            ->and($request->wac_before)->toBe('15000.0000');
    });

    it('rejects an unknown status', function () {
        expect(fn () => StockMovementRequest::factory()->create(['status' => 'cancelled']))
            ->toThrow(QueryException::class);
    });

    it('defaults to pending at the database level', function () {
        $id = StockMovementRequest::factory()->create()->id;

        expect(DB::table('stock_movement_requests')->where('id', $id)->value('status'))
            ->toBe('pending');
    });

    it('rejects a duplicate idempotency key', function () {
        StockMovementRequest::factory()->create(['idempotency_key' => 'same-key']);

        expect(fn () => StockMovementRequest::factory()->create(['idempotency_key' => 'same-key']))
            ->toThrow(QueryException::class);
    });

    it('allows many requests without an idempotency key', function () {
        StockMovementRequest::factory()->count(3)->create(['idempotency_key' => null]);

        expect(StockMovementRequest::count())->toBe(3);
    });

    it('links at most one request to a resulting movement', function () {
        $movement = StockMovement::factory()->create();

        StockMovementRequest::factory()->create([
            'status' => StockMovementRequest::STATUS_APPROVED,
            'resulting_movement_id' => $movement->id,
        ]);

        expect(fn () => StockMovementRequest::factory()->create([
            'status' => StockMovementRequest::STATUS_APPROVED,
            'resulting_movement_id' => $movement->id,
        ]))->toThrow(QueryException::class);
    });

    it('requires a fingerprint', function () {
        expect(fn () => StockMovementRequest::factory()->create(['request_fingerprint' => null]))
            ->toThrow(QueryException::class);
    });

    it('exposes requester, reviewer, material, outlet and resulting movement relations', function () {
        $requester = User::factory()->create(['role' => Role::Inventory->value]);
        $reviewer = User::factory()->create(['role' => Role::Manager->value]);
        $movement = StockMovement::factory()->create();

        $request = StockMovementRequest::factory()->create([
            'requested_by' => $requester->id,
            'reviewed_by' => $reviewer->id,
            'status' => StockMovementRequest::STATUS_APPROVED,
            'resulting_movement_id' => $movement->id,
        ]);

        $fresh = $request->fresh();

        expect($fresh->requestedBy->id)->toBe($requester->id)
            ->and($fresh->reviewedBy->id)->toBe($reviewer->id)
            ->and($fresh->rawMaterial)->toBeInstanceOf(RawMaterial::class)
            ->and($fresh->outlet)->toBeInstanceOf(Outlet::class)
            ->and($fresh->resultingMovement->id)->toBe($movement->id);
    });

    it('reports whether a request is still pending', function () {
        $pending = StockMovementRequest::factory()->create();
        $rejected = StockMovementRequest::factory()->create([
            'status' => StockMovementRequest::STATUS_REJECTED,
        ]);

        expect($pending->isPending())->toBeTrue()
            ->and($rejected->isPending())->toBeFalse();
    });

    it('indexes every foreign key column for restrict-delete checks', function () {
        foreach ([
            'stock_movement_requests_outlet_id_index',
            'stock_movement_requests_raw_material_id_index',
            'stock_movement_requests_requested_by_index',
            'stock_movement_requests_reviewed_by_index',
        ] as $index) {
            expect(Schema::hasIndex('stock_movement_requests', $index))->toBeTrue();
        }

        expect(Schema::hasIndex('stock_movement_requests', 'stock_movement_requests_resulting_movement_id_unique'))
            ->toBeTrue();
    });
});
