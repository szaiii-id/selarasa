<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Selective auto-restock after refund (PRD-SR-PAY-002 §5, §6.2).
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('allow_restock_on_refund')->default(false);
        });

        Schema::create('refund_restock_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->foreignId('refund_id')->constrained('payment_refunds')->restrictOnDelete();
            $table->decimal('restock_qty', 18, 4);
            $table->string('status', 25)->default('pending_gateway');
            $table->string('deferred_reason', 60)->nullable();
            $table->jsonb('material_snapshots')->default('[]');
            $table->foreignUuid('requested_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at', 6)->nullable();
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('resolved_at', 6)->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestampsTz(6);

            $table->unique(['refund_id', 'order_item_id']);
            $table->index(['outlet_id', 'status', 'created_at']);
            $table->index(['order_item_id', 'status']);
        });

        DB::statement(
            'ALTER TABLE refund_restock_items ADD CONSTRAINT refund_restock_items_qty_check
             CHECK (restock_qty > 0)'
        );
        DB::statement(
            "ALTER TABLE refund_restock_items ADD CONSTRAINT refund_restock_items_status_check
             CHECK (status IN ('pending_gateway','posted','deferred','cancelled'))"
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_refund_restock_item_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'refund_restock_items forbids DELETE'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status IN ('posted', 'cancelled') THEN
                    RAISE EXCEPTION 'refund_restock_items rows in posted/cancelled are immutable'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'deferred_reason' - 'material_snapshots'
                        - 'posted_at' - 'resolved_by' - 'resolved_at' - 'resolution_note' - 'updated_at')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'status' - 'deferred_reason' - 'material_snapshots'
                        - 'posted_at' - 'resolved_by' - 'resolved_at' - 'resolution_note' - 'updated_at') THEN
                    RAISE EXCEPTION 'refund_restock_items identity columns are immutable'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS refund_restock_items_prevent_mutation ON refund_restock_items;
            CREATE TRIGGER refund_restock_items_prevent_mutation
            BEFORE UPDATE OR DELETE ON refund_restock_items
            FOR EACH ROW EXECUTE FUNCTION prevent_refund_restock_item_mutation();
        SQL);

        Schema::create('refund_restock_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('refund_restock_item_id')->constrained('refund_restock_items')->restrictOnDelete();
            $table->string('event_type', 40);
            $table->foreignUuid('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->jsonb('payload')->default('{}');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index(['refund_restock_item_id', 'created_at']);
        });

        DB::statement(
            "ALTER TABLE refund_restock_events ADD CONSTRAINT refund_restock_events_type_check
             CHECK (event_type IN ('requested','posted','deferred','retried','cancelled','dismissed'))"
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_refund_restock_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'refund_restock_events is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS refund_restock_events_prevent_mutation ON refund_restock_events;
            CREATE TRIGGER refund_restock_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON refund_restock_events
            FOR EACH ROW EXECUTE FUNCTION prevent_refund_restock_event_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS refund_restock_events_prevent_mutation ON refund_restock_events;
            DROP FUNCTION IF EXISTS prevent_refund_restock_event_mutation();
            DROP TRIGGER IF EXISTS refund_restock_items_prevent_mutation ON refund_restock_items;
            DROP FUNCTION IF EXISTS prevent_refund_restock_item_mutation();
        SQL);

        Schema::dropIfExists('refund_restock_events');
        Schema::dropIfExists('refund_restock_items');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('allow_restock_on_refund');
        });
    }
};
