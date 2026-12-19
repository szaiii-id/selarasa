<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Canonical units the legacy `raw_materials.unit` strings are mapped to.
     *
     * @var array<string, array{name: string, dimension: string}>
     */
    private const UNITS = [
        'G' => ['name' => 'Gram', 'dimension' => 'mass'],
        'KG' => ['name' => 'Kilogram', 'dimension' => 'mass'],
        'ML' => ['name' => 'Mililiter', 'dimension' => 'volume'],
        'L' => ['name' => 'Liter', 'dimension' => 'volume'],
        'PCS' => ['name' => 'Pieces', 'dimension' => 'count'],
        'KOTAK' => ['name' => 'Kotak', 'dimension' => 'packaging'],
        'KARTON' => ['name' => 'Karton', 'dimension' => 'packaging'],
        'KALENG' => ['name' => 'Kaleng', 'dimension' => 'packaging'],
    ];

    /**
     * Common legacy spellings, keyed lowercase.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'g' => 'G', 'gr' => 'G', 'gram' => 'G', 'grams' => 'G',
        'kg' => 'KG', 'kgs' => 'KG', 'kilogram' => 'KG', 'kilograms' => 'KG',
        'ml' => 'ML', 'mililiter' => 'ML', 'milliliter' => 'ML', 'mililitre' => 'ML',
        'l' => 'L', 'lt' => 'L', 'liter' => 'L', 'litre' => 'L', 'liters' => 'L',
        'pcs' => 'PCS', 'pc' => 'PCS', 'piece' => 'PCS', 'pieces' => 'PCS', 'unit' => 'PCS', 'buah' => 'PCS',
        'kotak' => 'KOTAK', 'box' => 'KOTAK', 'dus' => 'KOTAK',
        'karton' => 'KARTON', 'carton' => 'KARTON',
        'kaleng' => 'KALENG', 'can' => 'KALENG', 'tin' => 'KALENG',
    ];

    /**
     * Add the unit references to raw materials and backfill them from the
     * legacy free-text `unit` column. The legacy column is kept (deprecated)
     * until the last slice so the API contract does not change.
     */
    public function up(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->foreignId('base_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->foreignId('default_purchase_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->foreignId('default_recipe_unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('yield_percent', 5, 2)->default(100.00);

            // PostgreSQL does not index foreign keys automatically.
            $table->index('base_unit_id', 'raw_materials_base_unit_id_index');
            $table->index('default_purchase_unit_id', 'raw_materials_default_purchase_unit_id_index');
            $table->index('default_recipe_unit_id', 'raw_materials_default_recipe_unit_id_index');
        });

        DB::statement(
            'ALTER TABLE raw_materials ADD CONSTRAINT raw_materials_yield_percent_check
             CHECK (yield_percent > 0 AND yield_percent <= 100)'
        );

        $this->backfillBaseUnits();
    }

    public function down(): void
    {
        Schema::table('raw_materials', function (Blueprint $table) {
            $table->dropForeign(['base_unit_id']);
            $table->dropForeign(['default_purchase_unit_id']);
            $table->dropForeign(['default_recipe_unit_id']);

            $table->dropIndex('raw_materials_base_unit_id_index');
            $table->dropIndex('raw_materials_default_purchase_unit_id_index');
            $table->dropIndex('raw_materials_default_recipe_unit_id_index');

            $table->dropColumn([
                'base_unit_id',
                'default_purchase_unit_id',
                'default_recipe_unit_id',
                'yield_percent',
            ]);
        });
    }

    /**
     * Map every material's legacy unit to a units row, creating the missing
     * canonical units (or a count unit for genuinely unknown ones).
     */
    private function backfillBaseUnits(): void
    {
        DB::table('raw_materials')
            ->select(['id', 'sku', 'unit'])
            ->orderBy('id')
            ->chunkById(500, function (Collection $materials): void {
                foreach ($materials as $material) {
                    $legacy = trim((string) $material->unit);

                    if ($legacy === '') {
                        Log::warning('Raw material has an empty legacy unit; base_unit_id left empty.', [
                            'raw_material_id' => $material->id,
                            'sku' => $material->sku,
                        ]);

                        continue;
                    }

                    $unitId = $this->ensureUnit($this->resolveUnitCode($legacy), $legacy);

                    DB::table('raw_materials')
                        ->where('id', $material->id)
                        ->update(['base_unit_id' => $unitId]);
                }
            });
    }

    private function resolveUnitCode(string $legacy): string
    {
        return self::ALIASES[strtolower($legacy)] ?? strtoupper($legacy);
    }

    /**
     * Find or create the units row for a legacy unit string.
     */
    private function ensureUnit(string $code, string $legacy): int
    {
        $existingId = DB::table('units')->where('code', $code)->value('id');

        if ($existingId !== null) {
            return (int) $existingId;
        }

        $attributes = self::UNITS[$code] ?? null;

        $unitId = (int) DB::table('units')->insertGetId([
            'code' => $code,
            'name' => $attributes['name'] ?? ucfirst($legacy),
            'dimension' => $attributes['dimension'] ?? 'count',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($attributes === null) {
            Log::warning('Unknown legacy unit created as a count unit.', [
                'legacy_unit' => $legacy,
                'unit_code' => $code,
                'unit_id' => $unitId,
            ]);
        }

        return $unitId;
    }
};
