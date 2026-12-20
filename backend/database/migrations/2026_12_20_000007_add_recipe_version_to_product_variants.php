<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Monotonic recipe revision counter of a variant. It starts at 0 (no
     * revision yet) and is bumped together with every variant_recipe_revisions
     * row, so a snapshot always knows which recipe version it captured.
     */
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->integer('recipe_version')->default(0);
        });

        DB::statement(
            'ALTER TABLE product_variants ADD CONSTRAINT product_variants_recipe_version_check
             CHECK (recipe_version >= 0)'
        );
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('recipe_version');
        });
    }
};
