<?php

use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Models\StockOpname;
use App\Models\StockOpnameEvent;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function assertStockOpnameMutationRejected(callable $mutation): void
{
    try {
        DB::transaction($mutation);
    } catch (QueryException) {
        expect(true)->toBeTrue();

        return;
    }

    throw new RuntimeException('The database must reject this mutation.');
}

function insertStockOpname(User $actor, array $overrides = []): int
{
    $outletId = (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');

    return (int) DB::table('stock_opnames')->insertGetId([
        'outlet_id' => $outletId,
        'opname_number' => $overrides['opname_number'] ?? 'OPN-'.Str::upper(Str::random(10)),
        'scope_type' => 'full',
        'status' => 'draft',
        'created_by' => $actor->id,
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ]);
}

function insertStockOpnameItem(int $opnameId, int $materialId, array $overrides = []): int
{
    return (int) DB::table('stock_opname_items')->insertGetId([
        'stock_opname_id' => $opnameId,
        'raw_material_id' => $materialId,
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ]);
}

describe('stock opname schema', function () {

    it('creates the tables with UUID actors and BIGINT entities', function () {
        $actor = User::factory()->create();
        $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
        $unit = Unit::factory()->create();
        $material = RawMaterial::factory()->create(['base_unit_id' => $unit->id]);

        $opnameId = insertStockOpname($actor, [
            'opname_number' => 'OPN-OUTLET-01-20261226-0001',
            'scope_type' => 'selected',
            'scope_meta' => json_encode(['raw_material_ids' => [$material->id]]),
        ]);

        $itemId = insertStockOpnameItem($opnameId, $material->id, [
            'base_unit_id' => $unit->id,
            'system_qty_snapshot' => '10.0000',
            'wac_snapshot' => '12500.0000',
            'counted_qty' => '9.5000',
            'reason_code' => 'shrinkage',
        ]);

        DB::table('stock_opname_events')->insert([
            'stock_opname_id' => $opnameId,
            'event_type' => 'CREATED',
            'actor_id' => $actor->id,
            'payload' => json_encode(['source' => 'test']),
            'created_at' => now(),
        ]);

        DB::table('stock_opname_active_locks')->insert([
            'outlet_id' => $outlet->id,
            'raw_material_id' => $material->id,
            'stock_opname_id' => $opnameId,
            'created_at' => now(),
        ]);

        expect(DB::table('stock_opnames')->where('id', $opnameId)->value('created_by'))->toBe($actor->id)
            ->and(DB::table('stock_opname_items')->where('id', $itemId)->value('raw_material_id'))->toBe($material->id)
            ->and(DB::table('stock_opname_items')->where('id', $itemId)->value('base_unit_id'))->toBe($unit->id)
            ->and(DB::table('stock_opname_events')->where('stock_opname_id', $opnameId)->value('actor_id'))->toBe($actor->id)
            ->and(DB::table('stock_opname_active_locks')->where('outlet_id', $outlet->id)->exists())->toBeTrue();
    });

    it('enforces UUID and foreign key constraints on actors', function () {
        $actor = User::factory()->create();
        $opnameId = insertStockOpname($actor);

        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->insert([
                'outlet_id' => Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id'),
                'opname_number' => 'OPN-BAD-UUID',
                'created_by' => 'not-a-uuid',
                'created_at' => now(),
                'updated_at' => now(),
            ])
        );

        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->insert([
                'outlet_id' => Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id'),
                'opname_number' => 'OPN-MISSING-ACTOR',
                'created_by' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ])
        );

        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opname_events')->insert([
                'stock_opname_id' => $opnameId,
                'event_type' => 'CREATED',
                'actor_id' => 'not-a-uuid',
                'created_at' => now(),
            ])
        );
    });

    it('enforces header CHECK constraints and uniqueness', function () {
        $actor = User::factory()->create();
        $outletId = (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');

        $base = [
            'outlet_id' => $outletId,
            'opname_number' => 'OPN-'.Str::upper(Str::random(8)),
            'created_by' => $actor->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->insert([...$base, 'scope_type' => 'bogus'])
        );
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->insert([...$base, 'status' => 'unknown'])
        );
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->insert([...$base, 'snapshot_refresh_count' => -1])
        );
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->insert([...$base, 'version' => 0])
        );

        insertStockOpname($actor, ['opname_number' => 'OPN-DUPLICATE']);
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->insert([...$base, 'opname_number' => 'OPN-DUPLICATE'])
        );

        insertStockOpname($actor, ['opname_number' => 'OPN-SEQ']);
        assertStockOpnameMutationRejected(
            fn () => DB::table('outlet_opname_sequences')->insert([
                'outlet_id' => $outletId,
                'business_date' => '2026-12-26',
                'last_sequence' => -1,
                'created_at' => now(),
                'updated_at' => now(),
            ])
        );
    });

    it('enforces item CHECK constraints and one row per material per opname', function () {
        $actor = User::factory()->create();
        $material = RawMaterial::factory()->create();
        $opnameId = insertStockOpname($actor);

        assertStockOpnameMutationRejected(
            fn () => insertStockOpnameItem($opnameId, $material->id, ['counted_qty' => '-0.0001'])
        );
        assertStockOpnameMutationRejected(
            fn () => insertStockOpnameItem($opnameId, $material->id, ['input_qty' => '-1'])
        );
        assertStockOpnameMutationRejected(
            fn () => insertStockOpnameItem($opnameId, $material->id, ['reason_code' => 'not-a-reason'])
        );

        insertStockOpnameItem($opnameId, $material->id);

        assertStockOpnameMutationRejected(
            fn () => insertStockOpnameItem($opnameId, $material->id)
        );
    });

    it('allows only one active lock per outlet and material', function () {
        $actor = User::factory()->create();
        $outletId = (int) Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');
        $firstMaterial = RawMaterial::factory()->create();
        $secondMaterial = RawMaterial::factory()->create();
        $opnameId = insertStockOpname($actor);

        DB::table('stock_opname_active_locks')->insert([
            'outlet_id' => $outletId,
            'raw_material_id' => $firstMaterial->id,
            'stock_opname_id' => $opnameId,
            'created_at' => now(),
        ]);

        // A different material is independent.
        DB::table('stock_opname_active_locks')->insert([
            'outlet_id' => $outletId,
            'raw_material_id' => $secondMaterial->id,
            'stock_opname_id' => $opnameId,
            'created_at' => now(),
        ]);

        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opname_active_locks')->insert([
                'outlet_id' => $outletId,
                'raw_material_id' => $firstMaterial->id,
                'stock_opname_id' => $opnameId,
                'created_at' => now(),
            ])
        );

        expect(DB::table('stock_opname_active_locks')->count())->toBe(2);
    });
});

