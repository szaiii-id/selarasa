<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-outlet price and availability for a sellable variant.
     *
     * `price` is explicit and NOT NULL: `product_variants.default_price` is
     * only a template used when the row is seeded, never a read fallback.
     */
    public function up(): void
    {
        Schema::create('outlet_product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->decimal('price', 18, 2);
            $table->boolean('is_available')->default(true);
            $table->string('unavailable_reason', 255)->nullable();
            $table->timestamps();

            // One setting per outlet and variant; the composite index also
            // serves lookups by outlet.
            $table->unique(['outlet_id', 'product_variant_id']);
            // PostgreSQL does not index FK columns automatically.
            $table->index('product_variant_id');
        });

        DB::statement(
            'ALTER TABLE outlet_product_variants ADD CONSTRAINT outlet_product_variants_price_check
             CHECK (price >= 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_product_variants');
    }
};
