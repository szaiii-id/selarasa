<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Global modifier groups (HQ master data) such as "Pilihan Susu" or
     * "Level Gula". Required state is derived from min_select: a group is
     * required when its effective minimum is at least 1, so there is no
     * separate is_required column to drift out of sync.
     */
    public function up(): void
    {
        Schema::create('modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('selection_type', 20)->default('single');
            $table->integer('min_select')->default(0);
            $table->integer('max_select')->default(1);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index('sort_order');
        });

        DB::statement(
            "ALTER TABLE modifier_groups ADD CONSTRAINT modifier_groups_selection_type_check
             CHECK (selection_type IN ('single', 'multiple'))"
        );

        DB::statement(
            'ALTER TABLE modifier_groups ADD CONSTRAINT modifier_groups_select_range_check
             CHECK (min_select >= 0 AND max_select >= min_select)'
        );

        DB::statement(
            "ALTER TABLE modifier_groups ADD CONSTRAINT modifier_groups_single_max_check
             CHECK (selection_type <> 'single' OR max_select <= 1)"
        );

        DB::statement(
            'ALTER TABLE modifier_groups ADD CONSTRAINT modifier_groups_version_check
             CHECK (version >= 0)'
        );

        // Group names are unique case-insensitively among live rows only, so
        // a soft-deleted group releases its name.
        DB::statement(
            'CREATE UNIQUE INDEX modifier_groups_name_lower_unique
             ON modifier_groups (lower(name)) WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('modifier_groups');
    }
};
