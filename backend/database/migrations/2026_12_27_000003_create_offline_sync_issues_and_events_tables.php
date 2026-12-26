<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Review queue and append-only audit trail for offline sync
     * (PRD-SR-OFF-001).
     */
    public function up(): void
    {
        Schema::create('offline_sync_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('pos_device_id')
                ->nullable()
                ->constrained('pos_devices')
                ->restrictOnDelete();
            $table->string('severity', 15);
            $table->string('issue_type', 40);
            $table->string('status', 20)->default('open');
            $table->jsonb('details')->default('{}');
            $table->foreignUuid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();

            $table->index(['order_id']);
            $table->index(['outlet_id', 'status', 'severity']);
        });

        DB::statement(
            'CREATE INDEX offline_sync_issues_outlet_queue_index
             ON offline_sync_issues (outlet_id, status, severity, created_at DESC)'
        );
        DB::statement(
            "ALTER TABLE offline_sync_issues ADD CONSTRAINT offline_sync_issues_severity_check
             CHECK (severity IN ('info', 'needs_review'))"
        );
        DB::statement(
            "ALTER TABLE offline_sync_issues ADD CONSTRAINT offline_sync_issues_type_check
             CHECK (issue_type IN (
                 'stock_shortage_deferred',
                 'baseline_blocked_deferred',
                 'price_mismatch',
                 'late_after_shift_close',
                 'catalog_item_missing',
                 'clock_skew_detected',
                 'kds_suppressed',
                 'inactive_outlet_override',
                 'deactivated_device_override'
             ))"
        );
        DB::statement(
            "ALTER TABLE offline_sync_issues ADD CONSTRAINT offline_sync_issues_status_check
             CHECK (status IN ('open', 'resolved', 'ignored_info'))"
        );

        Schema::create('offline_sync_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->restrictOnDelete();
            $table->foreignId('issue_id')
                ->nullable()
                ->constrained('offline_sync_issues')
                ->restrictOnDelete();
            $table->string('event_type', 40);
            $table->foreignUuid('actor_id')->constrained('users')->restrictOnDelete();
            $table->jsonb('payload')->default('{}');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['outlet_id', 'created_at']);
            $table->index(['order_id']);
        });

        DB::statement(
            "ALTER TABLE offline_sync_events ADD CONSTRAINT offline_sync_events_type_check
             CHECK (event_type IN (
                 'device_registered',
                 'device_deactivated',
                 'order_synced',
                 'order_sync_replayed',
                 'stock_deduction_deferred',
                 'stock_deduction_retried',
                 'stock_deduction_posted',
                 'issue_resolved',
                 'admin_override_synced'
             ))"
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_offline_sync_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'offline_sync_events is append-only (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS offline_sync_events_prevent_mutation ON offline_sync_events;
            CREATE TRIGGER offline_sync_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON offline_sync_events
            FOR EACH ROW EXECUTE FUNCTION prevent_offline_sync_event_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS offline_sync_events_prevent_mutation ON offline_sync_events;
            DROP FUNCTION IF EXISTS prevent_offline_sync_event_mutation();
        SQL);

        Schema::dropIfExists('offline_sync_events');
        Schema::dropIfExists('offline_sync_issues');
    }
};
