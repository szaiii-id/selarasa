<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

describe('inventory report indexes', function () {

    it('registers the composite report indexes in PostgreSQL', function () {
        $definitions = collect(DB::select(
            "select tablename, indexname, indexdef
             from pg_indexes
             where schemaname = 'public'
               and tablename in ('stock_movements', 'stock_movement_requests')"
        ))->keyBy('indexname');

        expect($definitions->get('stock_movements_outlet_id_created_at_id_index')?->indexdef)
            ->toContain('ON public.stock_movements USING btree (outlet_id, created_at, id)')
            ->and($definitions->get('stock_movements_outlet_id_raw_material_id_created_at_id_index')?->indexdef)
            ->toContain('ON public.stock_movements USING btree (outlet_id, raw_material_id, created_at, id)')
            ->and($definitions->get('stock_movement_requests_outlet_id_created_at_id_index')?->indexdef)
            ->toContain('ON public.stock_movement_requests USING btree (outlet_id, created_at, id)')
            ->and($definitions->get('stock_movement_requests_outlet_id_material_created_at_index')?->indexdef)
            ->toContain('ON public.stock_movement_requests USING btree (outlet_id, raw_material_id, created_at)');

        $duplicateDefinitions = $definitions
            ->groupBy(fn (object $row): string => "{$row->tablename}|{$row->indexdef}")
            ->filter(fn ($group): bool => $group->count() > 1);

        expect($duplicateDefinitions)->toBeEmpty();
    });

    it('rolls back and reapplies the report indexes without touching the mutation trigger', function () {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_24_000004_add_inventory_report_indexes.php');

        $triggerQuery = DB::selectOne(
            "select t.tgname, t.tgenabled, p.proname
             from pg_trigger t
             join pg_class c on c.oid = t.tgrelid
             join pg_proc p on p.oid = t.tgfoid
             where c.relname = 'stock_movements'
               and t.tgname = 'stock_movements_prevent_mutation'
               and not t.tgisinternal"
        );

        expect($triggerQuery)->not->toBeNull()
            ->and($triggerQuery->proname)->toBe('prevent_stock_movement_mutation')
            ->and($triggerQuery->tgenabled)->toBeIn(['O', 'A'])
            ->and(Schema::hasIndex('stock_movements', 'stock_movements_outlet_id_created_at_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('stock_movements', 'stock_movements_outlet_id_raw_material_id_created_at_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('stock_movement_requests', 'stock_movement_requests_outlet_id_created_at_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('stock_movement_requests', 'stock_movement_requests_outlet_id_material_created_at_index'))->toBeTrue();

        $migration->down();

        expect(Schema::hasIndex('stock_movements', 'stock_movements_outlet_id_created_at_id_index'))->toBeFalse()
            ->and(Schema::hasIndex('stock_movements', 'stock_movements_outlet_id_raw_material_id_created_at_id_index'))->toBeFalse()
            ->and(Schema::hasIndex('stock_movement_requests', 'stock_movement_requests_outlet_id_created_at_id_index'))->toBeFalse()
            ->and(Schema::hasIndex('stock_movement_requests', 'stock_movement_requests_outlet_id_material_created_at_index'))->toBeFalse()
            ->and(DB::selectOne(
                "select t.tgenabled
                 from pg_trigger t
                 join pg_class c on c.oid = t.tgrelid
                 where c.relname = 'stock_movements'
                   and t.tgname = 'stock_movements_prevent_mutation'
                   and not t.tgisinternal"
            )?->tgenabled)->toBeIn(['O', 'A']);

        $migration->up();

        expect(Schema::hasIndex('stock_movements', 'stock_movements_outlet_id_created_at_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('stock_movements', 'stock_movements_outlet_id_raw_material_id_created_at_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('stock_movement_requests', 'stock_movement_requests_outlet_id_created_at_id_index'))->toBeTrue()
            ->and(Schema::hasIndex('stock_movement_requests', 'stock_movement_requests_outlet_id_material_created_at_index'))->toBeTrue()
            ->and(DB::selectOne(
                "select t.tgenabled
                 from pg_trigger t
                 join pg_class c on c.oid = t.tgrelid
                 where c.relname = 'stock_movements'
                   and t.tgname = 'stock_movements_prevent_mutation'
                   and not t.tgisinternal"
            )?->tgenabled)->toBeIn(['O', 'A']);
    });
});
