<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * Outcome of simulating one variant with a set of modifier options.
 *
 * `summary->price` is the final outlet price (variant price plus the selected
 * options' deltas, or null when any part is missing), while `basePrice` and
 * `priceDeltaTotal` keep the breakdown visible. The summary is computed
 * against that final price, so its margin reflects the whole combination.
 */
final readonly class ModifierSimulationResult
{
    /**
     * @param  list<SelectedModifierOptionResult>  $selectedOptions
     * @param  list<UnavailableModifierOptionResult>  $unavailableOptions
     * @param  list<ModifierSimulationComponentResult>  $components
     */
    public function __construct(
        public int $productId,
        public string $productName,
        public int $variantId,
        public string $variantSku,
        public string $variantName,
        public string $stockMode,
        public int $recipeVersion,
        public string $outletCode,
        public array $selectedOptions,
        public array $unavailableOptions,
        public array $components,
        public ?string $basePrice,
        public ?string $priceDeltaTotal,
        public RecipeCostResult $summary,
    ) {}
}
