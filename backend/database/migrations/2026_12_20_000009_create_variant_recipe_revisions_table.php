<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only snapshot of every recipe change. A revision keeps the full
     * item list as JSONB so historical cost can be recomputed even after the
     * live recipe rows move on. The (product_variant_id, version) pair is the
     * identity the engine uses to bump product_variants.recipe_version.
     */
    public function up(): void
    {
        Schema::create('variant_recipe_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->integer('version');
            $table->string('change_type', 20);
            $table->text('reason')->nullable();
            $table->foreignId('source_variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            $table->integer('source_version')->nullable();
            $table->jsonb('items_snapshot');
            $table->foreignUuid('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');

            $table->unique(['product_variant_id', 'version']);
        });

        DB::statement(
            'ALTER TABLE variant_recipe_revisions ADD CONSTRAINT variant_recipe_revisions_version_check
             CHECK (version > 0)'
        );

        DB::statement(
            "ALTER TABLE variant_recipe_revisions ADD CONSTRAINT variant_recipe_revisions_change_type_check
             CHECK (change_type IN ('create', 'update', 'copy', 'clear'))"
        );

        DB::statement(
            'CREATE INDEX variant_recipe_revisions_variant_created_index
             ON variant_recipe_revisions (product_variant_id, created_at DESC)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('variant_recipe_revisions');
    }
};
