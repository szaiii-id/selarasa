<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only webhook ledger and mutable dispatch state (PRD-SR-PAY-003 §4.7).
     */
    public function up(): void
    {
        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 30);
            $table->string('provider_event_id', 191);
            $table->string('event_type', 64);
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->foreignId('payment_refund_id')->nullable()->constrained('payment_refunds')->restrictOnDelete();
            $table->string('merchant_order_id', 64)->nullable();
            $table->string('external_payment_id', 128)->nullable();
            $table->decimal('gross_amount', 18, 2)->nullable();
            $table->char('payload_sha256', 64);
            $table->jsonb('sanitized_payload');
            $table->timestampTz('received_at', 6);

            $table->unique(['provider', 'provider_event_id']);
            $table->index(['payment_intent_id', 'received_at']);
            $table->index(['payment_refund_id', 'received_at']);
        });

        DB::statement(
            "ALTER TABLE payment_events ADD CONSTRAINT payment_events_provider_check
             CHECK (provider IN ('sandbox', 'midtrans'))"
        );
        DB::statement(
            "ALTER TABLE payment_events ADD CONSTRAINT payment_events_type_check
             CHECK (event_type IN (
                'payment.pending', 'payment.capture_review', 'payment.captured',
                'payment.failed', 'payment.expired', 'payment.cancelled',
                'payment.chargeback', 'refund.succeeded', 'refund.failed', 'unknown'
             ))"
        );
        DB::statement(
            'ALTER TABLE payment_events ADD CONSTRAINT payment_events_gross_amount_check
             CHECK (gross_amount IS NULL OR gross_amount > 0)'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION payment_events_prevent_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'payment_events is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS payment_events_prevent_mutation ON payment_events;
            CREATE TRIGGER payment_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON payment_events
            FOR EACH ROW EXECUTE FUNCTION payment_events_prevent_mutation();
        SQL);

        Schema::create('payment_event_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_event_id')->unique()->constrained('payment_events')->restrictOnDelete();
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->foreignId('payment_refund_id')->nullable()->constrained('payment_refunds')->restrictOnDelete();
            $table->string('status', 24);
            $table->integer('attempts')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->text('last_error_message')->nullable();
            $table->timestampTz('next_retry_at', 6)->nullable();
            $table->timestampTz('processed_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['status', 'next_retry_at']);
            $table->index(['status', 'updated_at']);
        });

        DB::statement(
            "ALTER TABLE payment_event_dispatches ADD CONSTRAINT payment_event_dispatches_status_check
             CHECK (status IN ('pending', 'processing', 'processed', 'needs_attention', 'retry_scheduled', 'ignored'))"
        );
        DB::statement(
            'ALTER TABLE payment_event_dispatches ADD CONSTRAINT payment_event_dispatches_attempts_check
             CHECK (attempts >= 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_event_dispatches');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS payment_events_prevent_mutation ON payment_events;
            DROP FUNCTION IF EXISTS payment_events_prevent_mutation();
        SQL);

        Schema::dropIfExists('payment_events');
    }
};
