<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Material reservations written at fire time (PRD-SR-OBL-001 C4).
     *
     * The snapshot is always written, even when the soft-check is disabled.
     * Only released_at/release_reason may ever change (NULL -> value once).
     */
    public function up(): void
    {
        Schema::create('open_bill_item_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('open_bill_item_id')->constrained('open_bill_items')->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->decimal('reserved_qty', 18, 4);
            $table->timestamp('released_at', 6)->nullable();
            $table->string('release_reason', 32)->nullable();
            $table->timestamps();

            $table->index('open_bill_item_id');
        });

        DB::statement(
            'ALTER TABLE open_bill_item_materials ADD CONSTRAINT open_bill_item_materials_qty_check CHECK (reserved_qty > 0)'
        );
        DB::statement(
            "ALTER TABLE open_bill_item_materials ADD CONSTRAINT open_bill_item_materials_release_check CHECK (
                (released_at IS NULL AND release_reason IS NULL)
                OR (released_at IS NOT NULL AND release_reason IN ('item_voided','bill_cancelled','bill_force_cancelled','bill_settled'))
            )"
        );

        DB::statement(
            'CREATE INDEX open_bill_item_materials_active_index
             ON open_bill_item_materials (outlet_id, raw_material_id)
             WHERE released_at IS NULL'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_open_bill_item_material_mutation()
            RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'open_bill_item_materials is immutable: DELETE is not allowed'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NEW.raw_material_id <> OLD.raw_material_id
                   OR NEW.reserved_qty <> OLD.reserved_qty
                   OR NEW.open_bill_item_id <> OLD.open_bill_item_id
                   OR NEW.outlet_id <> OLD.outlet_id THEN
                    RAISE EXCEPTION 'open_bill_item_materials: only the release fields may change'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.released_at IS NOT NULL
                   AND (NEW.released_at IS DISTINCT FROM OLD.released_at
                        OR NEW.release_reason IS DISTINCT FROM OLD.release_reason) THEN
                    RAISE EXCEPTION 'open_bill_item_materials: a release is final'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER open_bill_item_materials_prevent_mutation
            BEFORE UPDATE OR DELETE ON open_bill_item_materials
            FOR EACH ROW EXECUTE FUNCTION prevent_open_bill_item_material_mutation();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS open_bill_item_materials_prevent_mutation ON open_bill_item_materials;
            DROP FUNCTION IF EXISTS prevent_open_bill_item_material_mutation();
        SQL);

        Schema::dropIfExists('open_bill_item_materials');
    }
};
