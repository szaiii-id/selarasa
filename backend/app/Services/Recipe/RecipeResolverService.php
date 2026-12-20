<?php

declare(strict_types=1);

namespace App\Services\Recipe;

use App\DTOs\Recipe\ResolvedRecipe;
use App\DTOs\Recipe\ResolvedRecipeComponent;
use App\Models\OutletIngredient;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Models\VariantRecipe;
use App\Services\UnitConversionService;
use App\Support\BcMath;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * Resolves a variant's BOM into base-unit quantities and per-line HPP.
 *
 * Pure read model: no writes and no static state, so it is safe to resolve
 * under Octane. Every relation is eager loaded before the lines are walked
 * (no query per line), and the components come out ordered by
 * raw_material_id for deterministic downstream locking.
 */
final class RecipeResolverService
{
    public function __construct(
        private readonly UnitConversionService $unitConversionService,
    ) {}

    public function resolve(ProductVariant $variant): ResolvedRecipe
    {
        $this->loadForResolution($variant);

        return $this->resolveLines($variant, $variant->recipes);
    }

    /**
     * Eager load every relation resolveLines() reads.
     *
     * Callers that need the loaded lines before resolving (for example to
     * prime the conversion graph from their material ids) call this first,
     * then resolveLines(), so nothing is loaded twice.
     */
    public function loadForResolution(ProductVariant $variant): void
    {
        // Force a fresh eager load: the outlet-scoped relations must reflect
        // the current OutletContext, never a relation cached under another one.
        $variant->load([
            'product',
            'recipes.unit',
            'recipes.rawMaterial.baseUnit',
            'recipes.rawMaterial.currentOutletIngredient',
        ]);
    }

    /**
     * Preload the conversion graph for a batch of recipes. After this call
     * resolveLines() resolves every factor from memory instead of querying
     * per unit pair; the same edges are used for every ingredient scope.
     *
     * @param  Collection<int, UnitConversion>  $edges
     */
    public function primeActiveEdges(Collection $edges): void
    {
        $this->unitConversionService->primeActiveEdges($edges);
    }

    /**
     * Resolve an explicit set of lines, e.g. an unsaved preview payload.
     *
     * The variant must have its `product` relation loaded, and every line its
     * `unit` and `rawMaterial` relations (with `baseUnit` and the outlet-scoped
     * `currentOutletIngredient`) so the walk stays batch-loaded, exactly like
     * resolve().
     *
     * @param  iterable<int, VariantRecipe>  $lines
     */
    public function resolveLines(ProductVariant $variant, iterable $lines): ResolvedRecipe
    {
        /** @var list<ResolvedRecipeComponent> $components */
        $components = [];

        foreach ($lines as $line) {
            $components[] = $this->resolveLine($line);
        }

        usort(
            $components,
            fn (ResolvedRecipeComponent $a, ResolvedRecipeComponent $b): int => $a->rawMaterialId <=> $b->rawMaterialId
        );

        return new ResolvedRecipe(
            productVariantId: (int) $variant->id,
            stockMode: (string) $variant->product->stock_mode,
            recipeVersion: (int) $variant->recipe_version,
            components: $components,
        );
    }

    private function resolveLine(VariantRecipe $line): ResolvedRecipeComponent
    {
        $material = $line->rawMaterial;

        if (! $material instanceof RawMaterial) {
            throw new InvalidArgumentException(
                "Recipe line {$line->id} points to a raw material that no longer exists."
            );
        }

        $baseUnit = $material->baseUnit;

        if (! $baseUnit instanceof Unit) {
            throw new InvalidArgumentException(
                "Raw material {$material->id} has no base unit; its recipe quantities cannot be resolved."
            );
        }

        $netQty = BcMath::normalize((string) $line->net_qty);
        $factor = $this->unitConversionService->factor($line->unit, $baseUnit, $material->id);
        $netQtyBase = bcmul($factor, $netQty, BcMath::SCALE);

        $yieldPercent = BcMath::normalize((string) $material->yield_percent);
        $grossQtyBase = bcdiv(
            $netQtyBase,
            bcdiv($yieldPercent, '100', BcMath::SCALE),
            BcMath::SCALE
        );

        $balance = $material->getRelation('currentOutletIngredient');
        $balance = $balance instanceof OutletIngredient ? $balance : null;

        $wacUnitCost = $balance !== null
            ? BcMath::normalize((string) $balance->wac_unit_cost)
            : null;

        $costAvailable = $balance !== null
            && ! (bool) $balance->needs_cost_baseline
            && bccomp((string) $balance->wac_unit_cost, '0', BcMath::SCALE) > 0;

        return new ResolvedRecipeComponent(
            rawMaterialId: (int) $material->id,
            baseUnitId: (int) $baseUnit->id,
            netQtyBase: BcMath::round($netQtyBase),
            grossQtyBase: BcMath::round($grossQtyBase),
            yieldPercentSnapshot: $yieldPercent,
            wacUnitCost: $wacUnitCost,
            lineHpp: $costAvailable
                ? BcMath::round(bcmul($grossQtyBase, (string) $wacUnitCost, BcMath::SCALE), BcMath::MONEY_SCALE)
                : null,
            costAvailable: $costAvailable,
        );
    }
}
