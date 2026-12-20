<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * Costing and pricing summary of a resolved recipe for the active outlet.
 *
 * Money and percentages are bcmath strings at 2 decimals. `totalHpp` is null
 * unless costing is complete; `price`, `grossMargin` and `foodCostPercent`
 * are null when they cannot be evaluated.
 */
final readonly class RecipeCostResult
{
    public const COST_NOT_APPLICABLE = 'not_applicable';

    public const COST_MISSING_RECIPE = 'missing_recipe';

    public const COST_INCOMPLETE = 'incomplete';

    public const COST_COMPLETE = 'complete';

    public const MARGIN_NOT_APPLICABLE = 'not_applicable';

    public const MARGIN_INCOMPLETE = 'incomplete';

    public const MARGIN_PRICING_MISSING = 'pricing_missing';

    public const MARGIN_UNPRICED = 'unpriced';

    public const MARGIN_NEGATIVE = 'negative';

    public const MARGIN_WARNING = 'warning';

    public const MARGIN_HEALTHY = 'healthy';

    /**
     * @param  list<int>  $uncostedMaterials
     */
    public function __construct(
        public string $costStatus,
        public string $marginStatus,
        public ?string $totalHpp,
        public string $knownHppSubtotal,
        public array $uncostedMaterials,
        public ?string $price,
        public ?string $grossMargin,
        public ?string $foodCostPercent,
        public string $targetFoodCostPercent,
    ) {}
}
