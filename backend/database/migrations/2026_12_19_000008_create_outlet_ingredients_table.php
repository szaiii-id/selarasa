<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-outlet balance and valuation of every raw material.
     *
     * `stock_qty` is the source of truth going forward; during the transition
     * `raw_materials.current_stock` is dual-written with the same value.
     * `wac_unit_cost` and `inventory_value` hold the Moving WAC state.
     */
    public function up(): void
    {
        Schema::create('outlet_ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->restrictOnDelete();
            $table->foreignId('raw_material_id')->constrained('raw_materials')->restrictOnDelete();

            $table->decimal('stock_qty', 18, 4)->default(0);
            $table->decimal('minimum_stock', 18, 4)->default(0);
            $table->decimal('wac_unit_cost', 18, 4)->default(0);
            $table->decimal('inventory_value', 18, 4)->default(0);
            $table->boolean('needs_cost_baseline')->default(false);

            $table->timestamps();

            $table->unique(['outlet_id', 'raw_material_id'], 'outlet_ingredients_outlet_material_unique');

            // PostgreSQL does not index foreign keys automatically.
            $table->index('raw_material_id', 'outlet_ingredients_raw_material_id_index');
        });

        DB::statement(
            'ALTER TABLE outlet_ingredients ADD CONSTRAINT outlet_ingredients_stock_non_negative_check
             CHECK (stock_qty >= 0)'
        );

        DB::statement(
            'ALTER TABLE outlet_ingredients ADD CONSTRAINT outlet_ingredients_minimum_non_negative_check
             CHECK (minimum_stock >= 0)'
        );

        DB::statement(
            'ALTER TABLE outlet_ingredients ADD CONSTRAINT outlet_ingredients_wac_non_negative_check
             CHECK (wac_unit_cost >= 0)'
        );

        DB::statement(
            'ALTER TABLE outlet_ingredients ADD CONSTRAINT outlet_ingredients_value_non_negative_check
             CHECK (inventory_value >= 0)'
        );

        $this->backfillFromRawMaterials();
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_ingredients');
    }

    /**
     * Seed the balance of the default outlet from the legacy stock columns.
     * Existing stock has no cost history, so its value stays 0 and it is
     * flagged as needing a cost baseline.
     */
    private function backfillFromRawMaterials(): void
    {
        $outletId = DB::table('outlets')->where('code', 'OUTLET-01')->value('id');

        if ($outletId === null) {
            return;
        }

        DB::table('raw_materials')
            ->select(['id', 'current_stock', 'minimum_stock'])
            ->orderBy('id')
            ->chunkById(500, function ($materials) use ($outletId): void {
                $now = now();
                $rows = [];

                foreach ($materials as $material) {
                    $stock = (string) $material->current_stock;

                    $rows[] = [
                        'outlet_id' => $outletId,
                        'raw_material_id' => $material->id,
                        'stock_qty' => $stock,
                        'minimum_stock' => (string) $material->minimum_stock,
                        'wac_unit_cost' => 0,
                        'inventory_value' => 0,
                        'needs_cost_baseline' => bccomp($stock, '0', 4) > 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('outlet_ingredients')->insertOrIgnore($rows);
                }
            });
    }
};
