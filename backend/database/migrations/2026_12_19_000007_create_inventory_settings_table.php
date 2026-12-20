<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Inventory configuration per outlet. The cost variance threshold drives
     * the purchase-price anomaly check (default 30 percent).
     */
    public function up(): void
    {
        Schema::create('inventory_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->unique()->constrained('outlets')->restrictOnDelete();
            $table->decimal('cost_variance_threshold_percent', 5, 2)->default(30.00);
            $table->timestamps();
        });

        DB::statement(
            'ALTER TABLE inventory_settings ADD CONSTRAINT inventory_settings_threshold_check
             CHECK (cost_variance_threshold_percent >= 0 AND cost_variance_threshold_percent <= 100)'
        );

        $outletId = DB::table('outlets')->where('code', 'OUTLET-01')->value('id');

        if ($outletId !== null) {
            DB::table('inventory_settings')->updateOrInsert(
                ['outlet_id' => $outletId],
                [
                    'cost_variance_threshold_percent' => 30.00,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_settings');
    }
};
