<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Order voids write SALE_REVERSAL rows that point back at their SALE_OUT
     * rows. A movement can be reversed at most once across both reversal
     * vocabularies, so the partial unique index covers REVERSAL and
     * SALE_REVERSAL together.
     */
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS stock_movements_reversal_reference_unique');

        DB::statement(
            "CREATE UNIQUE INDEX stock_movements_reversal_reference_unique
             ON stock_movements (reference_movement_id)
             WHERE movement_type IN ('REVERSAL', 'SALE_REVERSAL') AND reference_movement_id IS NOT NULL"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS stock_movements_reversal_reference_unique');

        DB::statement(
            "CREATE UNIQUE INDEX stock_movements_reversal_reference_unique
             ON stock_movements (reference_movement_id)
             WHERE movement_type = 'REVERSAL' AND reference_movement_id IS NOT NULL"
        );
    }
};
