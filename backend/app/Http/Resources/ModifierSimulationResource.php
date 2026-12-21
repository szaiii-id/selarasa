<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Recipe\ModifierSimulationResult;
use App\DTOs\Recipe\SelectedModifierOptionResult;
use App\DTOs\Recipe\UnavailableModifierOptionResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full simulator payload for admin and manager: identity, selected options,
 * final composition and the costed summary of the combination.
 *
 * @mixin ModifierSimulationResult
 */
class ModifierSimulationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ModifierSimulationResult $result */
        $result = $this->resource;

        return [
            'product_id' => $result->productId,
            'product_name' => $result->productName,
            'variant_id' => $result->variantId,
            'variant_sku' => $result->variantSku,
            'variant_name' => $result->variantName,
            'stock_mode' => $result->stockMode,
            'recipe_version' => $result->recipeVersion,
            'outlet_code' => $result->outletCode,
            'selected_options' => array_map(
                static fn (SelectedModifierOptionResult $option): array => [
                    'id' => $option->id,
                    'name' => $option->name,
                    'modifier_group_id' => $option->modifierGroupId,
                    'modifier_group_name' => $option->modifierGroupName,
                    'price_delta' => $option->priceDelta,
                    'is_available' => $option->isAvailable,
                    'unavailable_reason' => $option->unavailableReason,
                ],
                $result->selectedOptions,
            ),
            'unavailable_options' => array_map(
                static fn (UnavailableModifierOptionResult $option): array => [
                    'id' => $option->id,
                    'name' => $option->name,
                    'reason' => $option->reason,
                ],
                $result->unavailableOptions,
            ),
            'components' => ModifierSimulationComponentResource::collection($result->components),
            'summary' => [
                'cost_status' => $result->summary->costStatus,
                'margin_status' => $result->summary->marginStatus,
                'target_food_cost_percent' => $result->summary->targetFoodCostPercent,
                'total_hpp' => $result->summary->totalHpp,
                'known_hpp_subtotal' => $result->summary->knownHppSubtotal,
                'uncosted_materials' => $result->summary->uncostedMaterials,
                'base_price' => $result->basePrice,
                'price_delta_total' => $result->priceDeltaTotal,
                'outlet_price' => $result->summary->price,
                'gross_margin' => $result->summary->grossMargin,
                'food_cost_percent' => $result->summary->foodCostPercent,
            ],
        ];
    }
}
