<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Concrete serialization rows for global payment aggregates
     * (PRD-SR-PAY-003 §4.1 / DL-PAY3-08).
     *
     * Row-level FOR UPDATE on a named scope_key is transaction-pooling safe
     * (PgBouncer pool_mode=transaction) and avoids session advisory locks.
     */
    public function up(): void
    {
        Schema::create('payment_global_locks', function (Blueprint $table) {
            $table->string('scope_key', 64)->primary();
            $table->string('description', 255)->nullable();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });

        DB::table('payment_global_locks')->insertOrIgnore([
            'scope_key' => 'mdr_rates_global',
            'description' => 'Serializes global payment_mdr_rates writes',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_global_locks');
    }
};
