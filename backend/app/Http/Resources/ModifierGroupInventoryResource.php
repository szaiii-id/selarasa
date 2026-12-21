<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ModifierGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Modifier group as seen by the inventory role.
 *
 * The group itself holds no money, but its options do: nested options use
 * ModifierOptionInventoryResource so `default_price_delta`, outlet
 * `price_delta` and `unavailable_reason` never leak through the detail view.
 * It extends JsonResource directly (not ModifierGroupResource) so nothing of
 * the priced payload can leak in through inheritance.
 *
 * @mixin ModifierGroup
 */
class ModifierGroupInventoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'selection_type' => $this->selection_type,
            'min_select' => $this->min_select,
            'max_select' => $this->max_select,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'version' => $this->version,
            'options_count' => $this->whenCounted('options'),
            'products_count' => $this->whenCounted('products'),
            'options' => ModifierOptionInventoryResource::collection($this->whenLoaded('options')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
