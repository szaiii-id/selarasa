<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menu products (HQ master data). `sku` is unique permanently, while the
     * display name is unique case-insensitively only among live rows, so a
     * soft-deleted product releases its name but never its SKU.
     */
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->constrained('product_categories')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('sku', 100)->unique();
            $table->string('stock_mode', 20)->default('none');
            $table->boolean('is_taxable')->default(true);
            $table->boolean('is_service_chargeable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // PostgreSQL does not index foreign keys automatically.
            $table->index('category_id');
            $table->index('sort_order');
        });

        DB::statement(
            "ALTER TABLE products ADD CONSTRAINT products_stock_mode_check
             CHECK (stock_mode IN ('recipe', 'direct', 'none'))"
        );

        // Product names are unique case-insensitively among live rows only.
        DB::statement(
            'CREATE UNIQUE INDEX products_name_lower_unique ON products (lower(name)) WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
