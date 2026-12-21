<?php

declare(strict_types=1);

namespace App\Services\Recipe;

use App\Contracts\Repositories\RawMaterialRepositoryInterface;
use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Contracts\Repositories\UnitRepositoryInterface;
use App\Contracts\Repositories\VariantRecipeRepositoryInterface;
use App\DTOs\Recipe\RecipeCostResult;
use App\DTOs\Recipe\RecipeDetailResult;
use App\DTOs\Recipe\RecipeItemResult;
use App\DTOs\Recipe\ResolvedRecipe;
use App\DTOs\Recipe\ResolvedRecipeComponent;
use App\Exceptions\UnitConversionNotAllowedException;
use App\Models\OutletProductVariant;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\UnitConversionService;
use App\Support\BcMath;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Application service for the variant recipe API.
 *
 * Reads go through the Slice 2 engine (RecipeResolverService +
 * RecipeCostService) so the API, preview and future order engine share one
 * calculation. Writes are replace-all under a row lock and always leave an
 * append-only revision behind.
 */
final class VariantRecipeService
{
    public function __construct(
        private readonly VariantRecipeRepositoryInterface $repository,
        private readonly RawMaterialRepositoryInterface $materialRepository,
        private readonly UnitRepositoryInterface $unitRepository,
        private readonly UnitConversionRepositoryInterface $conversionRepository,
        private readonly RecipeResolverService $resolver,
        private readonly RecipeCostService $costService,
        private readonly UnitConversionService $unitConversionService,
        private readonly OutletContext $outletContext,
    ) {}

    public function findVariant(int $variantId): ProductVariant
    {
        $variant = $this->repository->findVariant($variantId);

        if (! $variant instanceof ProductVariant) {
            throw new ModelNotFoundException("Variant with ID {$variantId} not found.");
        }

        return $variant;
    }

    public function getRecipe(ProductVariant $variant): RecipeDetailResult
    {
        return $this->detailForVariant($variant);
    }

    /**
     * Detail of a variant whose page relations are already eager loaded.
     *
     * The outlet price row and food cost target come from the caller so a
     * list endpoint never queries per variant; the conversion graph must be
     * primed first with primeConversionGraph().
     */
    public function detailFromLoaded(
        ProductVariant $variant,
        ?OutletProductVariant $outletVariant,
        ?string $targetFoodCostPercent,
    ): RecipeDetailResult {
        $resolved = $this->resolver->resolveLines($variant, $variant->recipes);

        return $this->toDetail(
            $variant,
            $resolved,
            $variant->recipes,
            $this->costService->summarise($resolved, $outletVariant, $targetFoodCostPercent),
        );
    }

    /**
     * Prime both conversion graphs used while resolving a batch: the one of
     * the resolver (factors) and the one of this service (display paths).
     *
     * @param  EloquentCollection<int, UnitConversion>  $edges
     */
    public function primeConversionGraph(EloquentCollection $edges): void
    {
        $this->unitConversionService->primeActiveEdges($edges);
        $this->resolver->primeActiveEdges($edges);
    }

    /**
     * Compute a draft against the active outlet without writing anything.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function preview(ProductVariant $variant, array $items): RecipeDetailResult
    {
        $lines = $this->inMemoryLines($variant, $items);
        $this->primeConversionGraphFor($lines);
        $resolved = $this->resolver->resolveLines($variant, $lines);

        return $this->toDetail($variant, $resolved, $lines);
    }

    /**
     * Replace the whole recipe. An identical composition (ignoring order and
     * sort_order) does not bump the version nor write a revision.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{changed: bool, detail: RecipeDetailResult}
     */
    public function save(
        ProductVariant $variant,
        array $items,
        int $expectedVersion,
        ?string $reason,
        User $user,
    ): array {
        return DB::transaction(function () use ($variant, $items, $expectedVersion, $reason, $user): array {
            $locked = $this->lockVariantOrFail($variant->id);
            $this->assertExpectedVersion($locked, $expectedVersion);

            if ($this->isNoOp($this->repository->lines($locked), $items)) {
                return ['changed' => false, 'detail' => $this->detailForVariant($locked)];
            }

            $previousVersion = (int) $locked->recipe_version;
            $items = array_values($items);

            // Validation ran before this transaction; lock and re-check the
            // master rows the new lines depend on before replacing them.
            $this->lockRecipeReferences($items, false);
            $rows = $this->normaliseRows($items);

            $this->repository->replaceLines($locked, $rows);
            $locked->increment('recipe_version');
            $locked->refresh();

            $resolved = $this->resolver->resolve($locked);
            $changeType = $rows === [] ? 'clear' : ($previousVersion === 0 ? 'create' : 'update');

            $this->writeRevision($locked, $changeType, $reason, (string) $user->id, null, null, $resolved);

            return ['changed' => true, 'detail' => $this->toDetail($locked, $resolved, $locked->recipes)];
        });
    }

