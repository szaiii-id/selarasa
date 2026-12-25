<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only refund ledger and per-item breakdown (PRD-SR-PAY-003 §4.6).
     */
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('payment_intent_id')->constrained('payment_intents')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->string('provider', 30);

            $table->string('refund_type', 16);
            $table->decimal('amount', 18, 2);
            $table->string('reason', 255);
            $table->string('status', 30)->default('requested');
            $table->string('resolution_mode', 16)->nullable();

            $table->string('refund_key', 128)->unique();
            $table->string('provider_refund_id', 128)->nullable()->unique();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_fingerprint', 64);

            $table->foreignUuid('requested_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('manual_reference', 128)->nullable();
            $table->timestampTz('manual_settled_at', 6)->nullable();
            $table->foreignUuid('manual_settled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('manual_note', 255)->nullable();

            $table->string('failure_code', 64)->nullable();
            $table->text('failure_message')->nullable();
            $table->integer('sync_attempts')->default(0);
            $table->timestampTz('last_synced_at', 6)->nullable();
            $table->timestampTz('succeeded_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['status', 'updated_at']);
            $table->index(['status', 'last_synced_at']);
            $table->index(['payment_intent_id', 'status']);
            $table->index('order_id');
        });

        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_provider_check
             CHECK (provider IN ('sandbox', 'midtrans'))"
        );
        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_type_check
             CHECK (refund_type IN ('full', 'partial'))"
        );
        DB::statement(
            'ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_amount_check
             CHECK (amount > 0)'
        );
        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_status_check
             CHECK (status IN ('requested', 'processing', 'succeeded', 'failed', 'manual_refund_required'))"
        );
        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_resolution_mode_check
             CHECK (resolution_mode IS NULL OR resolution_mode IN ('api', 'manual'))"
        );
        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_resolution_state_check
             CHECK (
                (status <> 'succeeded' AND resolution_mode IS NULL)
                OR (status = 'succeeded' AND resolution_mode IS NOT NULL AND resolution_mode IN ('api', 'manual'))
             )"
        );
        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_manual_resolution_check
             CHECK (
                resolution_mode IS DISTINCT FROM 'manual'
                OR (manual_reference IS NOT NULL AND manual_settled_at IS NOT NULL AND manual_settled_by_user_id IS NOT NULL)
             )"
        );
        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_api_resolution_check
             CHECK (resolution_mode IS DISTINCT FROM 'api' OR succeeded_at IS NOT NULL)"
        );
        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_partial_requires_order_check
             CHECK (refund_type <> 'partial' OR order_id IS NOT NULL)"
        );
        DB::statement(
            'ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_sync_attempts_check
             CHECK (sync_attempts >= 0)'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION payment_refunds_prevent_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'payment_refunds is append-only: DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status IN ('succeeded', 'failed') THEN
                    RAISE EXCEPTION 'payment_refunds terminal rows cannot be updated again'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'resolution_mode' - 'provider_refund_id'
                        - 'approved_by_user_id' - 'manual_reference' - 'manual_settled_at'
                        - 'manual_settled_by_user_id' - 'manual_note' - 'failure_code'
                        - 'failure_message' - 'sync_attempts' - 'last_synced_at'
                        - 'succeeded_at' - 'updated_at')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'status' - 'resolution_mode' - 'provider_refund_id'
                        - 'approved_by_user_id' - 'manual_reference' - 'manual_settled_at'
                        - 'manual_settled_by_user_id' - 'manual_note' - 'failure_code'
                        - 'failure_message' - 'sync_attempts' - 'last_synced_at'
                        - 'succeeded_at' - 'updated_at') THEN
                    RAISE EXCEPTION 'payment_refunds identity, amount, reason and idempotency columns are immutable'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS payment_refunds_prevent_mutation ON payment_refunds;
            CREATE TRIGGER payment_refunds_prevent_mutation
            BEFORE UPDATE OR DELETE ON payment_refunds
            FOR EACH ROW EXECUTE FUNCTION payment_refunds_prevent_mutation();
        SQL);

        Schema::create('payment_refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_refund_id')->constrained('payment_refunds')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->integer('quantity');
            $table->decimal('amount', 18, 2);
            $table->timestampsTz(6);

            $table->index('payment_refund_id');
            $table->index('order_item_id');
        });

        DB::statement(
            'ALTER TABLE payment_refund_items ADD CONSTRAINT payment_refund_items_quantity_check
             CHECK (quantity > 0)'
        );
        DB::statement(
            'ALTER TABLE payment_refund_items ADD CONSTRAINT payment_refund_items_amount_check
             CHECK (amount > 0)'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION payment_refund_items_prevent_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'payment_refund_items is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS payment_refund_items_prevent_mutation ON payment_refund_items;
            CREATE TRIGGER payment_refund_items_prevent_mutation
            BEFORE UPDATE OR DELETE ON payment_refund_items
            FOR EACH ROW EXECUTE FUNCTION payment_refund_items_prevent_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS payment_refund_items_prevent_mutation ON payment_refund_items;
            DROP FUNCTION IF EXISTS payment_refund_items_prevent_mutation();
            DROP TRIGGER IF EXISTS payment_refunds_prevent_mutation ON payment_refunds;
            DROP FUNCTION IF EXISTS payment_refunds_prevent_mutation();
        SQL);

        Schema::dropIfExists('payment_refund_items');
        Schema::dropIfExists('payment_refunds');
    }
};
