<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dining areas per outlet (PRD-SR-OBL-001).
     */
    public function up(): void
    {
        Schema::create('dining_areas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->string('name', 64);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(0);
            $table->timestamps();

            $table->unique(['outlet_id', 'name']);
            $table->index(['outlet_id', 'sort_order']);
        });

        DB::statement('ALTER TABLE dining_areas ADD CONSTRAINT dining_areas_version_check CHECK (version >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_areas');
    }
};
