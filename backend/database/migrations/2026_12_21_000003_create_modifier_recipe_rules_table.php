<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Recipe rules of a modifier option. Each rule changes one target raw
     * material of the variant recipe:
     *
     * - REMOVE:  no replacement, quantity or unit
     * - REPLACE: replacement required and different from the target; either
     *            inherit the target quantity (qty and unit null) or provide
     *            both quantity and unit
     * - SCALE:   positive quantity, no unit or replacement
     * - ADD:     positive quantity and unit, no replacement
     *
     * A target material may appear at most once per option; conflicts between
     * options are resolved by the recipe resolver.
     */
    public function up(): void
    {
        Schema::create('modifier_recipe_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('modifier_option_id')->constrained('modifier_options')->restrictOnDelete();
            $table->string('action', 20);
            $table->foreignId('target_raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->foreignId('replacement_raw_material_id')->nullable()->constrained('raw_materials')->restrictOnDelete();
            $table->decimal('qty', 18, 4)->nullable();
            $table->foreignId('unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['modifier_option_id', 'target_raw_material_id']);
            $table->index('target_raw_material_id');
            $table->index('replacement_raw_material_id');
            $table->index('unit_id');
        });

        DB::statement(
            "ALTER TABLE modifier_recipe_rules ADD CONSTRAINT modifier_recipe_rules_action_check
             CHECK (action IN ('REMOVE', 'REPLACE', 'SCALE', 'ADD'))"
        );

        DB::statement(
            'ALTER TABLE modifier_recipe_rules ADD CONSTRAINT modifier_recipe_rules_qty_positive_check
             CHECK (qty IS NULL OR qty > 0)'
        );

        DB::statement(
            "ALTER TABLE modifier_recipe_rules ADD CONSTRAINT modifier_recipe_rules_shape_check
             CHECK (
                 (action = 'REMOVE'
                     AND replacement_raw_material_id IS NULL
                     AND qty IS NULL
                     AND unit_id IS NULL)
                 OR (action = 'REPLACE'
                     AND replacement_raw_material_id IS NOT NULL
                     AND replacement_raw_material_id <> target_raw_material_id
                     AND ((qty IS NULL AND unit_id IS NULL)
                          OR (qty IS NOT NULL AND unit_id IS NOT NULL)))
                 OR (action = 'SCALE'
                     AND replacement_raw_material_id IS NULL
                     AND qty IS NOT NULL
                     AND unit_id IS NULL)
                 OR (action = 'ADD'
                     AND replacement_raw_material_id IS NULL
                     AND qty IS NOT NULL
                     AND unit_id IS NOT NULL)
             )"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('modifier_recipe_rules');
    }
};
