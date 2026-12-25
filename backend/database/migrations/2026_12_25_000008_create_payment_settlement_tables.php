<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Provider settlement CSV batches and matched lines (PRD-SR-PAY-003 §4.8).
     */
    public function up(): void
    {
        Schema::create('payment_settlement_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->nullable()->constrained('outlets')->restrictOnDelete();
            $table->string('provider', 30);
            $table->date('settlement_date');
            $table->string('source_filename', 255);
            $table->char('file_sha256', 64)->unique();
            $table->decimal('provider_gross_total', 18, 2);
            $table->decimal('provider_mdr_total', 18, 2);
            $table->decimal('provider_net_total', 18, 2);
            $table->integer('matched_count')->default(0);
            $table->integer('mismatch_count')->default(0);
            $table->foreignUuid('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampsTz(6);
        });

        DB::statement(
            "ALTER TABLE payment_settlement_batches ADD CONSTRAINT payment_settlement_batches_provider_check
             CHECK (provider IN ('sandbox', 'midtrans'))"
        );
        DB::statement(
            'ALTER TABLE payment_settlement_batches ADD CONSTRAINT payment_settlement_batches_matched_check
             CHECK (matched_count >= 0)'
        );
        DB::statement(
            'ALTER TABLE payment_settlement_batches ADD CONSTRAINT payment_settlement_batches_mismatch_check
             CHECK (mismatch_count >= 0)'
        );

        Schema::create('payment_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('payment_settlement_batches')->restrictOnDelete();
            $table->string('merchant_order_id', 64);
            $table->string('external_payment_id', 128)->nullable();
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->decimal('provider_gross_amount', 18, 2);
            $table->decimal('provider_mdr_amount', 18, 2);
            $table->decimal('provider_net_amount', 18, 2);
            $table->timestampTz('provider_settled_at', 6)->nullable();
            $table->string('match_status', 32);
            $table->timestampTz('resolved_at', 6)->nullable();
            $table->foreignUuid('resolved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('resolution_note')->nullable();
            $table->timestampsTz(6);

            $table->index('batch_id');
            $table->index('merchant_order_id');
            $table->index('payment_intent_id');
        });

        DB::statement(
            "ALTER TABLE payment_settlement_lines ADD CONSTRAINT payment_settlement_lines_match_status_check
             CHECK (match_status IN ('matched', 'amount_mismatch', 'mdr_mismatch', 'missing_in_pos', 'missing_in_provider'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_settlement_lines');
        Schema::dropIfExists('payment_settlement_batches');
    }
};
