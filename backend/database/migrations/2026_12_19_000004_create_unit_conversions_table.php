<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conversion graph between units.
     *
     * A row with `ingredient_id = NULL` is a global rule (e.g. 1 KG = 1000 G);
     * a row bound to a raw material overrides/extends the global graph for
     * that ingredient (e.g. 1 KOTAK = 500 G of flour).
     */
    public function up(): void
    {
        Schema::create('unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ingredient_id')->nullable()->constrained('raw_materials')->restrictOnDelete();
            $table->foreignId('from_unit_id')->constrained('units')->restrictOnDelete();
            $table->foreignId('to_unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('multiplier', 18, 4);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            // PostgreSQL does not index foreign keys automatically. The partial
            // unique indexes only lead with from_unit_id for global rows (their
            // leading column is ingredient_id for scoped rows), so both FK
            // columns get their own index for restrict-delete checks.
            $table->index(['from_unit_id'], 'unit_conversions_from_unit_id_index');
            $table->index(['to_unit_id'], 'unit_conversions_to_unit_id_index');
        });

        DB::statement(
            'ALTER TABLE unit_conversions ADD CONSTRAINT unit_conversions_multiplier_positive_check
             CHECK (multiplier > 0)'
        );

        DB::statement(
            'ALTER TABLE unit_conversions ADD CONSTRAINT unit_conversions_distinct_units_check
             CHECK (from_unit_id <> to_unit_id)'
        );

        // One global rule per ordered pair, but ingredient-specific rules may
        // shadow it (and each other only once per ingredient pair).
        DB::statement(
            'CREATE UNIQUE INDEX unit_conversions_global_pair_unique
             ON unit_conversions (from_unit_id, to_unit_id) WHERE ingredient_id IS NULL'
        );

        DB::statement(
            'CREATE UNIQUE INDEX unit_conversions_ingredient_pair_unique
             ON unit_conversions (ingredient_id, from_unit_id, to_unit_id) WHERE ingredient_id IS NOT NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_conversions');
    }
};
