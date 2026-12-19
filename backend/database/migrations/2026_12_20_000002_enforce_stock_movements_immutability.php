<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The movement ledger is an append-only audit trail. The Eloquent model
     * already throws on update/delete; this trigger enforces the same rule for
     * every connection and every raw query. Corrections are new REVERSAL rows.
     *
     * Maintenance paths (migration rollback of the costing extension) can opt
     * out for their transaction with:
     *   SET LOCAL app.stock_movement_maintenance = 'on';
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_stock_movement_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF current_setting('app.stock_movement_maintenance', true) = 'on' THEN
                    IF TG_OP = 'UPDATE' THEN
                        RETURN NEW;
                    END IF;

                    RETURN OLD;
                END IF;

                RAISE EXCEPTION 'stock_movements is immutable (audit trail): % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER stock_movements_prevent_mutation
            BEFORE UPDATE OR DELETE ON stock_movements
            FOR EACH ROW EXECUTE FUNCTION prevent_stock_movement_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS stock_movements_prevent_mutation ON stock_movements;
            DROP FUNCTION IF EXISTS prevent_stock_movement_mutation();
        SQL);
    }
};
