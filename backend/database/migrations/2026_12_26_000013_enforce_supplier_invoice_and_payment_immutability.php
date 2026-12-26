<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Supplier invoice/payment immutability and invoice progress on terminal
     * purchase order items (PRD-SR-PUR-001 v1).
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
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
                    IF TG_OP = 'UPDATE'
                        AND NEW.invoiced_input_qty IS DISTINCT FROM OLD.invoiced_input_qty
                        AND (to_jsonb(NEW) - 'invoiced_input_qty' - 'updated_at') = (to_jsonb(OLD) - 'invoiced_input_qty' - 'updated_at')
                    THEN
                        RETURN NEW;
                    END IF;

                    RAISE EXCEPTION 'purchase_order_items is immutable after parent status %', parent_status
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION prevent_supplier_invoice_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'supplier_invoices cannot be deleted'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status = 'voided' THEN
                    RAISE EXCEPTION 'supplier_invoices is immutable after voided'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS supplier_invoices_prevent_mutation ON supplier_invoices;
            CREATE TRIGGER supplier_invoices_prevent_mutation
            BEFORE UPDATE OR DELETE ON supplier_invoices
            FOR EACH ROW EXECUTE FUNCTION prevent_supplier_invoice_mutation();

            CREATE OR REPLACE FUNCTION prevent_supplier_invoice_item_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'supplier_invoice_items is immutable: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS supplier_invoice_items_prevent_mutation ON supplier_invoice_items;
            CREATE TRIGGER supplier_invoice_items_prevent_mutation
            BEFORE UPDATE OR DELETE ON supplier_invoice_items
            FOR EACH ROW EXECUTE FUNCTION prevent_supplier_invoice_item_mutation();

            CREATE OR REPLACE FUNCTION prevent_supplier_payment_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'supplier_payments cannot be deleted; void the payment instead'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status <> 'posted' OR NEW.status <> 'voided' THEN
                    RAISE EXCEPTION 'supplier_payments only allows a posted -> voided transition'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NEW.amount IS DISTINCT FROM OLD.amount
                    OR NEW.payment_method IS DISTINCT FROM OLD.payment_method
                    OR NEW.supplier_invoice_id IS DISTINCT FROM OLD.supplier_invoice_id
                    OR NEW.supplier_id IS DISTINCT FROM OLD.supplier_id
                    OR NEW.outlet_id IS DISTINCT FROM OLD.outlet_id
                    OR NEW.payment_date IS DISTINCT FROM OLD.payment_date
                    OR NEW.reference_number IS DISTINCT FROM OLD.reference_number
                    OR NEW.notes IS DISTINCT FROM OLD.notes
                    OR NEW.idempotency_key IS DISTINCT FROM OLD.idempotency_key
                    OR NEW.request_fingerprint IS DISTINCT FROM OLD.request_fingerprint
                    OR NEW.created_by IS DISTINCT FROM OLD.created_by
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at
                THEN
                    RAISE EXCEPTION 'supplier_payments amount, method and identity fields are immutable'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS supplier_payments_prevent_mutation ON supplier_payments;
            CREATE TRIGGER supplier_payments_prevent_mutation
            BEFORE UPDATE OR DELETE ON supplier_payments
            FOR EACH ROW EXECUTE FUNCTION prevent_supplier_payment_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS supplier_payments_prevent_mutation ON supplier_payments;
            DROP FUNCTION IF EXISTS prevent_supplier_payment_mutation();
            DROP TRIGGER IF EXISTS supplier_invoice_items_prevent_mutation ON supplier_invoice_items;
            DROP FUNCTION IF EXISTS prevent_supplier_invoice_item_mutation();
            DROP TRIGGER IF EXISTS supplier_invoices_prevent_mutation ON supplier_invoices;
            DROP FUNCTION IF EXISTS prevent_supplier_invoice_mutation();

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
        SQL);
    }
};
