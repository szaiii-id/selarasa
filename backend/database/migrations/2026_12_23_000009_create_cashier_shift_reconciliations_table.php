<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Frozen Z-Report snapshot per cashier shift (PRD-SR-SHF-002 §7).
     * One row per shift, immutable: post-close voids are computed dynamically
     * and never rewrite this snapshot.
     */
    public function up(): void
    {
        Schema::create('cashier_shift_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cashier_shift_id')->unique()->constrained('cashier_shifts')->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('reconciliation_type', 32);

            $table->decimal('opening_balance', 18, 2);
            $table->decimal('cash_sales_gross', 18, 2)->default(0);
            $table->decimal('in_shift_void_cash_total', 18, 2)->default(0);
            $table->decimal('aggregator_sales_total', 18, 2)->default(0);
            $table->decimal('in_shift_void_aggregator_total', 18, 2)->default(0);
            $table->decimal('cash_in_total', 18, 2)->default(0);
            $table->decimal('cash_out_total', 18, 2)->default(0);
            $table->decimal('expected_balance', 18, 2);
            $table->decimal('closing_balance', 18, 2);
            $table->decimal('variance', 18, 2);

            $table->integer('order_count_completed')->default(0);
            $table->integer('order_count_voided_in_shift')->default(0);
            $table->integer('cash_movement_count')->default(0);
            $table->integer('reversal_count')->default(0);

            $table->jsonb('channel_breakdown_snapshot');
            $table->jsonb('handover_segments_snapshot');
            $table->jsonb('denomination_breakdown')->nullable();
            $table->boolean('blind_close_applied')->default(false);
            $table->boolean('requires_variance_note')->default(false);

            $table->foreignUuid('closed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('reconciled_by_user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('idempotency_key')->nullable()->unique();
            $table->char('request_fingerprint', 64)->nullable();
            $table->timestamp('shift_ended_at', 6);
            $table->timestamp('reconciled_at', 6);
            $table->timestamp('created_at', 6)->useCurrent();

            $table->index(['outlet_id', 'reconciled_at']);
        });

        DB::statement(
            "ALTER TABLE cashier_shift_reconciliations ADD CONSTRAINT cashier_shift_reconciliations_type_check
             CHECK (reconciliation_type IN ('normal_close', 'force_close_counted', 'force_close_reconciled'))"
        );
        DB::statement(
            'ALTER TABLE cashier_shift_reconciliations ADD CONSTRAINT cashier_shift_reconciliations_non_negative_check
             CHECK (
                 opening_balance >= 0 AND cash_sales_gross >= 0 AND in_shift_void_cash_total >= 0
                 AND aggregator_sales_total >= 0 AND in_shift_void_aggregator_total >= 0
                 AND cash_in_total >= 0 AND cash_out_total >= 0
                 AND expected_balance >= 0 AND closing_balance >= 0
                 AND order_count_completed >= 0 AND order_count_voided_in_shift >= 0
                 AND cash_movement_count >= 0 AND reversal_count >= 0
             )'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_cashier_shift_reconciliation_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'cashier_shift_reconciliations is immutable (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER cashier_shift_reconciliations_prevent_mutation
            BEFORE UPDATE OR DELETE ON cashier_shift_reconciliations
            FOR EACH ROW EXECUTE FUNCTION prevent_cashier_shift_reconciliation_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS cashier_shift_reconciliations_prevent_mutation ON cashier_shift_reconciliations;
            DROP FUNCTION IF EXISTS prevent_cashier_shift_reconciliation_mutation();
        SQL);

        Schema::dropIfExists('cashier_shift_reconciliations');
    }
};
