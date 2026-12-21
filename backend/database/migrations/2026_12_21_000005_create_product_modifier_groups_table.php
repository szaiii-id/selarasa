<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Attachment of a modifier group to a product, with optional per-product
     * selection overrides. Effective limits come from the override when set
     * and otherwise from the group (`min_select_override ?? min_select`).
     * Whether an override is valid for the group's selection_type is checked
     * in the application before writing.
     */
    public function up(): void
    {
        Schema::create('product_modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('modifier_group_id')->constrained('modifier_groups')->restrictOnDelete();
            $table->integer('min_select_override')->nullable();
            $table->integer('max_select_override')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'modifier_group_id']);
            $table->index('modifier_group_id');
            $table->index('sort_order');
        });

        DB::statement(
            'ALTER TABLE product_modifier_groups ADD CONSTRAINT product_modifier_groups_min_select_override_check
             CHECK (min_select_override IS NULL OR min_select_override >= 0)'
        );

        DB::statement(
            'ALTER TABLE product_modifier_groups ADD CONSTRAINT product_modifier_groups_max_select_override_check
             CHECK (max_select_override IS NULL OR max_select_override >= 0)'
        );

        DB::statement(
            'ALTER TABLE product_modifier_groups ADD CONSTRAINT product_modifier_groups_override_range_check
             CHECK (
                 min_select_override IS NULL
                 OR max_select_override IS NULL
                 OR max_select_override >= min_select_override
             )'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('product_modifier_groups');
    }
};