describe('stock opname triggers', function () {

    it('registers the immutability triggers', function () {
        $triggers = DB::select(
            "select t.tgname, p.proname
             from pg_trigger t
             join pg_class c on c.oid = t.tgrelid
             join pg_proc p on p.oid = t.tgfoid
             where not t.tgisinternal
               and t.tgname in (
                 'stock_opname_events_prevent_mutation',
                 'stock_opnames_prevent_terminal_mutation',
                 'stock_opname_items_prevent_terminal_mutation'
               )"
        );

        expect(collect($triggers)->pluck('tgname')->sort()->values()->all())->toBe([
            'stock_opname_events_prevent_mutation',
            'stock_opname_items_prevent_terminal_mutation',
            'stock_opnames_prevent_terminal_mutation',
        ]);
    });

    it('keeps stock_opname_events append-only', function () {
        $actor = User::factory()->create();
        $opnameId = insertStockOpname($actor);
        $eventId = (int) DB::table('stock_opname_events')->insertGetId([
            'stock_opname_id' => $opnameId,
            'event_type' => 'CREATED',
            'actor_id' => $actor->id,
            'payload' => json_encode([]),
            'created_at' => now(),
        ]);

        $event = StockOpnameEvent::query()->findOrFail($eventId);
        expect(fn () => $event->update(['event_type' => 'CHANGED']))->toThrow(RuntimeException::class)
            ->and(fn () => $event->delete())->toThrow(RuntimeException::class);

        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opname_events')->where('id', $eventId)->update(['event_type' => 'CHANGED'])
        );
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opname_events')->where('id', $eventId)->delete()
        );

        expect(DB::table('stock_opname_events')->where('id', $eventId)->value('event_type'))->toBe('CREATED');
    });

    it('rejects deleting opnames in every status', function () {
        $actor = User::factory()->create();
        $opnameId = insertStockOpname($actor);

        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->where('id', $opnameId)->delete()
        );

        expect(DB::table('stock_opnames')->where('id', $opnameId)->exists())->toBeTrue();
    });

    it('blocks mutations once an opname is terminal', function (string $terminalStatus) {
        $actor = User::factory()->create();
        $material = RawMaterial::factory()->create();
        $opnameId = insertStockOpname($actor);
        $itemId = insertStockOpnameItem($opnameId, $material->id);

        DB::table('stock_opnames')->where('id', $opnameId)->update([
            'status' => $terminalStatus,
            'updated_at' => now(),
        ]);

        // Header is frozen.
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->where('id', $opnameId)->update(['notes' => 'late edit'])
        );
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->where('id', $opnameId)->update(['status' => 'draft'])
        );
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opnames')->where('id', $opnameId)->delete()
        );

        // Items are frozen for INSERT, UPDATE and DELETE.
        $otherMaterial = RawMaterial::factory()->create();
        assertStockOpnameMutationRejected(
            fn () => insertStockOpnameItem($opnameId, $otherMaterial->id)
        );
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opname_items')->where('id', $itemId)->update(['counted_qty' => '5'])
        );
        assertStockOpnameMutationRejected(
            fn () => DB::table('stock_opname_items')->where('id', $itemId)->delete()
        );

        expect(DB::table('stock_opnames')->where('id', $opnameId)->value('status'))->toBe($terminalStatus)
            ->and(DB::table('stock_opname_items')->where('id', $itemId)->exists())->toBeTrue();
    })->with(['posted', 'cancelled']);

    it('keeps items editable while the opname is not terminal', function () {
        $actor = User::factory()->create();
        $material = RawMaterial::factory()->create();
        $opnameId = insertStockOpname($actor);
        $itemId = insertStockOpnameItem($opnameId, $material->id);

        DB::table('stock_opnames')->where('id', $opnameId)->update(['status' => 'in_progress']);
        DB::table('stock_opname_items')->where('id', $itemId)->update(['counted_qty' => '7.0000']);
        expect(DB::table('stock_opname_items')->where('id', $itemId)->value('counted_qty'))->toBe('7.0000');

        // Rejected submissions return to in_progress, never terminal.
        DB::table('stock_opnames')->where('id', $opnameId)->update(['status' => 'submitted']);
        DB::table('stock_opnames')->where('id', $opnameId)->update([
            'status' => 'in_progress',
            'rejection_reason' => 'recount please',
        ]);
        DB::table('stock_opname_items')->where('id', $itemId)->update(['is_recount_flagged' => true]);
        DB::table('stock_opname_items')->where('id', $itemId)->delete();

        expect(DB::table('stock_opname_items')->where('id', $itemId)->exists())->toBeFalse()
            ->and(StockOpname::query()->findOrFail($opnameId)->status)->toBe(StockOpname::STATUS_IN_PROGRESS);
    });
});
