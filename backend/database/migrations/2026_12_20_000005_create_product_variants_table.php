<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sellable variants of a product. Every product keeps at least one
     * variant (its default); prices, availability and recipes anchor here.
     * `sku` is unique permanently, including soft-deleted rows.
     */
    public function up(): void
    {
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('sku', 100)->unique();
            $table->string('name', 100);
            $table->decimal('default_price', 18, 2);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index('product_id');
            $table->index('sort_order');
        });

        DB::statement(
            'ALTER TABLE product_variants ADD CONSTRAINT product_variants_default_price_check
             CHECK (default_price >= 0)'
        );

        // At most one live default variant per product. The index is partial
        // because PostgreSQL cannot defer a unique constraint.
        DB::statement(
            'CREATE UNIQUE INDEX product_variants_default_unique
             ON product_variants (product_id) WHERE is_default = true AND deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variants');
    }
};
