<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\DTOs\Order\OrderPricingResult;
use App\DTOs\Recipe\ResolvedRecipe;
use App\Models\ModifierOption;
use App\Models\ProductVariant;
use App\Services\Recipe\RecipeCostService;
use App\Services\Recipe\RecipeResolverService;

/**
 * Shared recipe/HPP resolution for a single order line.
 *
 * Checkout uses it for the bill snapshot; Open Bill uses it for material
 * reservations at fire and HPP at settle, so both paths agree on
 * stock_mode semantics.
 */
final class OrderLineCostResolver
{
    public function __construct(
        private readonly RecipeResolverService $recipes,
        private readonly RecipeCostService $costs,
    ) {}

    /**
     * @param  list<ModifierOption>  $options
     * @return array{recipe: ?ResolvedRecipe, hpp: ?string, status: string}
     */
    public function resolve(
        ProductVariant $variant,
        array $options,
        string $stockMode,
        ?string $unitPrice,
        ?string $targetFoodCostPercent = null,
        bool $treatEmptyCompositionAsCosted = false,
    ): array {
        if ($stockMode === 'none') {
            return [
                'recipe' => null,
                'hpp' => null,
                'status' => OrderPricingResult::HPP_NOT_APPLICABLE,
            ];
        }

        $recipe = $this->recipes->resolveWithModifiers($variant, $options);
        $cost = $this->costs->summariseWithPrice(
            $recipe,
            $unitPrice,
            $targetFoodCostPercent,
            $treatEmptyCompositionAsCosted,
        );

        return [
            'recipe' => $recipe,
            'hpp' => $cost->totalHpp,
            'status' => $cost->costStatus,
        ];
    }

    /**
     * Recipe composition only (no costing) for stock reservations.
     */
    public function resolveRecipe(ProductVariant $variant, array $options, string $stockMode): ?ResolvedRecipe
    {
        if ($stockMode === 'none') {
            return null;
        }

        return $this->recipes->resolveWithModifiers($variant, $options);
    }
}
