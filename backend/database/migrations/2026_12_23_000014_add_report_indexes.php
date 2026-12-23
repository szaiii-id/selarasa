<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Indexes for the Back Office report queries (PRD-SR-REP-001 §7).
     *
     * Existing indexes are intentionally not duplicated:
     * - orders already has (outlet_id, completed_at), (cashier_shift_id,
     *   completed_at) and the partial (cashier_shift_id, voided_at).
     */
    public function up(): void
    {
        DB::statement(
            'CREATE INDEX orders_outlet_id_voided_at_index
             ON orders (outlet_id, voided_at)
             WHERE voided_at IS NOT NULL'
        );
        DB::statement('CREATE INDEX order_items_product_variant_id_index ON order_items (product_variant_id)');
        DB::statement(
            'CREATE INDEX cashier_shift_reconciliations_outlet_id_shift_ended_at_index
             ON cashier_shift_reconciliations (outlet_id, shift_ended_at)'
        );
        DB::statement(
            'CREATE INDEX stock_movements_outlet_id_movement_type_created_at_index
             ON stock_movements (outlet_id, movement_type, created_at)'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS stock_movements_outlet_id_movement_type_created_at_index');
        DB::statement('DROP INDEX IF EXISTS cashier_shift_reconciliations_outlet_id_shift_ended_at_index');
        DB::statement('DROP INDEX IF EXISTS order_items_product_variant_id_index');
        DB::statement('DROP INDEX IF EXISTS orders_outlet_id_voided_at_index');
    }
};
