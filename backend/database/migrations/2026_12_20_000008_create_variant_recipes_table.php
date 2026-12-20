<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Current recipe lines of a product variant. The recipe is global (ADR
     * 0003): one line per raw material, expressed in a canonical unit.
     */
    public function up(): void
    {
        Schema::create('variant_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->decimal('net_qty', 18, 4);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['product_variant_id', 'raw_material_id']);

            // PostgreSQL does not index foreign keys automatically.
            $table->index('raw_material_id');
            $table->index('unit_id');
            $table->index(['product_variant_id', 'sort_order']);
        });

        DB::statement(
            'ALTER TABLE variant_recipes ADD CONSTRAINT variant_recipes_net_qty_check
             CHECK (net_qty > 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('variant_recipes');
    }
};
