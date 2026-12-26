<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Database-level immutability for stock opname records
     * (PRD-SR-REP-002 v1.1):
     * - events are append-only (no UPDATE/DELETE),
     * - opnames are never deleted and become immutable once terminal,
     * - items freeze as soon as their parent opname is posted/cancelled.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_stock_opname_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'stock_opname_events is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER stock_opname_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON stock_opname_events
            FOR EACH ROW EXECUTE FUNCTION prevent_stock_opname_event_mutation();
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_terminal_stock_opname_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'stock_opnames cannot be deleted'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status IN ('posted', 'cancelled') THEN
                    RAISE EXCEPTION 'stock_opnames is immutable after %: % is not allowed', OLD.status, TG_OP
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER stock_opnames_prevent_terminal_mutation
            BEFORE UPDATE OR DELETE ON stock_opnames
            FOR EACH ROW EXECUTE FUNCTION prevent_terminal_stock_opname_mutation();
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_terminal_stock_opname_item_mutation()
            RETURNS trigger AS $$
            DECLARE
                old_status text;
                new_status text;
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT status INTO old_status
                    FROM stock_opnames
                    WHERE id = OLD.stock_opname_id;

                    IF old_status IN ('posted', 'cancelled') THEN
                        RAISE EXCEPTION 'stock_opname_items is immutable when opname is %: % is not allowed', old_status, TG_OP
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    SELECT status INTO new_status
                    FROM stock_opnames
                    WHERE id = NEW.stock_opname_id;

                    IF new_status IN ('posted', 'cancelled') THEN
                        RAISE EXCEPTION 'stock_opname_items is immutable when opname is %: % is not allowed', new_status, TG_OP
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER stock_opname_items_prevent_terminal_mutation
            BEFORE INSERT OR UPDATE OR DELETE ON stock_opname_items
            FOR EACH ROW EXECUTE FUNCTION prevent_terminal_stock_opname_item_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS stock_opname_items_prevent_terminal_mutation ON stock_opname_items;
            DROP FUNCTION IF EXISTS prevent_terminal_stock_opname_item_mutation();
            DROP TRIGGER IF EXISTS stock_opnames_prevent_terminal_mutation ON stock_opnames;
            DROP FUNCTION IF EXISTS prevent_terminal_stock_opname_mutation();
            DROP TRIGGER IF EXISTS stock_opname_events_prevent_mutation ON stock_opname_events;
            DROP FUNCTION IF EXISTS prevent_stock_opname_event_mutation();
        SQL);
    }
};
