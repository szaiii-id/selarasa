<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payment intents: pay first, settle later (PRD-SR-PAY-003 §4.2).
     *
     * `settled_order_id` is the one canonical link to the immutable order
     * created on settlement; there is intentionally no orders.payment_intent_id.
     */
    public function up(): void
    {
        Schema::create('payment_intents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('cashier_shift_id')->constrained('cashier_shifts')->restrictOnDelete();
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();

            $table->string('source_type', 20);
            $table->foreignId('open_bill_id')->nullable()->constrained('open_bills')->restrictOnDelete();
            $table->integer('open_bill_version')->nullable();
            $table->foreignId('settled_order_id')->nullable()->unique()->constrained('orders')->restrictOnDelete();

            $table->string('provider', 30);
            $table->string('credential_profile_key', 64);
            $table->string('payment_method', 30)->default('qris');
            $table->string('merchant_order_id', 64)->unique();
            $table->string('external_payment_id', 128)->nullable()->unique();
            $table->text('qr_string')->nullable();
            $table->text('qr_image_url')->nullable();

            $table->decimal('amount', 18, 2);
            $table->decimal('captured_amount', 18, 2)->nullable();
            $table->smallInteger('snapshot_version')->default(1);
            $table->jsonb('pricing_snapshot');
            $table->jsonb('cart_snapshot')->nullable();
            $table->char('open_bill_fingerprint', 64)->nullable();

            $table->foreignId('mdr_rate_id')->nullable()->constrained('payment_mdr_rates')->restrictOnDelete();
            $table->decimal('estimated_mdr_amount', 18, 2)->nullable();
            $table->decimal('actual_mdr_amount', 18, 2)->nullable();

            $table->uuid('idempotency_key')->unique();
            $table->char('request_fingerprint', 64);

            $table->string('status', 30)->default('pending');
            $table->string('unsettled_reason', 64)->nullable();
            $table->text('unsettled_detail')->nullable();
            $table->timestampTz('unsettled_resolved_at', 6)->nullable();
            $table->foreignUuid('unsettled_resolved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('unsettled_resolution_note')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->boolean('settled_after_shift_close')->default(false);
            $table->integer('version')->default(0);

            $table->timestampTz('expires_at', 6);
            $table->timestampTz('provider_expires_at', 6)->nullable();
            $table->timestampTz('captured_at', 6)->nullable();
            $table->timestampTz('settled_at', 6)->nullable();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->foreignUuid('cancelled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('last_polled_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['open_bill_id', 'status']);
            $table->index(['cashier_shift_id', 'source_type', 'status']);
            $table->index(['outlet_id', 'status', 'expires_at']);
            $table->index(['status', 'settled_order_id', 'captured_at']);
            $table->index(['outlet_id', 'created_at', 'id']);
            $table->index(['provider', 'merchant_order_id']);
        });

        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_source_type_check
             CHECK (source_type IN ('direct_checkout', 'open_bill'))"
        );
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_source_fields_check
             CHECK (
                (source_type = 'open_bill'
                    AND open_bill_id IS NOT NULL
                    AND open_bill_version IS NOT NULL
                    AND open_bill_fingerprint IS NOT NULL)
                OR
                (source_type = 'direct_checkout'
                    AND open_bill_id IS NULL
                    AND open_bill_version IS NULL
                    AND open_bill_fingerprint IS NULL
                    AND cart_snapshot IS NOT NULL)
             )"
        );
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_provider_check
             CHECK (provider IN ('sandbox', 'midtrans'))"
        );
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_method_check
             CHECK (payment_method IN ('qris'))"
        );
        DB::statement(
            'ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_amount_check
             CHECK (amount > 0)'
        );
        DB::statement(
            'ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_captured_amount_check
             CHECK (captured_amount IS NULL OR captured_amount > 0)'
        );
        DB::statement(
            'ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_estimated_mdr_check
             CHECK (estimated_mdr_amount IS NULL OR estimated_mdr_amount >= 0)'
        );
        DB::statement(
            'ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_actual_mdr_check
             CHECK (actual_mdr_amount IS NULL OR actual_mdr_amount >= 0)'
        );
        DB::statement(
            'ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_snapshot_version_check
             CHECK (snapshot_version >= 1)'
        );
        DB::statement(
            'ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_version_check
             CHECK (version >= 0)'
        );
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_status_check
             CHECK (status IN ('pending', 'captured', 'settled', 'captured_unsettled', 'failed', 'expired', 'cancelled'))"
        );
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_capture_fields_check
             CHECK (
                status NOT IN ('captured', 'settled', 'captured_unsettled')
                OR (captured_amount IS NOT NULL AND captured_at IS NOT NULL)
             )"
        );
        DB::statement(
            "CREATE UNIQUE INDEX payment_intents_pending_open_bill_unique
             ON payment_intents (open_bill_id)
             WHERE status = 'pending' AND open_bill_id IS NOT NULL"
        );
        DB::statement(
            "CREATE UNIQUE INDEX payment_intents_pending_direct_shift_unique
             ON payment_intents (cashier_shift_id)
             WHERE status = 'pending' AND source_type = 'direct_checkout'"
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_payment_intent_immutable_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'payment_intents is append-only: DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'captured_amount' - 'captured_at' - 'external_payment_id'
                        - 'settled_order_id' - 'unsettled_reason' - 'unsettled_detail'
                        - 'unsettled_resolved_at' - 'unsettled_resolved_by_user_id'
                        - 'unsettled_resolution_note' - 'failure_reason'
                        - 'settled_after_shift_close' - 'version' - 'status'
                        - 'qr_string' - 'qr_image_url' - 'provider_expires_at'
                        - 'mdr_rate_id' - 'estimated_mdr_amount' - 'actual_mdr_amount'
                        - 'settled_at' - 'cancelled_at' - 'cancelled_by_user_id'
                        - 'last_polled_at' - 'updated_at')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'captured_amount' - 'captured_at' - 'external_payment_id'
                        - 'settled_order_id' - 'unsettled_reason' - 'unsettled_detail'
                        - 'unsettled_resolved_at' - 'unsettled_resolved_by_user_id'
                        - 'unsettled_resolution_note' - 'failure_reason'
                        - 'settled_after_shift_close' - 'version' - 'status'
                        - 'qr_string' - 'qr_image_url' - 'provider_expires_at'
                        - 'mdr_rate_id' - 'estimated_mdr_amount' - 'actual_mdr_amount'
                        - 'settled_at' - 'cancelled_at' - 'cancelled_by_user_id'
                        - 'last_polled_at' - 'updated_at') THEN
                    RAISE EXCEPTION 'payment_intents identity/snapshot columns are immutable'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.captured_amount IS NOT NULL AND NEW.captured_amount IS DISTINCT FROM OLD.captured_amount THEN
                    RAISE EXCEPTION 'payment_intents.captured_amount may only be written once'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.captured_at IS NOT NULL AND NEW.captured_at IS DISTINCT FROM OLD.captured_at THEN
                    RAISE EXCEPTION 'payment_intents.captured_at may only be written once'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.external_payment_id IS NOT NULL AND NEW.external_payment_id IS DISTINCT FROM OLD.external_payment_id THEN
                    RAISE EXCEPTION 'payment_intents.external_payment_id may only be written once'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.settled_order_id IS NOT NULL AND NEW.settled_order_id IS DISTINCT FROM OLD.settled_order_id THEN
                    RAISE EXCEPTION 'payment_intents.settled_order_id may only be written once'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS payment_intents_prevent_mutation ON payment_intents;
            CREATE TRIGGER payment_intents_prevent_mutation
            BEFORE UPDATE OR DELETE ON payment_intents
            FOR EACH ROW EXECUTE FUNCTION prevent_payment_intent_immutable_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS payment_intents_prevent_mutation ON payment_intents;
            DROP FUNCTION IF EXISTS prevent_payment_intent_immutable_mutation();
        SQL);

        Schema::dropIfExists('payment_intents');
    }
};
