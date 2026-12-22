<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Explicit variant price per outlet and sales channel.
     *
     * There is no COALESCE fallback to outlet_product_variants.price: a
     * missing row means the variant has no price on that channel.
     */
    public function up(): void
    {
        Schema::create('outlet_variant_channel_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->foreignId('sales_channel_id')->constrained('sales_channels')->restrictOnDelete();
            $table->decimal('price', 18, 2);
            $table->boolean('is_available_on_channel')->default(true);
            $table->string('unavailable_reason', 255)->nullable();
            $table->integer('version')->default(0);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['outlet_id', 'product_variant_id', 'sales_channel_id']);
            $table->index(['outlet_id', 'sales_channel_id', 'is_available_on_channel']);
        });

        DB::statement(
            'ALTER TABLE outlet_variant_channel_prices ADD CONSTRAINT outlet_variant_channel_prices_price_check
             CHECK (price >= 0)'
        );

        DB::statement(
            'ALTER TABLE outlet_variant_channel_prices ADD CONSTRAINT outlet_variant_channel_prices_version_check
             CHECK (version >= 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_variant_channel_prices');
    }
};
