<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Modifier snapshots of open bill lines (PRD-SR-OBL-001).
     *
     * FK is RESTRICT: the service deletes modifiers before deleting a draft
     * item, so a fired item's modifiers can never disappear.
     */
    public function up(): void
    {
        Schema::create('open_bill_item_modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('open_bill_item_id')->constrained('open_bill_items')->restrictOnDelete();
            $table->foreignId('modifier_group_id')->constrained('modifier_groups')->restrictOnDelete();
            $table->foreignId('modifier_option_id')->constrained('modifier_options')->restrictOnDelete();
            $table->string('group_name_snapshot', 100);
            $table->string('option_name_snapshot', 100);
            $table->decimal('price_delta_snapshot', 18, 2)->default(0);
            $table->timestamp('created_at')->useCurrent();

            $table->index('open_bill_item_id');
        });

        DB::statement(
            'ALTER TABLE open_bill_item_modifiers ADD CONSTRAINT open_bill_item_modifiers_price_check CHECK (price_delta_snapshot >= 0)'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_open_bill_item_modifier_mutation()
            RETURNS trigger AS $$
            DECLARE
                item_status varchar(16);
            BEGIN
                SELECT status INTO item_status FROM open_bill_items WHERE id = OLD.open_bill_item_id;

                IF item_status IS DISTINCT FROM 'draft' THEN
                    RAISE EXCEPTION 'open_bill_item_modifiers is immutable after fire: % is not allowed', TG_OP
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER open_bill_item_modifiers_prevent_mutation
            BEFORE UPDATE OR DELETE ON open_bill_item_modifiers
            FOR EACH ROW EXECUTE FUNCTION prevent_open_bill_item_modifier_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS open_bill_item_modifiers_prevent_mutation ON open_bill_item_modifiers;
            DROP FUNCTION IF EXISTS prevent_open_bill_item_modifier_mutation();
        SQL);

        Schema::dropIfExists('open_bill_item_modifiers');
    }
};