    /**
     * Explicitly empty a recipe, recording a "clear" revision.
     *
     * @return array{changed: bool, detail: RecipeDetailResult}
     */
    public function clear(ProductVariant $variant, int $expectedVersion, string $reason, User $user): array
    {
        return DB::transaction(function () use ($variant, $expectedVersion, $reason, $user): array {
            $locked = $this->lockVariantOrFail($variant->id);
            $this->assertExpectedVersion($locked, $expectedVersion);

            if ($this->repository->lines($locked)->isEmpty()) {
                return ['changed' => false, 'detail' => $this->detailForVariant($locked)];
            }

            $this->repository->deleteLines($locked);
            $locked->increment('recipe_version');
            $locked->refresh();

            $resolved = $this->resolver->resolve($locked);

            $this->writeRevision($locked, 'clear', $reason, (string) $user->id, null, null, $resolved);

            return ['changed' => true, 'detail' => $this->toDetail($locked, $resolved, $locked->recipes)];
        });
    }

    /**
     * Copy another variant's recipe onto this one, recording where it came
     * from. Both variant rows are locked in ascending id order.
     *
     * @return array{changed: bool, detail: RecipeDetailResult}
     */
    public function copy(
        ProductVariant $target,
        int $sourceVariantId,
        int $expectedVersion,
        ?string $reason,
        User $user,
    ): array {
        return DB::transaction(function () use ($target, $sourceVariantId, $expectedVersion, $reason, $user): array {
            $variants = $this->repository->lockVariants([$target->id, $sourceVariantId])->keyBy('id');

            $lockedTarget = $variants->get($target->id);

            if (! $lockedTarget instanceof ProductVariant) {
                throw new ModelNotFoundException("Variant with ID {$target->id} not found.");
            }

            $source = $variants->get($sourceVariantId);

            if (! $source instanceof ProductVariant) {
                throw ValidationException::withMessages([
                    'source_variant_id' => 'The source variant does not exist.',
                ]);
            }

            if ($lockedTarget->is($source)) {
                throw ValidationException::withMessages([
                    'source_variant_id' => 'A recipe cannot be copied onto its own variant.',
                ]);
            }

            $this->assertExpectedVersion($lockedTarget, $expectedVersion);

            $sourceLines = $this->repository->lines($source);
            $this->assertCopyable($lockedTarget, $source, $sourceLines);

            $rows = $sourceLines
                ->map(fn (VariantRecipe $line): array => [
                    'raw_material_id' => (int) $line->raw_material_id,
                    'unit_id' => (int) $line->unit_id,
                    'net_qty' => (string) $line->net_qty,
                    'sort_order' => (int) $line->sort_order,
                ])
                ->values()
                ->all();

            // Same master-data lock + post-lock re-check as save().
            $this->lockRecipeReferences($rows, true);

            $this->repository->replaceLines($lockedTarget, $rows);
            $lockedTarget->increment('recipe_version');
            $lockedTarget->refresh();

            $resolved = $this->resolver->resolve($lockedTarget);

            $this->writeRevision(
                $lockedTarget,
                'copy',
                $reason,
                (string) $user->id,
                (int) $source->id,
                (int) $source->recipe_version,
                $resolved,
            );

            return ['changed' => true, 'detail' => $this->toDetail($lockedTarget, $resolved, $lockedTarget->recipes)];
        });
    }

