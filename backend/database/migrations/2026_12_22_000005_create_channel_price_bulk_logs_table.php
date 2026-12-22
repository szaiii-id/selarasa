<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only audit trail of bulk copy & markup executions.
     *
     * One row per committed batch, keyed by the Idempotency-Key the client
     * sent, so a retried request can replay the original result instead of
     * writing prices twice.
     */
    public function up(): void
    {
        Schema::create('channel_price_bulk_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('source_ref', 50);
            $table->foreignId('target_sales_channel_id')->constrained('sales_channels')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_fingerprint', 64);
            $table->jsonb('parameters_json');
            $table->jsonb('summary_json');
            $table->text('reason');
            $table->foreignUuid('executed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        // SHA-256 hex digest of the canonical request payload.
        DB::statement(
            "ALTER TABLE channel_price_bulk_logs ADD CONSTRAINT channel_price_bulk_logs_fingerprint_check
             CHECK (request_fingerprint ~ '^[0-9a-f]{64}$')"
        );

        DB::statement(
            'ALTER TABLE channel_price_bulk_logs ADD CONSTRAINT channel_price_bulk_logs_reason_check
             CHECK (length(btrim(reason)) > 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_price_bulk_logs');
    }
};
