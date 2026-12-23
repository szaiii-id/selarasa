<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Partial index for the dynamic post-close void block
     * (PRD-SR-SHF-002 §7). The existing (cashier_shift_id, completed_at)
     * index already covers the Z-Report aggregation and is not duplicated.
     */
    public function up(): void
    {
        DB::statement(
            'CREATE INDEX orders_cashier_shift_voided_at_index
             ON orders (cashier_shift_id, voided_at)
             WHERE voided_at IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS orders_cashier_shift_voided_at_index');
    }
};
