<?php

declare(strict_types=1);

namespace App\Services\Recipe;

use App\Exceptions\RecipeInUseException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Services\UnitConversionService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cross-module protection for live recipes.
 *
 * Every master-data write that could invalidate a recipe (deactivating or
 * deleting a raw material, changing its base unit, removing a unit or a
 * conversion edge, changing a product's stock mode) asks this guard first.
 * It answers with a 409 that lists the affected product variants.
 *
 * Stateless: nothing is cached between calls, so it is safe under Octane.
 * Each check runs in a database transaction and locks its subject rows and
 * the affected variant rows in ascending id order before re-reading them.
 */
final class RecipeUsageGuard
{
    public function __construct(
        private readonly UnitConversionService $unitConversionService,
    ) {}

    // ==========================================
    // RAW MATERIAL
    // ==========================================

    public function assertRawMaterialCanBeDeactivated(RawMaterial $material): void
    {
        $this->assertRawMaterialUnused($material, 'dinonaktifkan');
    }

    public function assertRawMaterialCanBeDeleted(RawMaterial $material): void
    {
        $this->assertRawMaterialUnused($material, 'dihapus');
    }

    public function assertRawMaterialBaseUnitCanChange(RawMaterial $material): void
    {
        $this->rejectWhenUsed(
            function () use ($material): array {
                RawMaterial::query()->whereKey($material->id)->lockForUpdate()->first();

                return $this->variantsMatching(
                    static function (Builder $query) use ($material): void {
                        $query->where('variant_recipes.raw_material_id', $material->id);
                    }
                );
            },
            static fn (array $variants): RecipeInUseException => RecipeInUseException::baseUnitChange($variants),
        );
    }

    // ==========================================
    // UNIT
    // ==========================================

    public function assertUnitCanBeDeleted(Unit $unit): void
    {
        $this->assertUnitUnused($unit, 'dihapus');
    }

    public function assertUnitCanBeDeactivated(Unit $unit): void
    {
        $this->assertUnitUnused($unit, 'dinonaktifkan');
    }

    // ==========================================
    // UNIT CONVERSION
    // ==========================================

    /**
     * Removing an inactive edge cannot change any path, so it is allowed
     * without touching the recipe graph.
     */
    public function assertConversionCanBeRemoved(UnitConversion $conversion): void
    {
        if (! $conversion->is_active) {
            return;
        }

        $this->rejectWhenUsed(
            function () use ($conversion): array {
                Unit::query()
                    ->whereIn('id', [$conversion->from_unit_id, $conversion->to_unit_id])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                UnitConversion::query()->whereKey($conversion->id)->lockForUpdate()->first();

                return $this->variantsBrokenByConversionRemoval($conversion);
            },
            static fn (array $variants): RecipeInUseException => RecipeInUseException::conversionInUse($variants),
        );
    }

    // ==========================================
    // STOCK MODE (edge 15)
    // ==========================================

    public function assertStockModeCanChange(Product $product, string $newMode): void
    {
        if ($newMode === (string) $product->stock_mode) {
            return;
        }

        $this->rejectWhenUsed(
            function () use ($product, $newMode): array {
                $locked = Product::query()->whereKey($product->id)->lockForUpdate()->first();

                if (! $locked instanceof Product) {
                    return [];
                }

                return $this->variantsBlockingStockMode(
                    (int) $locked->id,
                    (string) $locked->stock_mode,
                    $newMode
                );
            },
            static fn (array $variants): RecipeInUseException => RecipeInUseException::stockModeChange($variants, $newMode),
        );
    }

    // ==========================================
    // INTERNALS
    // ==========================================

    /**
     * @param  'dinonaktifkan'|'dihapus'  $action
     */
    private function assertRawMaterialUnused(RawMaterial $material, string $action): void
    {
        $this->rejectWhenUsed(
            function () use ($material): array {
                RawMaterial::query()->whereKey($material->id)->lockForUpdate()->first();

                return $this->variantsMatching(
                    static function (Builder $query) use ($material): void {
                        $query->where('variant_recipes.raw_material_id', $material->id);
                    }
                );
            },
            static fn (array $variants): RecipeInUseException => RecipeInUseException::rawMaterialInUse($variants, $action),
        );
    }

    /**
     * @param  'dinonaktifkan'|'dihapus'  $action
     */
    private function assertUnitUnused(Unit $unit, string $action): void
    {
        $this->rejectWhenUsed(
            function () use ($unit): array {
                Unit::query()->whereKey($unit->id)->lockForUpdate()->first();

                return $this->variantsMatching(
                    static function (Builder $query) use ($unit): void {
                        $query->where('variant_recipes.unit_id', $unit->id);
                    }
                );
            },
            static fn (array $variants): RecipeInUseException => RecipeInUseException::unitInUse($variants, $action),
        );
    }

    /**
     * Run a usage check inside a transaction and fail with the prepared 409
     * when a live recipe is still affected after the variant rows are locked.
     *
     * The check locks its subject rows before reading. Variants are locked
     * afterwards, in ascending id order, and the check runs a second time so
     * a recipe committed in between cannot slip through.
     *
     * @param  callable(): array<int, array<string, mixed>>  $findAffected
     * @param  callable(array<int, array<string, mixed>>): RecipeInUseException  $failure
     */
    private function rejectWhenUsed(callable $findAffected, callable $failure): void
    {
        DB::transaction(function () use ($findAffected, $failure): void {
            $affected = $findAffected();

            $this->lockVariants(array_map(
                static fn (array $variant): int => (int) $variant['variant_id'],
                $affected
            ));

            $affected = $findAffected();

            if ($affected !== []) {
                throw $failure($affected);
            }
        });
    }

    /**
     * Lock the affected variants in ascending id order: recipe writes lock
     * their variant first, so this waits instead of deadlocking with them.
     *
     * @param  array<int, int>  $variantIds
     */
    private function lockVariants(array $variantIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $variantIds)));
        sort($ids);

        if ($ids === []) {
            return;
        }

        ProductVariant::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Live variants (variant and product not soft-deleted) whose recipe
     * lines match the constraint, unique and ordered by product then variant.
     *
     * @param  callable(Builder): void  $constraint
     * @return list<array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>
     */
    private function variantsMatching(callable $constraint): array
    {
        $query = DB::table('variant_recipes')
            ->join('product_variants', 'product_variants.id', '=', 'variant_recipes.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->orderBy('products.id')
            ->orderBy('product_variants.id')
            ->select([
                'products.id as product_id',
                'products.name as product_name',
                'product_variants.id as variant_id',
                'product_variants.sku as variant_sku',
                'product_variants.name as variant_name',
            ]);

        $constraint($query);

        $variants = [];

        foreach ($query->get() as $row) {
            $variant = $this->variantPayload((array) $row);
            $variants[$variant['variant_id']] = $variant;
        }

        return array_values($variants);
    }

    /**
     * Live variants whose recipe would lose its conversion path to the raw
     * material's base unit if the given edge were removed.
     *
     * @return list<array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>
     */
    private function variantsBrokenByConversionRemoval(UnitConversion $conversion): array
    {
        $lines = DB::table('variant_recipes')
            ->join('product_variants', 'product_variants.id', '=', 'variant_recipes.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('raw_materials', 'raw_materials.id', '=', 'variant_recipes.raw_material_id')
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->whereNotNull('raw_materials.base_unit_id')
            ->orderBy('products.id')
            ->orderBy('product_variants.id')
            ->get([
                'products.id as product_id',
                'products.name as product_name',
                'product_variants.id as variant_id',
                'product_variants.sku as variant_sku',
                'product_variants.name as variant_name',
                'variant_recipes.raw_material_id',
                'variant_recipes.unit_id',
                'raw_materials.base_unit_id',
            ]);

        $unitIds = [];

        foreach ($lines as $line) {
            $unitIds[(int) $line->unit_id] = true;
            $unitIds[(int) $line->base_unit_id] = true;
        }

        $units = Unit::query()->whereIn('id', array_keys($unitIds))->get()->keyBy('id');

        /** @var array<string, bool> $pathExists */
        $pathExists = [];

        $variants = [];

        foreach ($lines as $line) {
            $line = (array) $line;

            $from = $units->get((int) $line['unit_id']);
            $to = $units->get((int) $line['base_unit_id']);

            if (! $from instanceof Unit || ! $to instanceof Unit) {
                continue;
            }

            $key = $line['raw_material_id'].'|'.$line['unit_id'].'|'.$line['base_unit_id'];

            $pathExists[$key] ??= $this->unitConversionService->hasPathWithout(
                $from,
                $to,
                (int) $line['raw_material_id'],
                (int) $conversion->id,
            );

            if ($pathExists[$key]) {
                continue;
            }

            $variant = $this->variantPayload($line);
            $variants[$variant['variant_id']] = $variant;
        }

        return array_values($variants);
    }

    /**
     * Variants of one product whose line count satisfies the predicate.
     *
     * @param  callable(int): bool  $matches
     * @return list<array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>
     */
    private function variantsWithLines(int $productId, callable $matches): array
    {
        $rows = DB::table('variant_recipes')
            ->join('product_variants', 'product_variants.id', '=', 'variant_recipes.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.id', $productId)
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->groupBy(
                'products.id',
                'products.name',
                'product_variants.id',
                'product_variants.sku',
                'product_variants.name',
            )
            ->orderBy('product_variants.id')
            ->select([
                'products.id as product_id',
                'products.name as product_name',
                'product_variants.id as variant_id',
                'product_variants.sku as variant_sku',
                'product_variants.name as variant_name',
                DB::raw('count(*) as line_count'),
            ])
            ->get();

        $variants = [];

        foreach ($rows as $row) {
            $row = (array) $row;

            if (! $matches((int) $row['line_count'])) {
                continue;
            }

            $variants[] = $this->variantPayload($row);
        }

        return $variants;
    }

    /**
     * Edge 15: which stock mode transitions would orphan an active recipe.
     *
     * @return list<array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}>
     */
    private function variantsBlockingStockMode(int $productId, string $currentMode, string $newMode): array
    {
        if ($newMode === 'none') {
            return in_array($currentMode, ['recipe', 'direct'], true)
                ? $this->variantsWithLines($productId, static fn (int $count): bool => $count > 0)
                : [];
        }

        if ($currentMode === 'recipe' && $newMode === 'direct') {
            return $this->variantsWithLines($productId, static fn (int $count): bool => $count > 1);
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{product_id: int, product_name: string, variant_id: int, variant_sku: string, variant_name: string}
     */
    private function variantPayload(array $row): array
    {
        return [
            'product_id' => (int) $row['product_id'],
            'product_name' => (string) $row['product_name'],
            'variant_id' => (int) $row['variant_id'],
            'variant_sku' => (string) $row['variant_sku'],
            'variant_name' => (string) $row['variant_name'],
        ];
    }
}
