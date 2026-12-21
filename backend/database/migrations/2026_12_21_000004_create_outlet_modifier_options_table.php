<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-outlet price delta and availability of a modifier option.
     *
     * `price_delta` is explicit and NOT NULL: `modifier_options.default_price_delta`
     * is only a template used when the row is seeded, never a read fallback.
     * A missing row means the option is not available at that outlet.
     */
    public function up(): void
    {
        Schema::create('outlet_modifier_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('modifier_option_id')->constrained('modifier_options')->restrictOnDelete();
            $table->decimal('price_delta', 18, 2);
            $table->boolean('is_available')->default(true);
            $table->string('unavailable_reason', 255)->nullable();
            $table->timestamps();

            // One setting per outlet and option; the composite index also
            // serves lookups by outlet.
            $table->unique(['outlet_id', 'modifier_option_id']);
            // PostgreSQL does not index FK columns automatically.
            $table->index('modifier_option_id');
        });

        DB::statement(
            'ALTER TABLE outlet_modifier_options ADD CONSTRAINT outlet_modifier_options_price_delta_check
             CHECK (price_delta >= 0)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_modifier_options');
    }
};
