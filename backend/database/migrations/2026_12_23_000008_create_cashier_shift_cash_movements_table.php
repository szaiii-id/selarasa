<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Immutable cash-in/cash-out ledger of the cash drawer
     * (PRD-SR-SHF-002 §7). Corrections are opposite entries linked through
     * reverses_movement_id; rows are never updated or deleted.
     */
    public function up(): void
    {
        Schema::create('cashier_shift_cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('cashier_shift_id')->constrained('cashier_shifts')->restrictOnDelete();
            $table->string('type', 10);
            $table->string('category', 32);
            $table->decimal('amount', 18, 2);
            $table->string('reason', 255);
            $table->string('reference_note', 64)->nullable();
            $table->foreignId('reverses_movement_id')
                ->nullable()
                ->unique()
                ->constrained('cashier_shift_cash_movements')
                ->restrictOnDelete();
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_fingerprint', 64);
            $table->timestamp('occurred_at', 6);
            $table->timestamp('created_at', 6)->useCurrent();

            $table->index(['cashier_shift_id', 'occurred_at']);
            $table->index(['outlet_id', 'occurred_at']);
        });

        DB::statement(
            "ALTER TABLE cashier_shift_cash_movements ADD CONSTRAINT cashier_shift_cash_movements_type_check
             CHECK (type IN ('CASH_IN', 'CASH_OUT'))"
        );
        DB::statement(
            'ALTER TABLE cashier_shift_cash_movements ADD CONSTRAINT cashier_shift_cash_movements_amount_check
             CHECK (amount > 0)'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_cashier_shift_cash_movement_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'cashier_shift_cash_movements is immutable (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER cashier_shift_cash_movements_prevent_mutation
            BEFORE UPDATE OR DELETE ON cashier_shift_cash_movements
            FOR EACH ROW EXECUTE FUNCTION prevent_cashier_shift_cash_movement_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS cashier_shift_cash_movements_prevent_mutation ON cashier_shift_cash_movements;
            DROP FUNCTION IF EXISTS prevent_cashier_shift_cash_movement_mutation();
        SQL);

        Schema::dropIfExists('cashier_shift_cash_movements');
    }
};
