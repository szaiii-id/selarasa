<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Gateway-settled orders use idempotency_key `payment-intent:{uuid}`
     * (PRD-SR-PAY-003 §4.2 / §7.3), which needs a string column instead of
     * the phase-1 UUID column. Manual checkout UUIDs remain valid strings.
     */
    public function up(): void
    {
        DB::statement(
            'ALTER TABLE orders ALTER COLUMN idempotency_key TYPE VARCHAR(64) USING idempotency_key::text'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE orders ALTER COLUMN idempotency_key TYPE UUID USING idempotency_key::uuid'
        );
    }
};