    private function lockVariantOrFail(int $variantId): ProductVariant
    {
        $variant = $this->repository->lockVariant($variantId);

        if (! $variant instanceof ProductVariant) {
            throw new ModelNotFoundException("Variant with ID {$variantId} not found.");
        }

        return $variant;
    }

    private function assertExpectedVersion(ProductVariant $variant, int $expectedVersion): void
    {
        if ((int) $variant->recipe_version !== $expectedVersion) {
            throw new ConflictHttpException(
                'The recipe was changed by someone else. Reload the latest version and try again.'
            );
        }
    }

    /**
     * @param  EloquentCollection<int, VariantRecipe>  $sourceLines
     */
    private function assertCopyable(
        ProductVariant $target,
        ProductVariant $source,
        EloquentCollection $sourceLines,
    ): void {
        $targetMode = (string) $target->product->stock_mode;
        $sourceMode = (string) $source->product->stock_mode;

        if ($targetMode === 'none') {
            throw ValidationException::withMessages([
                'source_variant_id' => 'The target product does not track stock, so it cannot receive a recipe.',
            ]);
        }

        if ($sourceMode === 'none') {
            throw ValidationException::withMessages([
                'source_variant_id' => 'The source product does not track stock, so it has no recipe to copy.',
            ]);
        }

        if ($sourceLines->isEmpty()) {
            throw ValidationException::withMessages([
                'source_variant_id' => 'The source variant has no recipe lines to copy.',
            ]);
        }

        if ($targetMode === 'direct' && $sourceLines->count() !== 1) {
            throw ValidationException::withMessages([
                'source_variant_id' => 'A direct-stock product must have exactly one recipe line.',
            ]);
        }
    }

    /**
     * @param  EloquentCollection<int, VariantRecipe>  $existing
     * @param  array<int, array<string, mixed>>  $items
     */
    private function isNoOp(EloquentCollection $existing, array $items): bool
    {
        $current = [];

        foreach ($existing as $line) {
            $current[] = $this->signature(
                (int) $line->raw_material_id,
                (int) $line->unit_id,
                (string) $line->net_qty,
            );
        }

        sort($current);

        $incoming = collect($items)
            ->map(fn (array $item): string => $this->signature(
                (int) $item['raw_material_id'],
                (int) $item['unit_id'],
                (string) $item['net_qty'],
            ))
            ->sort()
            ->values()
            ->all();

        return $current === $incoming;
    }

    private function signature(int $rawMaterialId, int $unitId, string $netQty): string
    {
        return $rawMaterialId.'|'.$unitId.'|'.BcMath::normalize($netQty);
    }

