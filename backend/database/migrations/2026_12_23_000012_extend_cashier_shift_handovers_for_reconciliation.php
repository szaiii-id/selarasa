<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Handover reconciliation snapshot (PRD-SR-SHF-002 §7).
     *
     * amount_counted and notes keep their existing contract; the new columns
     * are nullable so old rows stay valid. The FK moves from cascade to
     * restrict because handover rows are part of the cash audit trail.
     */
    public function up(): void
    {
        Schema::table('cashier_shift_handovers', function (Blueprint $table) {
            $table->decimal('expected_at_handover', 15, 2)->nullable()->after('amount_counted');
            $table->decimal('variance_at_handover', 15, 2)->nullable()->after('expected_at_handover');
            $table->jsonb('denomination_breakdown')->nullable()->after('notes');
            $table->boolean('blind_close_applied')->default(false)->after('denomination_breakdown');
            $table->timestamp('counted_at', 6)->nullable()->after('blind_close_applied');
        });

        Schema::table('cashier_shift_handovers', function (Blueprint $table) {
            $table->dropForeign(['cashier_shift_id']);
        });
        Schema::table('cashier_shift_handovers', function (Blueprint $table) {
            $table->foreign('cashier_shift_id')->references('id')->on('cashier_shifts')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_cashier_shift_handover_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'cashier_shift_handovers is immutable (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER cashier_shift_handovers_prevent_mutation
            BEFORE UPDATE OR DELETE ON cashier_shift_handovers
            FOR EACH ROW EXECUTE FUNCTION prevent_cashier_shift_handover_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS cashier_shift_handovers_prevent_mutation ON cashier_shift_handovers;
            DROP FUNCTION IF EXISTS prevent_cashier_shift_handover_mutation();
        SQL);

        Schema::table('cashier_shift_handovers', function (Blueprint $table) {
            $table->dropForeign(['cashier_shift_id']);
        });
        Schema::table('cashier_shift_handovers', function (Blueprint $table) {
            $table->foreign('cashier_shift_id')->references('id')->on('cashier_shifts')->cascadeOnDelete();
            $table->dropColumn([
                'expected_at_handover',
                'variance_at_handover',
                'denomination_breakdown',
                'blind_close_applied',
                'counted_at',
            ]);
        });
    }
};
