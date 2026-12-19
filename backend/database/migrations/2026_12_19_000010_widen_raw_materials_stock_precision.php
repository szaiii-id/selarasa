<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The legacy master columns are dual-written from the 4-decimal outlet
     * balances during the transition, so they need the same precision.
     * The API still exposes them as floats, so the contract does not change.
     */
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE raw_materials
                ALTER COLUMN current_stock TYPE NUMERIC(18,4) USING current_stock::NUMERIC(18,4),
                ALTER COLUMN minimum_stock TYPE NUMERIC(18,4) USING minimum_stock::NUMERIC(18,4)'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE raw_materials
                ALTER COLUMN current_stock TYPE NUMERIC(10,2) USING current_stock::NUMERIC(10,2),
                ALTER COLUMN minimum_stock TYPE NUMERIC(10,2) USING minimum_stock::NUMERIC(10,2)'
        );
    }
};
