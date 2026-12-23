<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Open bill lines (PRD-SR-OBL-001).
     *
     * Draft lines are editable; fired lines lock price, quantity and round.
     * A PostgreSQL trigger enforces that at the database level.
     */
    public function up(): void
    {
        Schema::create('open_bill_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('open_bill_id')->constrained('open_bills')->restrictOnDelete();
            $table->foreignId('origin_bill_id')->constrained('open_bills')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();

            $table->string('product_name_snapshot', 150);
            $table->string('variant_name_snapshot', 150);
            $table->string('sku_snapshot', 64);
            $table->integer('quantity');
            $table->decimal('unit_price_snapshot', 18, 2);
            $table->decimal('modifiers_unit_total_snapshot', 18, 2)->default(0);
            $table->decimal('line_subtotal_snapshot', 18, 2);
            $table->string('notes', 255)->nullable();

            $table->string('status', 16)->default('draft');
            $table->integer('round_no')->nullable();
            $table->timestamp('fired_at', 6)->nullable();
            $table->foreignUuid('fired_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at', 6)->nullable();
            $table->foreignUuid('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignUuid('void_approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['open_bill_id', 'status']);
        });

        DB::statement(
            "ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_status_check
             CHECK (status IN ('draft', 'fired', 'voided'))"
        );
        DB::statement('ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_quantity_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_price_check CHECK (unit_price_snapshot >= 0)');
        DB::statement('ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_subtotal_check CHECK (line_subtotal_snapshot >= 0)');
        DB::statement('ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_round_check CHECK (round_no IS NULL OR round_no >= 0)');
        DB::statement(
            "ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_fired_shape_check CHECK (
                (status = 'draft' AND round_no IS NULL AND fired_at IS NULL)
                OR (status IN ('fired', 'voided') AND round_no IS NOT NULL AND fired_at IS NOT NULL)
            )"
        );
        DB::statement(
            "ALTER TABLE open_bill_items ADD CONSTRAINT open_bill_items_voided_shape_check CHECK (
                (status <> 'voided') OR (voided_at IS NOT NULL AND void_reason IS NOT NULL)
            )"
        );

        DB::statement(
            "CREATE INDEX open_bill_items_fired_variant_index
             ON open_bill_items (product_variant_id)
             WHERE status = 'fired'"
        );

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
                       OR NEW.product_variant_id <> OLD.product_variant_id THEN
                        RAISE EXCEPTION 'open_bill_items: prices and quantities are locked at fire time'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF OLD.status = 'fired' AND NEW.status = 'voided' THEN
                    IF NEW.quantity <> OLD.quantity
                       OR NEW.unit_price_snapshot <> OLD.unit_price_snapshot
                       OR NEW.line_subtotal_snapshot <> OLD.line_subtotal_snapshot
                       OR NEW.round_no IS DISTINCT FROM OLD.round_no
                       OR NEW.open_bill_id <> OLD.open_bill_id THEN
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
                   AND NEW.round_no IS NOT DISTINCT FROM OLD.round_no THEN
                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'open_bill_items is immutable after fire: % is not allowed', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER open_bill_items_prevent_mutation
            BEFORE UPDATE OR DELETE ON open_bill_items
            FOR EACH ROW EXECUTE FUNCTION prevent_open_bill_item_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS open_bill_items_prevent_mutation ON open_bill_items;
            DROP FUNCTION IF EXISTS prevent_open_bill_item_mutation();
        SQL);

        Schema::dropIfExists('open_bill_items');
    }
};
