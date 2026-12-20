<?php

use App\Models\Outlet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalogue policy per outlet. The food cost target drives the recipe
     * pricing suggestions, so it is stored per outlet even though recipes are
     * global. The default outlet gets the standard 35 percent target.
     */
    public function up(): void
    {
        Schema::create('outlet_catalog_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->unique()->constrained('outlets')->restrictOnDelete();
            $table->decimal('target_food_cost_percent', 5, 2)->default(35.00);
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        DB::statement(
            'ALTER TABLE outlet_catalog_settings ADD CONSTRAINT outlet_catalog_settings_target_food_cost_check
             CHECK (target_food_cost_percent > 0 AND target_food_cost_percent <= 100)'
        );

        $outletId = Outlet::query()->where('code', config('outlet.default_code'))->value('id');

        if ($outletId !== null) {
            DB::table('outlet_catalog_settings')->updateOrInsert(
                ['outlet_id' => $outletId],
                [
                    'target_food_cost_percent' => 35.00,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        $outletId = Outlet::query()->where('code', config('outlet.default_code'))->value('id');

        if ($outletId !== null) {
            DB::table('outlet_catalog_settings')->where('outlet_id', $outletId)->delete();
        }

        Schema::dropIfExists('outlet_catalog_settings');
    }
};
