<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Master data for measurement units.
     *
     * `dimension` groups units that are physically convertible to each other
     * (mass, volume, count, packaging). Cross-dimension conversions are only
     * allowed for ingredient-specific packaging rules, enforced in the
     * application layer, while the database guarantees a known dimension.
     */
    public function up(): void
    {
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->string('dimension', 20);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::statement(
            "ALTER TABLE units ADD CONSTRAINT units_dimension_check
             CHECK (dimension IN ('mass', 'volume', 'count', 'packaging'))"
        );

        DB::statement(
            'ALTER TABLE units ADD CONSTRAINT units_code_uppercase_check
             CHECK (code <> \'\' AND code = upper(code))'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
    }
};
