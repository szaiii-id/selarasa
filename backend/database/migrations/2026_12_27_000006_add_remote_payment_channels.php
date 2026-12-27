<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Remote multi-channel payment gateway support (PRD-SR-PAY-003 v1.1).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('is_remote_order')->default(false);
            $table->boolean('suppress_kds')->default(false);
            $table->timestampTz('kds_released_at', 6)->nullable();
        });

        DB::statement('ALTER TABLE orders ALTER COLUMN status TYPE varchar(30)');
        DB::statement('ALTER TABLE orders ALTER COLUMN cashier_shift_id DROP NOT NULL');
        DB::statement('ALTER TABLE orders ALTER COLUMN completed_at DROP NOT NULL');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_status_check
             CHECK (status IN ('completed','partially_paid','cancelled','voided','awaiting_remote_payment'))"
        );
        DB::statement(
            'ALTER TABLE orders ADD CONSTRAINT orders_remote_shift_check
             CHECK (
                (is_remote_order = true AND cashier_shift_id IS NULL)
                OR (is_remote_order = false AND cashier_shift_id IS NOT NULL)
             )'
        );
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_completed_at_check
             CHECK (status <> 'completed' OR completed_at IS NOT NULL)"
        );
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_awaiting_completed_at_check
             CHECK (status <> 'awaiting_remote_payment' OR completed_at IS NULL)"
        );

        Schema::create('payment_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('status', 25)->default('active');
            $table->decimal('amount', 18, 2);
            $table->jsonb('allowed_channels')->default('[]');
            $table->string('customer_label', 120)->nullable();
            $table->string('fulfillment_mode', 25)->default('preorder');
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('paid_at', 6)->nullable();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz(6);

            $table->index(['outlet_id', 'status', 'expires_at']);
            $table->index('order_id');
            $table->index('expires_at');
        });

        DB::statement(
            "ALTER TABLE payment_links ADD CONSTRAINT payment_links_status_check
             CHECK (status IN ('active','paid','expired','cancelled'))"
        );
        DB::statement(
            'ALTER TABLE payment_links ADD CONSTRAINT payment_links_amount_check CHECK (amount > 0)'
        );
        DB::statement(
            "ALTER TABLE payment_links ADD CONSTRAINT payment_links_fulfillment_check
             CHECK (fulfillment_mode IN ('immediate','preorder'))"
        );
        DB::statement(
            "CREATE UNIQUE INDEX payment_links_active_order_unique
             ON payment_links (order_id) WHERE status = 'active'"
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_payment_link_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'payment_links forbids DELETE' USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status <> 'active' THEN
                    RAISE EXCEPTION 'payment_links terminal rows are immutable' USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NEW.status NOT IN ('paid', 'expired', 'cancelled') THEN
                    RAISE EXCEPTION 'payment_links only allow active -> paid|expired|cancelled' USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'paid_at' - 'cancelled_at' - 'cancel_reason' - 'cancelled_by' - 'updated_at')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'status' - 'paid_at' - 'cancelled_at' - 'cancel_reason' - 'cancelled_by' - 'updated_at') THEN
                    RAISE EXCEPTION 'payment_links identity and amount columns are immutable' USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS payment_links_prevent_mutation ON payment_links;
            CREATE TRIGGER payment_links_prevent_mutation
            BEFORE UPDATE OR DELETE ON payment_links
            FOR EACH ROW EXECUTE FUNCTION prevent_payment_link_mutation();
        SQL);

        Schema::table('payment_intents', function (Blueprint $table) {
            $table->foreignId('payment_link_id')->nullable()->constrained('payment_links')->restrictOnDelete();
            $table->boolean('is_shift_bound')->default(true);
            $table->string('channel_provider', 30)->nullable();
            $table->string('fraud_status', 20)->nullable();
            $table->string('dispute_status', 25)->default('none');
            $table->jsonb('instruction_payload')->nullable();
            $table->string('masked_card', 32)->nullable();
            $table->string('card_type', 20)->nullable();
            $table->string('card_bank', 40)->nullable();
            $table->string('approval_code', 40)->nullable();
            $table->index(['payment_link_id', 'status']);
            $table->index(['outlet_id', 'dispute_status']);
            $table->index(['status', 'is_shift_bound', 'expires_at']);
        });

        DB::statement('ALTER TABLE payment_intents ALTER COLUMN cashier_shift_id DROP NOT NULL');

        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_source_type_check');
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_source_type_check
             CHECK (source_type IN ('direct_checkout','open_bill','order_payment','payment_link'))"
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
                OR
                (source_type = 'payment_link'
                    AND payment_link_id IS NOT NULL
                    AND order_id IS NOT NULL
                    AND open_bill_id IS NULL
                    AND open_bill_version IS NULL
                    AND open_bill_fingerprint IS NULL
                    AND cashier_shift_id IS NULL
                    AND is_shift_bound = false)
             )"
        );
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_method_check');
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_method_check
             CHECK (payment_method IN ('qris','va','ewallet','card_3ds'))"
        );
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_status_check');
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_status_check
             CHECK (status IN ('pending','pending_review','captured','settled','captured_unsettled','failed','expired','cancelled'))"
        );
        DB::statement(
            'ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_shift_binding_check
             CHECK ((is_shift_bound = true AND cashier_shift_id IS NOT NULL)
                OR (is_shift_bound = false AND cashier_shift_id IS NULL))'
        );
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_fraud_status_check
             CHECK (fraud_status IS NULL OR fraud_status IN ('accept','challenge','deny'))"
        );
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_dispute_status_check
             CHECK (dispute_status IN ('none','open','won','lost'))"
        );
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_pending_review_capture_check
             CHECK (status <> 'pending_review' OR (captured_amount IS NULL AND captured_at IS NULL))"
        );

        DB::statement('DROP INDEX IF EXISTS payment_intents_order_pending_unique');
        DB::statement(
            "CREATE UNIQUE INDEX payment_intents_order_pending_unique
             ON payment_intents (order_id)
             WHERE status IN ('pending','pending_review') AND order_id IS NOT NULL"
        );
        DB::statement(
            "CREATE UNIQUE INDEX payment_intents_link_active_unique
             ON payment_intents (payment_link_id)
             WHERE status IN ('pending','pending_review') AND payment_link_id IS NOT NULL"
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
                        - 'last_polled_at' - 'updated_at' - 'fraud_status' - 'dispute_status'
                        - 'instruction_payload' - 'masked_card' - 'card_type'
                        - 'card_bank' - 'approval_code')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'captured_amount' - 'captured_at' - 'external_payment_id'
                        - 'settled_order_id' - 'unsettled_reason' - 'unsettled_detail'
                        - 'unsettled_resolved_at' - 'unsettled_resolved_by_user_id'
                        - 'unsettled_resolution_note' - 'failure_reason'
                        - 'settled_after_shift_close' - 'version' - 'status'
                        - 'qr_string' - 'qr_image_url' - 'provider_expires_at'
                        - 'mdr_rate_id' - 'estimated_mdr_amount' - 'actual_mdr_amount'
                        - 'settled_at' - 'cancelled_at' - 'cancelled_by_user_id'
                        - 'last_polled_at' - 'updated_at' - 'fraud_status' - 'dispute_status'
                        - 'instruction_payload' - 'masked_card' - 'card_type'
                        - 'card_bank' - 'approval_code') THEN
                    RAISE EXCEPTION 'payment_intents identity/snapshot columns are immutable'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF NOT (
                        (OLD.status = 'pending' AND NEW.status IN ('pending','pending_review','captured','settled','captured_unsettled','failed','expired','cancelled'))
                        OR (OLD.status = 'pending_review' AND NEW.status IN ('pending_review','captured','captured_unsettled','failed','expired','cancelled'))
                        OR (OLD.status = 'captured' AND NEW.status IN ('captured','settled','captured_unsettled'))
                        OR (OLD.status = 'captured_unsettled' AND NEW.status = 'captured_unsettled')
                        OR (OLD.status = 'settled' AND NEW.status = 'settled')
                        OR (OLD.status IN ('failed','expired','cancelled') AND NEW.status IN (OLD.status,'captured_unsettled'))
                    ) THEN
                        RAISE EXCEPTION 'payment_intents status transition is not allowed'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF (OLD.status = 'pending_review' OR NEW.status = 'pending_review')
                   AND NEW.status = 'pending_review'
                   AND (NEW.captured_amount IS NOT NULL OR NEW.captured_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'payment_intents capture fields must stay NULL while pending_review'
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

                IF OLD.instruction_payload IS NOT NULL AND NEW.instruction_payload IS DISTINCT FROM OLD.instruction_payload THEN
                    RAISE EXCEPTION 'payment_intents.instruction_payload may only be written once'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (OLD.masked_card IS NOT NULL AND NEW.masked_card IS DISTINCT FROM OLD.masked_card)
                   OR (OLD.card_type IS NOT NULL AND NEW.card_type IS DISTINCT FROM OLD.card_type)
                   OR (OLD.card_bank IS NOT NULL AND NEW.card_bank IS DISTINCT FROM OLD.card_bank)
                   OR (OLD.approval_code IS NOT NULL AND NEW.approval_code IS DISTINCT FROM OLD.approval_code) THEN
                    RAISE EXCEPTION 'payment_intents card metadata may only be written once'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.fraud_status IS DISTINCT FROM NEW.fraud_status THEN
                    IF NOT (
                        (OLD.fraud_status IS NULL AND NEW.fraud_status IN ('accept','challenge','deny'))
                        OR (OLD.fraud_status = 'challenge' AND NEW.fraud_status IN ('accept','deny'))
                    ) THEN
                        RAISE EXCEPTION 'payment_intents.fraud_status transition is not allowed'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF OLD.dispute_status IS DISTINCT FROM NEW.dispute_status THEN
                    IF NOT (
                        (OLD.dispute_status = 'none' AND NEW.dispute_status = 'open')
                        OR (OLD.dispute_status = 'open' AND NEW.dispute_status IN ('won','lost'))
                    ) THEN
                        RAISE EXCEPTION 'payment_intents.dispute_status transition is not allowed'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF NEW.dispute_status = 'open'
                       AND OLD.status NOT IN ('captured','settled','captured_unsettled') THEN
                        RAISE EXCEPTION 'payment_intents.dispute_status requires a captured or settled intent'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF OLD.status = 'pending_review'
                   AND NEW.status NOT IN ('pending_review','captured','captured_unsettled','failed','cancelled','expired') THEN
                    RAISE EXCEPTION 'payment_intents pending_review transition is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (OLD.status = 'pending' AND NEW.status = 'pending_review')
                   OR (OLD.status = 'pending_review' AND NEW.status = 'pending_review') THEN
                    IF NEW.captured_amount IS NOT NULL OR NEW.captured_at IS NOT NULL THEN
                        RAISE EXCEPTION 'payment_intents capture fields must stay NULL while pending_review'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);

        Schema::create('payment_channel_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->foreignId('payment_link_id')->nullable()->constrained('payment_links')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->string('event_type', 40);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->jsonb('payload')->default('{}');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index(['outlet_id', 'event_type', 'created_at']);
            $table->index('payment_intent_id');
            $table->index('payment_link_id');
            $table->index('order_id');
        });

        DB::statement(
            "ALTER TABLE payment_channel_events ADD CONSTRAINT payment_channel_events_type_check
             CHECK (event_type IN ('link_created','link_reissued','link_cancelled','link_expired','link_paid',
                'channel_selected','payment_pending_review','fds_challenge','fds_accepted','fds_denied',
                'chargeback_received','chargeback_won','chargeback_lost','dispute_opened','dispute_won','dispute_lost',
                'late_settlement_captured','manual_refund_routed','refund_routed',
                'stock_deferred','stock_deduction_posted','dispute_acknowledged','kds_released'))"
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_payment_channel_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'payment_channel_events is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS payment_channel_events_prevent_mutation ON payment_channel_events;
            CREATE TRIGGER payment_channel_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON payment_channel_events
            FOR EACH ROW EXECUTE FUNCTION prevent_payment_channel_event_mutation();
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_order_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'orders are immutable (audit trail): DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status = 'awaiting_remote_payment' THEN
                    IF NEW.status NOT IN ('awaiting_remote_payment','completed','cancelled') THEN
                        RAISE EXCEPTION 'awaiting_remote_payment orders may only stay awaiting, complete or cancel'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF NEW.status = 'awaiting_remote_payment' THEN
                        IF (to_jsonb(NEW) - 'updated_at' - 'version' - 'stock_plan')
                           IS DISTINCT FROM
                           (to_jsonb(OLD) - 'updated_at' - 'version' - 'stock_plan') THEN
                            RAISE EXCEPTION 'awaiting_remote_payment orders keep their financial snapshot immutable'
                                USING ERRCODE = 'integrity_constraint_violation';
                        END IF;
                    ELSIF NEW.status = 'completed' THEN
                        IF (to_jsonb(NEW) - 'status' - 'completed_at' - 'paid_amount' - 'remaining_amount'
                                - 'inventory_deduction_status' - 'sync_review_status' - 'version' - 'updated_at')
                           IS DISTINCT FROM
                           (to_jsonb(OLD) - 'status' - 'completed_at' - 'paid_amount' - 'remaining_amount'
                                - 'inventory_deduction_status' - 'sync_review_status' - 'version' - 'updated_at') THEN
                            RAISE EXCEPTION 'awaiting_remote_payment orders keep their item and financial snapshot immutable'
                                USING ERRCODE = 'integrity_constraint_violation';
                        END IF;

                        IF NEW.completed_at IS NULL
                           OR NEW.inventory_deduction_status NOT IN ('posted','deferred')
                           OR NEW.sync_review_status NOT IN ('none','needs_review')
                           OR NEW.paid_amount <> OLD.grand_total
                           OR NEW.remaining_amount <> 0 THEN
                            RAISE EXCEPTION 'awaiting_remote_payment completion fields are invalid'
                                USING ERRCODE = 'integrity_constraint_violation';
                        END IF;
                    ELSE
                        IF (to_jsonb(NEW) - 'status' - 'cancelled_at' - 'cancel_reason' - 'version' - 'updated_at')
                           IS DISTINCT FROM
                           (to_jsonb(OLD) - 'status' - 'cancelled_at' - 'cancel_reason' - 'version' - 'updated_at') THEN
                            RAISE EXCEPTION 'awaiting_remote_payment cancellation may only change cancel fields'
                                USING ERRCODE = 'integrity_constraint_violation';
                        END IF;
                    END IF;

                    RETURN NEW;
                END IF;

                IF OLD.status = 'completed' THEN
                    IF NEW.status NOT IN ('completed', 'voided') THEN
                        RAISE EXCEPTION 'orders only allow the completed -> voided transition'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF (to_jsonb(NEW) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at'
                            - 'inventory_deduction_status' - 'sync_review_status' - 'kds_released_at')
                       IS DISTINCT FROM
                       (to_jsonb(OLD) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at'
                            - 'inventory_deduction_status' - 'sync_review_status' - 'kds_released_at') THEN
                        RAISE EXCEPTION 'orders are immutable: only the void fields may change'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF NEW.inventory_deduction_status IS DISTINCT FROM OLD.inventory_deduction_status
                       AND NOT (OLD.inventory_deduction_status = 'deferred'
                                AND NEW.inventory_deduction_status = 'posted') THEN
                        RAISE EXCEPTION 'orders inventory_deduction_status only allows deferred -> posted'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    IF OLD.kds_released_at IS NOT NULL AND NEW.kds_released_at IS DISTINCT FROM OLD.kds_released_at THEN
                        RAISE EXCEPTION 'orders kds_released_at may only be written once'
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

        // Remote payment methods become valid order payment methods for reporting/refunds.
        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_method_check');
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_method_check
             CHECK (payment_method IN ('cash','qris','edc_debit','edc_credit','bank_transfer','external_aggregator','va','ewallet','card_3ds'))"
        );

        // MDR tariff rows may also be configured for the new remote channels.
        DB::statement('ALTER TABLE payment_mdr_rates DROP CONSTRAINT IF EXISTS payment_mdr_rates_method_check');
        DB::statement(
            "ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_method_check
             CHECK (payment_method IN ('qris','va','ewallet','card_3ds'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE payment_mdr_rates DROP CONSTRAINT IF EXISTS payment_mdr_rates_method_check');
        DB::statement(
            "ALTER TABLE payment_mdr_rates ADD CONSTRAINT payment_mdr_rates_method_check
             CHECK (payment_method IN ('qris'))"
        );

        DB::statement('ALTER TABLE order_payments DROP CONSTRAINT IF EXISTS order_payments_method_check');
        DB::statement(
            "ALTER TABLE order_payments ADD CONSTRAINT order_payments_method_check
             CHECK (payment_method IN ('cash','qris','edc_debit','edc_credit','bank_transfer','external_aggregator'))"
        );

        DB::unprepared('DROP TRIGGER IF EXISTS payment_channel_events_prevent_mutation ON payment_channel_events; DROP FUNCTION IF EXISTS prevent_payment_channel_event_mutation();');
        Schema::dropIfExists('payment_channel_events');

        DB::unprepared('DROP TRIGGER IF EXISTS payment_links_prevent_mutation ON payment_links; DROP FUNCTION IF EXISTS prevent_payment_link_mutation();');
        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropIndex(['outlet_id', 'status', 'expires_at']);
            $table->dropIndex(['order_id']);
            $table->dropIndex(['expires_at']);
        });
        Schema::dropIfExists('payment_links');

        DB::statement('DROP INDEX IF EXISTS payment_intents_link_active_unique');
        DB::statement('DROP INDEX IF EXISTS payment_intents_order_pending_unique');
        DB::statement(
            "CREATE UNIQUE INDEX payment_intents_order_pending_unique
             ON payment_intents (order_id)
             WHERE status = 'pending' AND order_id IS NOT NULL"
        );
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_pending_review_capture_check');
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_dispute_status_check');
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_fraud_status_check');
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_shift_binding_check');
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_status_check');
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_status_check
             CHECK (status IN ('pending','captured','settled','captured_unsettled','failed','expired','cancelled'))"
        );
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_method_check');
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_method_check
             CHECK (payment_method IN ('qris'))"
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
        DB::statement('ALTER TABLE payment_intents DROP CONSTRAINT IF EXISTS payment_intents_source_type_check');
        DB::statement(
            "ALTER TABLE payment_intents ADD CONSTRAINT payment_intents_source_type_check
             CHECK (source_type IN ('direct_checkout','open_bill','order_payment'))"
        );

        Schema::table('payment_intents', function (Blueprint $table) {
            $table->dropIndex(['payment_link_id', 'status']);
            $table->dropIndex(['outlet_id', 'dispute_status']);
            $table->dropIndex(['status', 'is_shift_bound', 'expires_at']);
            $table->dropConstrainedForeignId('payment_link_id');
            $table->dropColumn([
                'is_shift_bound', 'channel_provider', 'fraud_status', 'dispute_status',
                'instruction_payload', 'masked_card', 'card_type', 'card_bank', 'approval_code',
            ]);
        });
        DB::statement('UPDATE payment_intents SET cashier_shift_id = (SELECT id FROM cashier_shifts LIMIT 1) WHERE cashier_shift_id IS NULL');
        DB::statement('ALTER TABLE payment_intents ALTER COLUMN cashier_shift_id SET NOT NULL');

        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_awaiting_completed_at_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_completed_at_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_remote_shift_check');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
        DB::statement(
            "ALTER TABLE orders ADD CONSTRAINT orders_status_check
             CHECK (status IN ('completed','partially_paid','cancelled','voided'))"
        );
        DB::statement('ALTER TABLE orders ALTER COLUMN completed_at SET NOT NULL');
        DB::statement('ALTER TABLE orders ALTER COLUMN cashier_shift_id SET NOT NULL');
        DB::statement('ALTER TABLE orders ALTER COLUMN status TYPE varchar(20)');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['is_remote_order', 'suppress_kds', 'kds_released_at']);
        });
    }
};