    /**
     * Lock every master row the new recipe lines depend on and re-check it
     * after the locks are held. Must run inside the write transaction before
     * replaceLines(); the request validation rules ran before this
     * transaction and cannot see a concurrent state change.
     *
     * Lock order follows the global writer contract (ascending ids within
     * each table):
     * modifier_groups -> modifier_options -> products -> product_variants ->
     * raw_materials -> units -> unit_conversions.
     * The variant lock is already held here, so a recipe write takes
     * raw_materials (FOR SHARE, id ASC) -> units (FOR SHARE, id ASC) ->
     * unit_conversions on each line's BFS path (FOR SHARE, id ASC).
     *
     * Locking a raw material FOR SHARE conflicts with the FOR NO KEY UPDATE
     * of deactivation (and with the guard's FOR UPDATE). That closes the gap
     * where the insert's FK check only takes FOR KEY SHARE and would allow
     * an inactive material to be attached to a fresh recipe line.
     *
     * @param  array<int, array<string, mixed>>  $references
     */
    private function lockRecipeReferences(array $references, bool $forCopy): void
    {
        if ($references === []) {
            return;
        }

        $materialIds = [];

        foreach ($references as $reference) {
            $materialIds[] = (int) $reference['raw_material_id'];
        }

        $materials = $this->materialRepository->lockShared($materialIds)->keyBy('id');

        $errors = [];

        foreach ($references as $index => $reference) {
            $material = $materials->get((int) $reference['raw_material_id']);

            if (! $material instanceof RawMaterial || $material->trashed() || ! $material->is_active) {
                $errors[$forCopy ? 'source_variant_id' : "items.{$index}.raw_material_id"] = $forCopy
                    ? 'The source recipe contains a raw material that is no longer active.'
                    : 'The raw material must exist, be active and not deleted.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $unitIds = [];

        foreach ($references as $index => $reference) {
            $material = $materials->get((int) $reference['raw_material_id']);

            if (! $material instanceof RawMaterial) {
                continue;
            }

            if ($material->base_unit_id === null) {
                $errors[$forCopy ? 'source_variant_id' : "items.{$index}.unit_id"] = $forCopy
                    ? 'The source recipe contains a raw material without a base unit.'
                    : 'The raw material has no base unit, so its quantity cannot be converted.';

                continue;
            }

            $unitIds[] = (int) $reference['unit_id'];
            $unitIds[] = (int) $material->base_unit_id;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $units = $this->unitRepository->lockShared($unitIds)->keyBy('id');

        $this->unitConversionService->flushCache();
        $this->unitConversionService->primeActiveEdges(
            $this->conversionRepository->getActiveForIngredients(array_values(array_unique($materialIds)))
        );

        $paths = [];
        $conversionIds = [];

        foreach ($references as $index => $reference) {
            $unit = $units->get((int) $reference['unit_id']);
            $material = $materials->get((int) $reference['raw_material_id']);
            $baseUnit = $material instanceof RawMaterial && $material->base_unit_id !== null
                ? $units->get((int) $material->base_unit_id)
                : null;

            if (! $unit instanceof Unit) {
                $errors[$forCopy ? 'source_variant_id' : "items.{$index}.unit_id"] = $forCopy
                    ? 'The source recipe contains a unit that no longer exists.'
                    : 'The selected unit does not exist.';

                continue;
            }

            if (! $baseUnit instanceof Unit) {
                $errors[$forCopy ? 'source_variant_id' : "items.{$index}.unit_id"] = $forCopy
                    ? 'The source recipe contains a raw material without a base unit.'
                    : 'The raw material has no base unit, so its quantity cannot be converted.';

                continue;
            }

            try {
                $path = $this->unitConversionService->pathConversionIds(
                    $unit,
                    $baseUnit,
                    (int) $reference['raw_material_id']
                );
            } catch (UnitConversionNotAllowedException) {
                $errors[$forCopy ? 'source_variant_id' : "items.{$index}.unit_id"] = $forCopy
                    ? 'The source recipe contains a unit with no valid conversion path to the raw material base unit.'
                    : 'The unit has no valid conversion path to the raw material base unit.';

                continue;
            }

            $paths[$index] = $path;
            $conversionIds = [...$conversionIds, ...$path];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($conversionIds === []) {
            return;
        }

        $edges = $this->conversionRepository->lockShared($conversionIds)->keyBy('id');

        foreach ($paths as $index => $path) {
            foreach ($path as $conversionId) {
                $edge = $edges->get($conversionId);

                if (! $edge instanceof UnitConversion || ! $edge->is_active) {
                    $errors[$forCopy ? 'source_variant_id' : "items.{$index}.unit_id"] = $forCopy
                        ? 'The source recipe contains a unit with no valid conversion path to the raw material base unit.'
                        : 'The unit has no valid conversion path to the raw material base unit.';

                    break;
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function normaliseRows(array $items): array
    {
        $rows = [];

        foreach (array_values($items) as $index => $item) {
            $rows[] = [
                'raw_material_id' => (int) $item['raw_material_id'],
                'unit_id' => (int) $item['unit_id'],
                'net_qty' => BcMath::round((string) $item['net_qty'], BcMath::STORAGE_SCALE),
                'sort_order' => (int) ($item['sort_order'] ?? $index),
            ];
        }

        usort(
            $rows,
            fn (array $a, array $b): int => [$a['sort_order'], $a['raw_material_id']] <=> [$b['sort_order'], $b['raw_material_id']]
        );

        return $rows;
    }

    private function writeRevision(
        ProductVariant $variant,
        string $changeType,
        ?string $reason,
        string $changedBy,
        ?int $sourceVariantId,
        ?int $sourceVersion,
        ResolvedRecipe $resolved,
    ): void {
        $this->repository->createRevision([
            'product_variant_id' => (int) $variant->id,
            'version' => (int) $variant->recipe_version,
            'change_type' => $changeType,
            'reason' => $reason,
            'source_variant_id' => $sourceVariantId,
            'source_version' => $sourceVersion,
            'items_snapshot' => $this->snapshot($variant, $resolved),
            'changed_by' => $changedBy,
            'created_at' => now(),
        ]);
    }

    /**
     * Composition snapshot for the audit log: net, unit, yield and gross only.
     * Never rupiah, so it stays readable across outlets and by inventory.
     *
     * @return list<array<string, mixed>>
     */
    private function snapshot(ProductVariant $variant, ResolvedRecipe $resolved): array
    {
        $components = $this->componentsByMaterial($resolved);

        $lines = $variant->recipes
            ->sortBy(fn (VariantRecipe $line): string => sprintf('%010d|%010d', $line->sort_order, $line->raw_material_id))
            ->values();

        $snapshot = [];

        foreach ($lines as $line) {
            $component = $components[$line->raw_material_id] ?? null;

            $snapshot[] = [
                'raw_material_id' => (int) $line->raw_material_id,
                'unit_id' => (int) $line->unit_id,
                'net_qty' => (string) $line->net_qty,
                'yield_percent' => $component?->yieldPercentSnapshot,
                'net_qty_base' => $component?->netQtyBase,
                'gross_qty_base' => $component?->grossQtyBase,
            ];
        }

        return $snapshot;
    }

    private function detailForVariant(ProductVariant $variant): RecipeDetailResult
    {
        $this->resolver->loadForResolution($variant);
        $this->primeConversionGraphFor($variant->recipes);
        $resolved = $this->resolver->resolveLines($variant, $variant->recipes);

        return $this->toDetail($variant, $resolved, $variant->recipes);
    }

    /**
     * Prime both conversion graphs from the material ids of the lines about
     * to be resolved, so the query count does not grow with the line count.
     *
     * @param  iterable<int, VariantRecipe>  $lines
     */
    private function primeConversionGraphFor(iterable $lines): void
    {
        $materialIds = [];

        foreach ($lines as $line) {
            $materialIds[] = (int) $line->raw_material_id;
        }

        $this->primeConversionGraph(
            $this->conversionRepository->getActiveForIngredients(array_values(array_unique($materialIds)))
        );
    }

    /**
     * @param  iterable<int, VariantRecipe>  $lines
     */
    private function toDetail(
        ProductVariant $variant,
        ResolvedRecipe $resolved,
        iterable $lines,
        ?RecipeCostResult $summary = null,
    ): RecipeDetailResult {
        $components = $this->componentsByMaterial($resolved);

        $items = [];

        $ordered = collect($lines)
            ->sortBy(fn (VariantRecipe $line): string => sprintf('%010d|%010d', $line->sort_order, $line->raw_material_id))
            ->values();

        foreach ($ordered as $line) {
            $items[] = $this->toItem($line, $components[$line->raw_material_id] ?? null);
        }

        return new RecipeDetailResult(
            productId: (int) $variant->product->id,
            productName: (string) $variant->product->name,
            variantId: (int) $variant->id,
            variantSku: (string) $variant->sku,
            variantName: (string) $variant->name,
            stockMode: (string) $variant->product->stock_mode,
            recipeVersion: (int) $variant->recipe_version,
            outletCode: $this->outletContext->outlet()->code,
            items: $items,
            summary: $summary ?? $this->costService->calculate($resolved),
        );
    }

    /**
     * @return array<int, ResolvedRecipeComponent>
     */
    private function componentsByMaterial(ResolvedRecipe $resolved): array
    {
        $components = [];

        foreach ($resolved->components as $component) {
            $components[$component->rawMaterialId] = $component;
        }

        return $components;
    }

    private function toItem(VariantRecipe $line, ?ResolvedRecipeComponent $component): RecipeItemResult
    {
        $material = $line->rawMaterial;
        $unit = $line->unit;
        $baseUnit = $material->baseUnit;

        return new RecipeItemResult(
            rawMaterialId: (int) $material->id,
            rawMaterialName: (string) $material->name,
            rawMaterialSku: (string) $material->sku,
            inputUnitId: (int) $unit->id,
            inputUnitCode: (string) $unit->code,
            netQty: (string) $line->net_qty,
            baseUnitCode: (string) $baseUnit->code,
            netQtyBase: (string) ($component->netQtyBase ?? '0.0000'),
            yieldPercent: (string) $material->yield_percent,
            grossQtyBase: (string) ($component->grossQtyBase ?? '0.0000'),
            conversionPath: $this->conversionPath($unit, $baseUnit, (int) $material->id),
            costAvailable: (bool) ($component->costAvailable ?? false),
            wacUnitCost: $component?->wacUnitCost === null
                ? null
                : BcMath::round($component->wacUnitCost, BcMath::STORAGE_SCALE),
            lineHpp: $component?->lineHpp === null
                ? null
                : BcMath::round($component->lineHpp, BcMath::STORAGE_SCALE),
        );
    }

    /**
     * Human-readable conversion chain, e.g. "1 G = 1 G" or
     * "1 KARTON = 12 KOTAK = 12000 ML".
     */
    private function conversionPath(Unit $from, Unit $to, int $materialId): string
    {
        if ($from->is($to)) {
            return "1 {$from->code} = 1 {$to->code}";
        }

        $segments = ["1 {$from->code}"];
        $quantity = '1';

        foreach ($this->unitConversionService->path($from, $to, $materialId) as $hop) {
            $quantity = bcmul($quantity, (string) $hop['factor'], BcMath::SCALE);
            $segments[] = BcMath::normalize($quantity).' '.$hop['to_unit_code'];
        }

        return implode(' = ', $segments);
    }

    /**
     * Build unsaved lines for a preview payload, with every relation the
     * resolver needs eager loaded in batch.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return EloquentCollection<int, VariantRecipe>
     */
    private function inMemoryLines(ProductVariant $variant, array $items): EloquentCollection
    {
        $materialIds = [];
        $unitIds = [];

        foreach ($items as $item) {
            $materialIds[] = (int) $item['raw_material_id'];
            $unitIds[] = (int) $item['unit_id'];
        }

        $materials = RawMaterial::query()
            ->with(['baseUnit', 'currentOutletIngredient'])
            ->whereIn('id', array_values(array_unique($materialIds)))
            ->get()
            ->keyBy('id');

        $units = Unit::query()
            ->whereIn('id', array_values(array_unique($unitIds)))
            ->get()
            ->keyBy('id');

        $lines = new EloquentCollection;

        foreach (array_values($items) as $index => $item) {
            $line = new VariantRecipe([
                'product_variant_id' => (int) $variant->id,
                'raw_material_id' => (int) $item['raw_material_id'],
                'unit_id' => (int) $item['unit_id'],
                'net_qty' => (string) $item['net_qty'],
                'sort_order' => (int) ($item['sort_order'] ?? $index),
            ]);

            $line->setRelation('rawMaterial', $materials->get((int) $item['raw_material_id']));
            $line->setRelation('unit', $units->get((int) $item['unit_id']));

            $lines->push($line);
        }

        return $lines;
    }
}
