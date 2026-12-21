<?php

declare(strict_types=1);

namespace App\Services\Recipe;

use App\DTOs\Recipe\RecipeCostResult;
use App\DTOs\Recipe\ResolvedRecipe;
use App\DTOs\Recipe\ResolvedRecipeComponent;
use App\Models\OutletCatalogSetting;
use App\Models\OutletProductVariant;
use App\Support\BcMath;
use App\Support\OutletContext;

/**
 * Summarises HPP, price and margin of a resolved recipe for the active outlet.
 *
 * Only the active outlet's price row is read: a missing row is reported as
 * pricing_missing instead of falling back to the variant's default price. The
 * food cost target also comes from the active outlet, defaulting to 35
 * percent. All money math is bcmath at scale 8, never floats.
 */
final class RecipeCostService
{
    public function __construct(
        private readonly OutletContext $outletContext,
    ) {}

    public function calculate(ResolvedRecipe $recipe): RecipeCostResult
    {
        $outletId = $this->outletContext->id();

        $outletVariant = OutletProductVariant::query()
            ->where('outlet_id', $outletId)
            ->where('product_variant_id', $recipe->productVariantId)
            ->first();

        $setting = OutletCatalogSetting::query()
            ->where('outlet_id', $outletId)
            ->first();

        return $this->summarise($recipe, $outletVariant, $setting?->target_food_cost_percent);
    }

    /**
     * Same summary when the outlet's price row and food cost target are
     * already loaded: list endpoints resolve one page in batch instead of
     * querying twice per variant.
     */
    public function summarise(
        ResolvedRecipe $recipe,
        ?OutletProductVariant $outletVariant,
        ?string $targetFoodCostPercent = null,
    ): RecipeCostResult {
        return $this->summariseWithPrice(
            $recipe,
            $outletVariant !== null ? (string) $outletVariant->price : null,
            $targetFoodCostPercent,
        );
    }

    /**
     * Summary against an already-computed selling price.
     *
     * The modifier simulator uses this because its price is the outlet's
     * variant price plus the selected options' deltas, not the bare variant
     * price. `$treatEmptyCompositionAsCosted` keeps the "recipe exists but the
     * final composition is empty" case complete at 0.00 instead of reporting
     * missing_recipe (PRD-SR-MOD-001 simulation semantics).
     */
    public function summariseWithPrice(
        ResolvedRecipe $recipe,
        ?string $price,
        ?string $targetFoodCostPercent = null,
        bool $treatEmptyCompositionAsCosted = false,
    ): RecipeCostResult {
        $targetFoodCostPercent = $targetFoodCostPercent !== null
            ? BcMath::round($targetFoodCostPercent, BcMath::MONEY_SCALE)
            : OutletCatalogSetting::DEFAULT_TARGET_FOOD_COST_PERCENT;

        [$knownHppSubtotal, $uncostedMaterials] = $this->summariseLines($recipe->components);

        $costStatus = match (true) {
            $recipe->stockMode === 'none' => RecipeCostResult::COST_NOT_APPLICABLE,
            $recipe->components === [] && ! $treatEmptyCompositionAsCosted => RecipeCostResult::COST_MISSING_RECIPE,
            $uncostedMaterials !== [] => RecipeCostResult::COST_INCOMPLETE,
            default => RecipeCostResult::COST_COMPLETE,
        };

        $totalHpp = $costStatus === RecipeCostResult::COST_COMPLETE
            ? $knownHppSubtotal
            : null;

        $price = $price !== null
            ? BcMath::round($price, BcMath::MONEY_SCALE)
            : null;

        [$marginStatus, $grossMargin, $foodCostPercent] = $this->summariseMargin(
            $costStatus,
            $totalHpp,
            $price,
            $targetFoodCostPercent,
        );

        return new RecipeCostResult(
            costStatus: $costStatus,
            marginStatus: $marginStatus,
            totalHpp: $totalHpp,
            knownHppSubtotal: $knownHppSubtotal,
            uncostedMaterials: $uncostedMaterials,
            price: $price,
            grossMargin: $grossMargin,
            foodCostPercent: $foodCostPercent,
            targetFoodCostPercent: $targetFoodCostPercent,
        );
    }

    /**
     * Sum the line HPPs that are costed and collect the materials that are not.
     *
     * @param  list<ResolvedRecipeComponent>  $components
     * @return array{0: string, 1: list<int>} [known subtotal, uncosted material ids]
     */
    private function summariseLines(array $components): array
    {
        $sum = '0';

        /** @var list<int> $uncosted */
        $uncosted = [];

        foreach ($components as $component) {
            if ($component->costAvailable && $component->lineHpp !== null) {
                $sum = bcadd($sum, $component->lineHpp, BcMath::MONEY_SCALE);
            } else {
                $uncosted[] = $component->rawMaterialId;
            }
        }

        return [BcMath::round($sum, BcMath::MONEY_SCALE), $uncosted];
    }

    /**
     * Evaluate margin status in the documented order: cost applicability,
     * cost completeness, price presence, zero price, negative margin,
     * over-target food cost, healthy.
     *
     * @return array{0: string, 1: ?string, 2: ?string} [status, gross margin, food cost percent]
     */
    private function summariseMargin(
        string $costStatus,
        ?string $totalHpp,
        ?string $price,
        string $targetFoodCostPercent
    ): array {
        if (in_array($costStatus, [RecipeCostResult::COST_NOT_APPLICABLE, RecipeCostResult::COST_MISSING_RECIPE], true)) {
            return [RecipeCostResult::MARGIN_NOT_APPLICABLE, null, null];
        }

        if ($costStatus === RecipeCostResult::COST_INCOMPLETE || $totalHpp === null) {
            return [RecipeCostResult::MARGIN_INCOMPLETE, null, null];
        }

        if ($price === null) {
            return [RecipeCostResult::MARGIN_PRICING_MISSING, null, null];
        }

        $grossMargin = BcMath::round(
            bcsub($price, $totalHpp, BcMath::SCALE),
            BcMath::MONEY_SCALE
        );

        if (BcMath::isZero($price)) {
            return [RecipeCostResult::MARGIN_UNPRICED, $grossMargin, null];
        }

        $foodCostPercent = BcMath::round(
            bcdiv(bcmul($totalHpp, '100', BcMath::SCALE), $price, BcMath::SCALE),
            BcMath::MONEY_SCALE
        );

        $marginStatus = match (true) {
            bccomp($totalHpp, $price, BcMath::SCALE) > 0 => RecipeCostResult::MARGIN_NEGATIVE,
            bccomp($foodCostPercent, $targetFoodCostPercent, BcMath::SCALE) > 0 => RecipeCostResult::MARGIN_WARNING,
            default => RecipeCostResult::MARGIN_HEALTHY,
        };

        return [$marginStatus, $grossMargin, $foodCostPercent];
    }
}
