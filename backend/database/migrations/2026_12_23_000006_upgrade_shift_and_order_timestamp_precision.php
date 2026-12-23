<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Sub-second precision for the cash reconciliation boundary columns.
     *
     * PostgreSQL `timestamp(0)` rounds to the nearest second, so an order
     * completed right before a close could be stored one second *after*
     * `ended_at`, and a void in the same second as the close would compare as
     * `voided_at == ended_at` instead of `>`. Both break the point-in-time
     * formulas of PRD-SR-SHF-002 §6.1, so the boundary columns move to
     * `timestamp(6)`.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE cashier_shifts ALTER COLUMN started_at TYPE timestamp(6) without time zone');
        DB::statement('ALTER TABLE cashier_shifts ALTER COLUMN ended_at TYPE timestamp(6) without time zone');
        DB::statement('ALTER TABLE orders ALTER COLUMN completed_at TYPE timestamp(6) without time zone');
        DB::statement('ALTER TABLE orders ALTER COLUMN voided_at TYPE timestamp(6) without time zone');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE cashier_shifts ALTER COLUMN started_at TYPE timestamp(0) without time zone');
        DB::statement('ALTER TABLE cashier_shifts ALTER COLUMN ended_at TYPE timestamp(0) without time zone');
        DB::statement('ALTER TABLE orders ALTER COLUMN completed_at TYPE timestamp(0) without time zone');
        DB::statement('ALTER TABLE orders ALTER COLUMN voided_at TYPE timestamp(0) without time zone');
    }
};
