<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Write-once variance note of a reconciliation (PRD-SR-SHF-002 §7).
     * Kept in its own immutable table so the Z-Report row itself never
     * changes after publication.
     */
    public function up(): void
    {
        Schema::create('cashier_shift_reconciliation_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cashier_shift_reconciliation_id');
            $table->string('note', 255);
            $table->foreignUuid('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at', 6);
            $table->timestamp('created_at', 6)->useCurrent();

            // The default generated names collide after PostgreSQL truncates
            // them to 63 characters, so both are named explicitly and short.
            $table->unique('cashier_shift_reconciliation_id', 'csrn_reconciliation_unique');
            $table->foreign('cashier_shift_reconciliation_id', 'csrn_reconciliation_foreign')
                ->references('id')
                ->on('cashier_shift_reconciliations')
                ->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_cashier_shift_reconciliation_note_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'cashier_shift_reconciliation_notes is write-once: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER cashier_shift_reconciliation_notes_prevent_mutation
            BEFORE UPDATE OR DELETE ON cashier_shift_reconciliation_notes
            FOR EACH ROW EXECUTE FUNCTION prevent_cashier_shift_reconciliation_note_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS cashier_shift_reconciliation_notes_prevent_mutation ON cashier_shift_reconciliation_notes;
            DROP FUNCTION IF EXISTS prevent_cashier_shift_reconciliation_note_mutation();
        SQL);

        Schema::dropIfExists('cashier_shift_reconciliation_notes');
    }
};
