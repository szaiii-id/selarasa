<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Orders are an audit trail: rows are never deleted, financial snapshots
     * are never updated, and only the void transition may change a row.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_order_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'orders are immutable (audit trail): DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status <> 'completed' OR NEW.status NOT IN ('completed', 'voided') THEN
                    RAISE EXCEPTION 'orders only allow the completed -> voided transition'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at')
                   IS DISTINCT FROM
                   (to_jsonb(OLD) - 'status' - 'voided_at' - 'voided_by' - 'void_reason' - 'version' - 'updated_at') THEN
                    RAISE EXCEPTION 'orders are immutable: only the void fields may change'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS orders_prevent_mutation ON orders;
            CREATE TRIGGER orders_prevent_mutation
            BEFORE UPDATE OR DELETE ON orders
            FOR EACH ROW EXECUTE FUNCTION prevent_order_mutation();

            CREATE OR REPLACE FUNCTION prevent_order_child_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '% is immutable (audit trail): % is not allowed', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS order_items_prevent_mutation ON order_items;
            CREATE TRIGGER order_items_prevent_mutation
            BEFORE UPDATE OR DELETE ON order_items
            FOR EACH ROW EXECUTE FUNCTION prevent_order_child_mutation();

            DROP TRIGGER IF EXISTS order_item_modifiers_prevent_mutation ON order_item_modifiers;
            CREATE TRIGGER order_item_modifiers_prevent_mutation
            BEFORE UPDATE OR DELETE ON order_item_modifiers
            FOR EACH ROW EXECUTE FUNCTION prevent_order_child_mutation();

            DROP TRIGGER IF EXISTS order_payments_prevent_mutation ON order_payments;
            CREATE TRIGGER order_payments_prevent_mutation
            BEFORE UPDATE OR DELETE ON order_payments
            FOR EACH ROW EXECUTE FUNCTION prevent_order_child_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS order_payments_prevent_mutation ON order_payments;
            DROP TRIGGER IF EXISTS order_item_modifiers_prevent_mutation ON order_item_modifiers;
            DROP TRIGGER IF EXISTS order_items_prevent_mutation ON order_items;
            DROP TRIGGER IF EXISTS orders_prevent_mutation ON orders;
            DROP FUNCTION IF EXISTS prevent_order_child_mutation();
            DROP FUNCTION IF EXISTS prevent_order_mutation();
        SQL);
    }
};
