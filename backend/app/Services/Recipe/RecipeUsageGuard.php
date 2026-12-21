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
 * Each check runs in a database transaction.
 *
 * Global lock order for every writer (ascending ids within each table):
 * modifier_groups -> modifier_options -> products -> product_variants ->
 * raw_materials -> units -> unit_conversions.
 *
 * Raw material, unit and conversion guards never lock their subject first.
 * They pre-read the affected variants without any lock, lock those variant
 * rows in ascending id order, then lock their subject row(s) in global
 * order and re-check. A variant first seen by the re-check is never locked:
 * it is reported in the 409 instead, so the guard cannot deadlock by taking
 * a variant lock after the subject. The stock-mode guard stays product-first
 * (products -> product_variants), matching ProductVariantService.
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
            fn (): array => $this->variantsMatching(
                static function (Builder $query) use ($material): void {
                    $query->where('variant_recipes.raw_material_id', $material->id);
                }
            ),
            static function () use ($material): void {
                RawMaterial::query()->whereKey($material->id)->lockForUpdate()->first();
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
            fn (): array => $this->variantsBrokenByConversionRemoval($conversion),
            function () use ($conversion): void {
                // Global order: units before unit_conversions.
                Unit::query()
                    ->whereIn('id', [$conversion->from_unit_id, $conversion->to_unit_id])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                UnitConversion::query()->whereKey($conversion->id)->lockForUpdate()->first();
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

        /** @var Product|null $locked */
        $locked = null;

        $this->rejectWhenUsed(
            function () use (&$locked, $newMode): array {
                if (! $locked instanceof Product) {
                    return [];
                }

                return $this->variantsBlockingStockMode(
                    (int) $locked->id,
                    (string) $locked->stock_mode,
                    $newMode
                );
            },
            static function () use (&$locked, $product): void {
                $locked = Product::query()->whereKey($product->id)->lockForUpdate()->first();
            },
            static fn (array $variants): RecipeInUseException => RecipeInUseException::stockModeChange($variants, $newMode),
            subjectFirst: true,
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
            fn (): array => $this->variantsMatching(
                static function (Builder $query) use ($material): void {
                    $query->where('variant_recipes.raw_material_id', $material->id);
                }
            ),
            static function () use ($material): void {
                RawMaterial::query()->whereKey($material->id)->lockForUpdate()->first();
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
            fn (): array => $this->variantsMatching(
                static function (Builder $query) use ($unit): void {
                    $query->where('variant_recipes.unit_id', $unit->id);
                }
            ),
            static function () use ($unit): void {
                Unit::query()->whereKey($unit->id)->lockForUpdate()->first();
            },
            static fn (array $variants): RecipeInUseException => RecipeInUseException::unitInUse($variants, $action),
        );
    }

    /**
     * Run a usage check inside a transaction and fail with the prepared 409
     * when a live recipe is still affected after the variant rows are locked.
     *
     * Default order (raw material / unit / conversion guards):
     *   1. pre-read affected variants without locking;
     *   2. lock just those variant rows in ascending id order;
     *   3. lock the subject row(s) in global lock order;
     *   4. re-check. A variant that appeared after the pre-read is not locked
     *      again: it is returned in the 409 immediately.
     *
     * The stock-mode guard passes subjectFirst=true so the product row is
     * locked before its variants (products -> product_variants), matching
     * ProductVariantService.
     *
     * @param  callable(): array<int, array<string, mixed>>  $findAffected
     * @param  callable(): void  $lockSubject
     * @param  callable(array<int, array<string, mixed>>): RecipeInUseException  $failure
     */
    private function rejectWhenUsed(
        callable $findAffected,
        callable $lockSubject,
        callable $failure,
        bool $subjectFirst = false,
    ): void {
        DB::transaction(function () use ($findAffected, $lockSubject, $failure, $subjectFirst): void {
            if ($subjectFirst) {
                $lockSubject();

                $affected = $findAffected();
                $this->lockVariants($this->variantIds($affected));
            } else {
                $affected = $findAffected();
                $this->lockVariants($this->variantIds($affected));

                $lockSubject();
            }

            $affected = $findAffected();

            if ($affected !== []) {
                throw $failure($affected);
            }
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $variants
     * @return list<int>
     */
    private function variantIds(array $variants): array
    {
        return array_map(
            static fn (array $variant): int => (int) $variant['variant_id'],
            $variants
        );
    }

    /**
     * Lock the pre-read affected variants in ascending id order using a
     * base-table query (no joins, DISTINCT or GROUP BY that could change the
     * row order). Callers must not pass variants first seen by the re-check:
     * locking a new variant after the subject would break the global order.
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
