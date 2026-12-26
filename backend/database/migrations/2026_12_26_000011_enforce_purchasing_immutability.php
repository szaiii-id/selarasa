<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Append-only audit trail and terminal-state immutability for Purchasing
     * (PRD-SR-PUR-001 v1).
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_purchasing_event_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'purchasing_events is append-only: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS purchasing_events_prevent_mutation ON purchasing_events;
            CREATE TRIGGER purchasing_events_prevent_mutation
            BEFORE UPDATE OR DELETE ON purchasing_events
            FOR EACH ROW EXECUTE FUNCTION prevent_purchasing_event_mutation();

            CREATE OR REPLACE FUNCTION prevent_purchase_order_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'purchase_orders cannot be deleted; cancel the draft instead'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status IN ('received', 'short_closed', 'cancelled') THEN
                    RAISE EXCEPTION 'purchase_orders is immutable after %', OLD.status
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS purchase_orders_prevent_mutation ON purchase_orders;
            CREATE TRIGGER purchase_orders_prevent_mutation
            BEFORE UPDATE OR DELETE ON purchase_orders
            FOR EACH ROW EXECUTE FUNCTION prevent_purchase_order_mutation();

            CREATE OR REPLACE FUNCTION prevent_purchase_order_item_mutation()
            RETURNS trigger AS $$
            DECLARE
                parent_status TEXT;
                parent_id BIGINT;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    parent_id := OLD.purchase_order_id;
                ELSE
                    parent_id := NEW.purchase_order_id;
                END IF;

                SELECT status INTO parent_status
                FROM purchase_orders
                WHERE id = parent_id;

                IF parent_status IN ('received', 'short_closed', 'cancelled') THEN
                    RAISE EXCEPTION 'purchase_order_items is immutable after parent status %', parent_status
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS purchase_order_items_prevent_mutation ON purchase_order_items;
            CREATE TRIGGER purchase_order_items_prevent_mutation
            BEFORE UPDATE OR DELETE ON purchase_order_items
            FOR EACH ROW EXECUTE FUNCTION prevent_purchase_order_item_mutation();

            CREATE OR REPLACE FUNCTION prevent_goods_receipt_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'goods_receipts cannot be deleted'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status IN ('posted', 'cancelled') THEN
                    RAISE EXCEPTION 'goods_receipts is immutable after %', OLD.status
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS goods_receipts_prevent_mutation ON goods_receipts;
            CREATE TRIGGER goods_receipts_prevent_mutation
            BEFORE UPDATE OR DELETE ON goods_receipts
            FOR EACH ROW EXECUTE FUNCTION prevent_goods_receipt_mutation();

            CREATE OR REPLACE FUNCTION prevent_goods_receipt_item_mutation()
            RETURNS trigger AS $$
            DECLARE
                parent_status TEXT;
                parent_id BIGINT;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    parent_id := OLD.goods_receipt_id;
                ELSE
                    parent_id := NEW.goods_receipt_id;
                END IF;

                SELECT status INTO parent_status
                FROM goods_receipts
                WHERE id = parent_id;

                IF parent_status IN ('posted', 'cancelled') THEN
                    RAISE EXCEPTION 'goods_receipt_items is immutable after parent status %', parent_status
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS goods_receipt_items_prevent_mutation ON goods_receipt_items;
            CREATE TRIGGER goods_receipt_items_prevent_mutation
            BEFORE INSERT OR UPDATE OR DELETE ON goods_receipt_items
            FOR EACH ROW EXECUTE FUNCTION prevent_goods_receipt_item_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS goods_receipt_items_prevent_mutation ON goods_receipt_items;
            DROP FUNCTION IF EXISTS prevent_goods_receipt_item_mutation();
            DROP TRIGGER IF EXISTS goods_receipts_prevent_mutation ON goods_receipts;
            DROP FUNCTION IF EXISTS prevent_goods_receipt_mutation();
            DROP TRIGGER IF EXISTS purchase_order_items_prevent_mutation ON purchase_order_items;
            DROP FUNCTION IF EXISTS prevent_purchase_order_item_mutation();
            DROP TRIGGER IF EXISTS purchase_orders_prevent_mutation ON purchase_orders;
            DROP FUNCTION IF EXISTS prevent_purchase_order_mutation();
            DROP TRIGGER IF EXISTS purchasing_events_prevent_mutation ON purchasing_events;
            DROP FUNCTION IF EXISTS prevent_purchasing_event_mutation();
        SQL);
    }
};
