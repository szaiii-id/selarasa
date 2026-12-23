<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Open Bill policy per outlet (PRD-SR-OBL-001).
     */
    public function up(): void
    {
        Schema::create('outlet_dining_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->unique()->constrained('outlets')->restrictOnDelete();
            $table->boolean('enforce_stock_soft_check')->default(true);
            $table->boolean('require_pin_for_reprint')->default(false);
            $table->boolean('allow_hold_without_table')->default(true);
            $table->integer('version')->default(0);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        DB::statement(
            'ALTER TABLE outlet_dining_settings ADD CONSTRAINT outlet_dining_settings_version_check CHECK (version >= 0)'
        );

        foreach (DB::table('outlets')->pluck('id') as $outletId) {
            DB::table('outlet_dining_settings')->updateOrInsert(
                ['outlet_id' => $outletId],
                [
                    'enforce_stock_soft_check' => true,
                    'require_pin_for_reprint' => false,
                    'allow_hold_without_table' => true,
                    'version' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_dining_settings');
    }
};
