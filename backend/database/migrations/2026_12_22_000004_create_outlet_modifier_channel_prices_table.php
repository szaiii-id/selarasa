<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Explicit modifier option delta per outlet and sales channel.
     *
     * Like variant prices, a missing row means the option has no price on
     * that channel - never a fallback to outlet_modifier_options.price_delta.
     */
    public function up(): void
    {
        Schema::create('outlet_modifier_channel_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('modifier_option_id')->constrained('modifier_options')->restrictOnDelete();
            $table->foreignId('sales_channel_id')->constrained('sales_channels')->restrictOnDelete();
            $table->decimal('price_delta', 18, 2);
            $table->boolean('is_available_on_channel')->default(true);
            $table->string('unavailable_reason', 255)->nullable();
            $table->integer('version')->default(0);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['outlet_id', 'modifier_option_id', 'sales_channel_id']);
            $table->index(['outlet_id', 'sales_channel_id', 'is_available_on_channel']);
        });

        DB::statement(
            'ALTER TABLE outlet_modifier_channel_prices ADD CONSTRAINT outlet_modifier_channel_prices_price_delta_check
             CHECK (price_delta >= 0)'
        );

        DB::statement(
            'ALTER TABLE outlet_modifier_channel_prices ADD CONSTRAINT outlet_modifier_channel_prices_version_check
             CHECK (version >= 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_modifier_channel_prices');
    }
};
