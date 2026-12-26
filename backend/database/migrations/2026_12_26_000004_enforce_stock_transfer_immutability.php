<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_stock_transfer_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'stock_transfer_events is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER stock_transfer_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON stock_transfer_events
            FOR EACH ROW EXECUTE FUNCTION prevent_stock_transfer_event_mutation();
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_terminal_stock_transfer_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'stock_transfers cannot be deleted'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status IN ('received', 'cancelled') THEN
                    RAISE EXCEPTION 'stock_transfers is immutable after %: % is not allowed', OLD.status, TG_OP
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER stock_transfers_prevent_terminal_mutation
            BEFORE UPDATE OR DELETE ON stock_transfers
            FOR EACH ROW EXECUTE FUNCTION prevent_terminal_stock_transfer_mutation();
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_terminal_stock_transfer_item_mutation()
            RETURNS trigger AS $$
            DECLARE
                old_status text;
                new_status text;
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT status INTO old_status FROM stock_transfers WHERE id = OLD.stock_transfer_id;

                    IF old_status IN ('received', 'cancelled') THEN
                        RAISE EXCEPTION 'stock_transfer_items is immutable when transfer is %: % is not allowed', old_status, TG_OP
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    SELECT status INTO new_status FROM stock_transfers WHERE id = NEW.stock_transfer_id;

                    IF new_status IN ('received', 'cancelled') THEN
                        RAISE EXCEPTION 'stock_transfer_items is immutable when transfer is %: % is not allowed', new_status, TG_OP
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER stock_transfer_items_prevent_terminal_mutation
            BEFORE INSERT OR UPDATE OR DELETE ON stock_transfer_items
            FOR EACH ROW EXECUTE FUNCTION prevent_terminal_stock_transfer_item_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS stock_transfer_items_prevent_terminal_mutation ON stock_transfer_items;
            DROP FUNCTION IF EXISTS prevent_terminal_stock_transfer_item_mutation();
            DROP TRIGGER IF EXISTS stock_transfers_prevent_terminal_mutation ON stock_transfers;
            DROP FUNCTION IF EXISTS prevent_terminal_stock_transfer_mutation();
            DROP TRIGGER IF EXISTS stock_transfer_events_prevent_mutation ON stock_transfer_events;
            DROP FUNCTION IF EXISTS prevent_stock_transfer_event_mutation();
        SQL);
    }
};
