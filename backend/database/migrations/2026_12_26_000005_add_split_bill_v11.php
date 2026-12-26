<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Split Bill v1.1 (PRD-SR-OBL-002): partial-qty append-only lineage,
     * equal-split nominal shares and synthetic equal-split order lines.
     */
    public function up(): void
    {
        Schema::table('open_bill_items', function (Blueprint $table) {
            $table->unsignedBigInteger('split_from_item_id')->nullable()->after('origin_bill_id');
            $table->foreign('split_from_item_id')
                ->references('id')
                ->on('open_bill_items')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE open_bill_items DROP CONSTRAINT IF EXISTS open_bill_items_status_check');
        DB::statement(
            "ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_status_check
             CHECK (status IN ('draft', 'fired', 'voided', 'split'))"
        );
        DB::statement('ALTER TABLE open_bill_items DROP CONSTRAINT IF EXISTS open_bill_items_fired_shape_check');
        DB::statement(
            "ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_fired_shape_check CHECK (
                (status = 'draft' AND round_no IS NULL AND fired_at IS NULL)
                OR (status IN ('fired', 'voided', 'split') AND round_no IS NOT NULL AND fired_at IS NOT NULL)
            )"
        );

        DB::statement(
            'ALTER TABLE open_bill_item_materials DROP CONSTRAINT IF EXISTS open_bill_item_materials_release_check'
        );
        DB::statement(
            "ALTER TABLE open_bill_item_materials ADD CONSTRAINT open_bill_item_materials_release_check CHECK (
                (released_at IS NULL AND release_reason IS NULL)
                OR (released_at IS NOT NULL AND release_reason IN ('item_voided','bill_cancelled','bill_force_cancelled','bill_settled','item_split'))
            )"
        );

        Schema::table('open_bills', function (Blueprint $table) {
            $table->unsignedBigInteger('equal_split_parent_bill_id')->nullable()->after('split_group_id');
            $table->integer('equal_split_index')->nullable()->after('equal_split_parent_bill_id');
            $table->integer('equal_split_count')->nullable()->after('equal_split_index');
            $table->decimal('equal_split_allocated_subtotal', 18, 2)->nullable();
            $table->decimal('equal_split_allocated_service_charge', 18, 2)->nullable();
            $table->decimal('equal_split_allocated_item_tax', 18, 2)->nullable();
            $table->decimal('equal_split_allocated_service_charge_tax', 18, 2)->nullable();
            $table->decimal('equal_split_allocated_tax', 18, 2)->nullable();
            $table->decimal('equal_split_allocated_rounding', 18, 2)->nullable();
            $table->decimal('equal_split_allocated_grand_total', 18, 2)->nullable();
            $table->foreign('equal_split_parent_bill_id')
                ->references('id')
                ->on('open_bills')
                ->restrictOnDelete();
        });

        DB::statement('ALTER TABLE open_bills DROP CONSTRAINT IF EXISTS open_bills_status_check');
        DB::statement(
            "ALTER TABLE open_bills ADD CONSTRAINT open_bills_status_check
             CHECK (status IN ('open', 'settled', 'cancelled', 'merged', 'split'))"
        );
        DB::statement('ALTER TABLE open_bills DROP CONSTRAINT IF EXISTS open_bills_terminal_state_check');
        DB::statement(
            "ALTER TABLE open_bills ADD CONSTRAINT open_bills_terminal_state_check CHECK (
                (status = 'open' AND settled_order_id IS NULL AND merged_into_bill_id IS NULL AND cancelled_at IS NULL)
                OR (status = 'settled' AND settled_order_id IS NOT NULL AND settled_at IS NOT NULL)
                OR (status = 'merged' AND merged_into_bill_id IS NOT NULL)
                OR (status = 'cancelled' AND cancelled_at IS NOT NULL AND cancelled_reason IS NOT NULL)
                OR (status = 'split' AND settled_order_id IS NULL AND settled_at IS NULL AND merged_into_bill_id IS NULL AND cancelled_at IS NULL)
            )"
        );
        DB::statement(
            'ALTER TABLE open_bills ADD CONSTRAINT open_bills_equal_split_shape_check CHECK (
                (equal_split_parent_bill_id IS NULL
                    AND equal_split_index IS NULL
                    AND (equal_split_count IS NULL OR (equal_split_count BETWEEN 2 AND 20)))
                OR (equal_split_parent_bill_id IS NOT NULL
                    AND equal_split_count BETWEEN 2 AND 20
                    AND equal_split_index BETWEEN 1 AND equal_split_count
                    AND equal_split_allocated_subtotal IS NOT NULL
                    AND equal_split_allocated_service_charge IS NOT NULL
                    AND equal_split_allocated_item_tax IS NOT NULL
                    AND equal_split_allocated_service_charge_tax IS NOT NULL
                    AND equal_split_allocated_tax IS NOT NULL
                    AND equal_split_allocated_rounding IS NOT NULL
                    AND equal_split_allocated_grand_total IS NOT NULL
                    AND equal_split_allocated_subtotal >= 0
                    AND equal_split_allocated_service_charge >= 0
                    AND equal_split_allocated_item_tax >= 0
                    AND equal_split_allocated_service_charge_tax >= 0
                    AND equal_split_allocated_tax >= 0
                    AND equal_split_allocated_grand_total >= 0)
            )'
        );

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('equal_split_parent_bill_id')->nullable()->after('sales_channel_id');
            $table->foreign('equal_split_parent_bill_id')
                ->references('id')
                ->on('open_bills')
                ->restrictOnDelete();
            $table->index('equal_split_parent_bill_id');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('is_equal_split_synthetic')->default(false);
        });
        DB::statement('ALTER TABLE order_items ALTER COLUMN product_id DROP NOT NULL');
        DB::statement('ALTER TABLE order_items ALTER COLUMN product_variant_id DROP NOT NULL');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_open_bill_item_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'draft' THEN
                        RAISE EXCEPTION 'open_bill_items: only draft lines may be deleted'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.status = 'draft' AND NEW.status = 'draft' THEN
                    RETURN NEW;
                END IF;

                IF OLD.status = 'draft' AND NEW.status = 'fired' THEN
                    IF NEW.quantity <> OLD.quantity
                       OR NEW.unit_price_snapshot <> OLD.unit_price_snapshot
                       OR NEW.line_subtotal_snapshot <> OLD.line_subtotal_snapshot
                       OR NEW.product_variant_id <> OLD.product_variant_id
                       OR NEW.split_from_item_id IS DISTINCT FROM OLD.split_from_item_id THEN
                        RAISE EXCEPTION 'open_bill_items: prices and quantities are locked at fire time'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF OLD.status = 'fired' AND NEW.status = 'split' THEN
                    IF (to_jsonb(NEW) - 'status' - 'updated_at')
                       IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'updated_at') THEN
                        RAISE EXCEPTION 'open_bill_items: partial split may only change status to split'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF OLD.status = 'fired' AND NEW.status = 'voided' THEN
                    IF NEW.quantity <> OLD.quantity
                       OR NEW.unit_price_snapshot <> OLD.unit_price_snapshot
                       OR NEW.line_subtotal_snapshot <> OLD.line_subtotal_snapshot
                       OR NEW.round_no IS DISTINCT FROM OLD.round_no
                       OR NEW.open_bill_id <> OLD.open_bill_id
                       OR NEW.split_from_item_id IS DISTINCT FROM OLD.split_from_item_id THEN
                        RAISE EXCEPTION 'open_bill_items: only the void audit fields may change'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                -- Merge moves active lines between bills without touching money.
                IF OLD.status IN ('fired', 'voided')
                   AND NEW.open_bill_id <> OLD.open_bill_id
                   AND NEW.status = OLD.status
                   AND NEW.quantity = OLD.quantity
                   AND NEW.unit_price_snapshot = OLD.unit_price_snapshot
                   AND NEW.line_subtotal_snapshot = OLD.line_subtotal_snapshot
                   AND NEW.round_no IS NOT DISTINCT FROM OLD.round_no
                   AND NEW.split_from_item_id IS NOT DISTINCT FROM OLD.split_from_item_id THEN
                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'open_bill_items is immutable after fire: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS open_bill_items_prevent_mutation ON open_bill_items;
            CREATE TRIGGER open_bill_items_prevent_mutation
            BEFORE UPDATE OR DELETE ON open_bill_items
            FOR EACH ROW EXECUTE FUNCTION prevent_open_bill_item_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE order_items ALTER COLUMN product_id SET NOT NULL');
        DB::statement('ALTER TABLE order_items ALTER COLUMN product_variant_id SET NOT NULL');
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('is_equal_split_synthetic');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['equal_split_parent_bill_id']);
            $table->dropIndex(['equal_split_parent_bill_id']);
            $table->dropColumn('equal_split_parent_bill_id');
        });
        DB::statement('ALTER TABLE open_bills DROP CONSTRAINT IF EXISTS open_bills_equal_split_shape_check');
        DB::statement('ALTER TABLE open_bills DROP CONSTRAINT IF EXISTS open_bills_terminal_state_check');
        DB::statement('ALTER TABLE open_bills DROP CONSTRAINT IF EXISTS open_bills_status_check');
        DB::statement(
            "ALTER TABLE open_bills ADD CONSTRAINT open_bills_status_check
             CHECK (status IN ('open', 'settled', 'cancelled', 'merged'))"
        );
        Schema::table('open_bills', function (Blueprint $table) {
            $table->dropForeign(['equal_split_parent_bill_id']);
            $table->dropColumn([
                'equal_split_parent_bill_id', 'equal_split_index', 'equal_split_count',
                'equal_split_allocated_subtotal', 'equal_split_allocated_service_charge',
                'equal_split_allocated_item_tax', 'equal_split_allocated_service_charge_tax',
                'equal_split_allocated_tax', 'equal_split_allocated_rounding',
                'equal_split_allocated_grand_total',
            ]);
        });
        DB::statement('ALTER TABLE open_bill_item_materials DROP CONSTRAINT IF EXISTS open_bill_item_materials_release_check');
        DB::statement(
            "ALTER TABLE open_bill_item_materials ADD CONSTRAINT open_bill_item_materials_release_check CHECK (
                (released_at IS NULL AND release_reason IS NULL)
                OR (released_at IS NOT NULL AND release_reason IN ('item_voided','bill_cancelled','bill_force_cancelled','bill_settled'))
            )"
        );
        Schema::table('open_bill_items', function (Blueprint $table) {
            $table->dropForeign(['split_from_item_id']);
            $table->dropColumn('split_from_item_id');
        });
        DB::statement('ALTER TABLE open_bill_items DROP CONSTRAINT IF EXISTS open_bill_items_status_check');
        DB::statement("ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_status_check CHECK (status IN ('draft', 'fired', 'voided'))");
    }
};
