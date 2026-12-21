<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Global modifier options. `default_price_delta` is only a template copied
     * into each outlet's setting row when the option is created; reads never
     * fall back to it. `version` guards option updates and the replace-all
     * recipe-rule write behind an expected_version check.
     */
    public function up(): void
    {
        Schema::create('modifier_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('modifier_group_id')->constrained('modifier_groups')->restrictOnDelete();
            $table->string('name', 100);
            $table->decimal('default_price_delta', 18, 2)->default(0);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index('modifier_group_id');
            $table->index('sort_order');
        });

        DB::statement(
            'ALTER TABLE modifier_options ADD CONSTRAINT modifier_options_default_price_delta_check
             CHECK (default_price_delta >= 0)'
        );

        DB::statement(
            'ALTER TABLE modifier_options ADD CONSTRAINT modifier_options_version_check
             CHECK (version >= 0)'
        );

        // Option names are unique case-insensitively within a group among
        // live rows only; a soft-deleted option releases its name.
        DB::statement(
            'CREATE UNIQUE INDEX modifier_options_group_name_lower_unique
             ON modifier_options (modifier_group_id, lower(name)) WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('modifier_options');
    }
};
