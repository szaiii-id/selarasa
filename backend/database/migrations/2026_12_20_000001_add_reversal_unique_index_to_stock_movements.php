<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A movement can be reversed at most once. The service checks this under a
     * row lock; the partial unique index is the backstop for concurrent calls.
     */
    public function up(): void
    {
        DB::statement(
            "CREATE UNIQUE INDEX stock_movements_reversal_reference_unique
             ON stock_movements (reference_movement_id)
             WHERE movement_type = 'REVERSAL' AND reference_movement_id IS NOT NULL"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS stock_movements_reversal_reference_unique');
    }
};
