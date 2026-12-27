<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mixed split (multi-tender) payment support (PRD-SR-PAY-002 §6.1).
     *
     * Existing immutable ledgers stay append-only: orders gain only the
     * explicit partially_paid transition fields, and order_payments may only
     * flip posted -> voided with its audit fields.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('paid_amount', 18, 2)->default(0);
            $table->decimal('remaining_amount', 18, 2)->default(0);
            $table->foreignId('open_bill_id')->nullable()->constrained('open_bills')->restrictOnDelete();
            $table->jsonb('stock_plan')->nullable();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->text('cancel_reason')->nullable();
            $table->index(['cashier_shift_id', 'status']);
            $table->index('open_bill_id');
        });

        DB::statement('UPDATE orders SET paid_amount = grand_total, remaining_amount = 0');
        DB::statement(
            'UPDATE orders SET open_bill_id = ob.id
             FROM open_bills ob
             WHERE ob.settled_order_id = orders.id'
        );

        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_status_check
             CHECK (status IN ('completed','partially_paid','cancelled','voided'))"
        );
        DB::statement(
            'ALTER TABLE orders ADD CONSTRAINT orders_paid_amount_check CHECK (paid_amount >= 0)'
        );
        DB::statement(
            'ALTER TABLE orders ADD CONSTRAINT orders_remaining_amount_check CHECK (remaining_amount >= 0)'
        );

        Schema::table('order_payments', function (Blueprint $table) {
            $table->decimal('applied_amount', 18, 2)->default(0);
            $table->decimal('tendered_amount', 18, 2)->nullable();
            $table->string('status', 16)->default('posted');
            $table->foreignUuid('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('voided_at', 6)->nullable();
            $table->text('void_reason')->nullable();
            $table->string('void_reference', 100)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->char('request_fingerprint', 64)->nullable();
            $table->index(['order_id', 'status']);
        });

        DB::statement('UPDATE order_payments SET applied_amount = amount');
        DB::statement(
            'UPDATE order_payments
             SET tendered_amount = CASE
                WHEN payment_method = \'cash\' AND cash_received IS NOT NULL THEN cash_received
                ELSE amount
             END'
        );

        DB::statement(
            'ALTER TABLE order_payments ADD CONSTRAINT order_payments_applied_amount_check
             CHECK (applied_amount >= 0)'
        );
        DB::statement(
            'ALTER TABLE order_payments ADD CONSTRAINT order_payments_tendered_amount_check
             CHECK (tendered_amount IS NULL OR tendered_amount >= 0)'
        );
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_lifecycle_status_check
             CHECK (status IN ('posted', 'voided'))"
        );
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_void_consistency_check
             CHECK (
                status = 'posted'
                OR (voided_at IS NOT NULL AND voided_by IS NOT NULL AND void_reason IS NOT NULL)
             )"
        );

        // Order payment rows are append-only except for the posted -> voided
        // transition of an unpaid (partially_paid) payment session.
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS order_payments_prevent_mutation ON order_payments;

            CREATE OR REPLACE FUNCTION prevent_order_payment_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'order_payments is append-only: DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status = 'voided' THEN
                    RAISE EXCEPTION 'voided order_payments rows are immutable'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NEW.status <> 'voided' THEN
                    RAISE EXCEPTION 'order_payments rows are immutable except the posted -> voided transition'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'voided_by' - 'voided_at' - 'void_reason' - 'void_reference')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'status' - 'voided_by' - 'voided_at' - 'void_reason' - 'void_reference') THEN
                    RAISE EXCEPTION 'order_payments identity and amount columns are immutable'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER order_payments_prevent_mutation
            BEFORE UPDATE OR DELETE ON order_payments
            FOR EACH ROW EXECUTE FUNCTION prevent_order_payment_mutation();
        SQL);

        // Orders allow completed -> voided and the explicit partially_paid
        // lifecycle, while keeping every financial snapshot immutable.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_order_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'orders are immutable (audit trail): DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status = 'completed' THEN
                    IF NEW.status NOT IN ('completed', 'voided') THEN
                        RAISE EXCEPTION 'orders only allow the completed -> voided transition'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF (to_jsonb(NEW) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at'
                            - 'inventory_deduction_status' - 'sync_review_status')
                       IS DISTINCT FROM
                       (to_jsonb(OLD) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at'
                            - 'inventory_deduction_status' - 'sync_review_status') THEN
                        RAISE EXCEPTION 'orders are immutable: only the void fields may change'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF NEW.inventory_deduction_status IS DISTINCT FROM OLD.inventory_deduction_status
                       AND NOT (OLD.inventory_deduction_status = 'deferred'
                                AND NEW.inventory_deduction_status = 'posted') THEN
                        RAISE EXCEPTION 'orders inventory_deduction_status only allows deferred -> posted'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    RETURN NEW;
                END IF;

                IF OLD.status = 'partially_paid' THEN
                    IF NEW.status NOT IN ('partially_paid', 'completed', 'cancelled') THEN
                        RAISE EXCEPTION 'partially_paid orders may only transition to partially_paid, completed or cancelled'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF (to_jsonb(NEW) - 'status' - 'paid_amount' - 'remaining_amount'
                            - 'completed_at' - 'cancelled_at' - 'cancel_reason' - 'version' - 'updated_at')
                       IS DISTINCT FROM
                       (to_jsonb(OLD) - 'status' - 'paid_amount' - 'remaining_amount'
                            - 'completed_at' - 'cancelled_at' - 'cancel_reason' - 'version' - 'updated_at') THEN
                        RAISE EXCEPTION 'partially_paid orders keep their item and financial snapshot immutable'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'orders are immutable after their terminal status'
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS orders_prevent_mutation ON orders;
            CREATE TRIGGER orders_prevent_mutation
            BEFORE UPDATE OR DELETE ON orders
            FOR EACH ROW EXECUTE FUNCTION prevent_order_mutation();
        SQL);

        Schema::create('order_payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('event_type', 40);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('reason', 255)->nullable();
            $table->jsonb('payload')->default('{}');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index(['order_id', 'created_at']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_order_payment_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'order_payment_events is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS order_payment_events_prevent_mutation ON order_payment_events;
            CREATE TRIGGER order_payment_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON order_payment_events
            FOR EACH ROW EXECUTE FUNCTION prevent_order_payment_event_mutation();
        SQL);

        Schema::table('payment_intents', function (Blueprint $table) {
            $table->foreignId('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->index(['order_id', 'status']);
        });

        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_source_type_check');
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_source_type_check
             CHECK (source_type IN ('direct_checkout', 'open_bill', 'order_payment'))"
        );
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_source_fields_check');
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
                OR
                (source_type = 'order_payment'
                    AND order_id IS NOT NULL
                    AND open_bill_id IS NULL
                    AND open_bill_version IS NULL
                    AND open_bill_fingerprint IS NULL)
             )"
        );

        DB::statement(
            "CREATE UNIQUE INDEX payment_intents_order_pending_unique
             ON payment_intents (order_id)
             WHERE status = 'pending' AND order_id IS NOT NULL"
        );

        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->foreignId('order_payment_id')->nullable()->constrained('order_payments')->restrictOnDelete();
            $table->index('order_payment_id');
        });

        DB::statement('ALTER TABLE payment_refunds ALTER COLUMN payment_intent_id DROP NOT NULL');
        DB::statement('ALTER TABLE payment_refunds DROP CONSTRAINT IF EXISTS payment_refunds_provider_check');
        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_provider_check
             CHECK (provider IN ('sandbox', 'midtrans', 'manual'))"
        );
        DB::statement(
            'UPDATE payment_refunds r
             SET order_payment_id = op.id
             FROM order_payments op
             WHERE op.payment_intent_id = r.payment_intent_id
               AND r.order_payment_id IS NULL'
        );

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->restrictOnDelete();
            $table->index('order_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['order_item_id']);
            $table->dropConstrainedForeignId('order_item_id');
        });

        Schema::table('payment_refunds', function (Blueprint $table) {
            $table->dropIndex(['order_payment_id']);
            $table->dropConstrainedForeignId('order_payment_id');
        });

        DB::statement(
            "ALTER TABLE payment_refunds ADD CONSTRAINT payment_refunds_provider_check
             CHECK (provider IN ('sandbox', 'midtrans'))"
        );
        DB::statement('ALTER TABLE payment_refunds ALTER COLUMN payment_intent_id SET NOT NULL');

        DB::statement('DROP INDEX IF EXISTS payment_intents_order_pending_unique');
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_source_fields_check');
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
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_source_type_check');
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_source_type_check
             CHECK (source_type IN ('direct_checkout', 'open_bill'))"
        );

        Schema::table('payment_intents', function (Blueprint $table) {
            $table->dropIndex(['order_id', 'status']);
            $table->dropConstrainedForeignId('order_id');
        });

        DB::unprepared(
            'DROP TRIGGER IF EXISTS order_payment_events_prevent_mutation ON order_payment_events;
             DROP FUNCTION IF EXISTS prevent_order_payment_event_mutation();'
        );
        Schema::dropIfExists('order_payment_events');

        // Restore the original order/payment mutation guards.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_order_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'orders are immutable (audit trail): DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status <> 'completed' OR NEW.status NOT IN ('completed', 'voided') THEN
                    RAISE EXCEPTION 'orders only allow the completed -> voided transition'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at'
                        - 'inventory_deduction_status' - 'sync_review_status')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at'
                        - 'inventory_deduction_status' - 'sync_review_status') THEN
                    RAISE EXCEPTION 'orders are immutable: only the void and offline review fields may change'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NEW.inventory_deduction_status IS DISTINCT FROM OLD.inventory_deduction_status
                   AND NOT (OLD.inventory_deduction_status = 'deferred'
                            AND NEW.inventory_deduction_status = 'posted') THEN
                    RAISE EXCEPTION 'orders inventory_deduction_status only allows deferred -> posted'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS order_payments_prevent_mutation ON order_payments;
            CREATE TRIGGER order_payments_prevent_mutation
            BEFORE UPDATE OR DELETE ON order_payments
            FOR EACH ROW EXECUTE FUNCTION prevent_order_child_mutation();
        SQL);

        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_lifecycle_status_check');
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropIndex(['order_id', 'status']);
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn([
                'applied_amount', 'tendered_amount', 'status', 'voided_at',
                'void_reason', 'void_reference', 'idempotency_key', 'request_fingerprint',
            ]);
        });

        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_remaining_amount_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_paid_amount_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('completed','voided'))"
        );

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['cashier_shift_id', 'status']);
            $table->dropIndex(['open_bill_id']);
            $table->dropConstrainedForeignId('open_bill_id');
            $table->dropColumn(['paid_amount', 'remaining_amount', 'stock_plan', 'cancelled_at', 'cancel_reason']);
        });
    }
};
