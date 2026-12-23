<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dining tables per area (PRD-SR-OBL-001).
     *
     * Availability is derived from open_bills, never stored here.
     */
    public function up(): void
    {
        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('dining_area_id')->constrained('dining_areas')->restrictOnDelete();
            $table->string('code', 24);
            $table->string('name', 64);
            $table->integer('capacity')->default(4);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(0);
            $table->timestamps();

            $table->unique(['outlet_id', 'code']);
            $table->index(['outlet_id', 'dining_area_id', 'sort_order']);
        });

        DB::statement('ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_capacity_check CHECK (capacity >= 1)');
        DB::statement('ALTER TABLE dining_tables ADD CONSTRAINT dining_tables_version_check CHECK (version >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_tables');
    }
};
