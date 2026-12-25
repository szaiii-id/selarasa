<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Indexes for PRD-SR-REP-002 inventory operational reports.
     *
     * Existing single-column indexes stay untouched; these composites cover
     * per-outlet date ranges, opening balances, stock cards, and movement
     * request lists. The immutability trigger and historical rows are not
     * modified.
     */
    public function up(): void
    {
        DB::statement(
            'CREATE INDEX stock_movements_outlet_id_created_at_id_index
             ON stock_movements (outlet_id, created_at, id)'
        );
        DB::statement(
            'CREATE INDEX stock_movements_outlet_id_raw_material_id_created_at_id_index
             ON stock_movements (outlet_id, raw_material_id, created_at, id)'
        );
        DB::statement(
            'CREATE INDEX stock_movement_requests_outlet_id_created_at_id_index
             ON stock_movement_requests (outlet_id, created_at, id)'
        );
        // Report queries always filter outlet_id first, so the per-outlet
        // composite is more useful than (raw_material_id, created_at) alone.
        // The name is shortened to fit PostgreSQL's 63-byte identifier limit.
        DB::statement(
            'CREATE INDEX stock_movement_requests_outlet_id_material_created_at_index
             ON stock_movement_requests (outlet_id, raw_material_id, created_at)'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS stock_movement_requests_outlet_id_material_created_at_index');
        DB::statement('DROP INDEX IF EXISTS stock_movement_requests_outlet_id_created_at_id_index');
        DB::statement('DROP INDEX IF EXISTS stock_movements_outlet_id_raw_material_id_created_at_id_index');
        DB::statement('DROP INDEX IF EXISTS stock_movements_outlet_id_created_at_id_index');
    }
};
