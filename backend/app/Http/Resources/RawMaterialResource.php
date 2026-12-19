<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\RawMaterial;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RawMaterial */
class RawMaterialResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currentStock = (float) $this->current_stock;
        $minimumStock = (float) $this->minimum_stock;

        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'sku' => $this->sku,
            'name' => $this->name,
            'unit' => $this->unit,
            'base_unit_id' => $this->base_unit_id,
            'default_purchase_unit_id' => $this->default_purchase_unit_id,
            'default_recipe_unit_id' => $this->default_recipe_unit_id,
            'yield_percent' => (float) $this->yield_percent,
            'base_unit' => $this->whenLoaded('baseUnit', fn () => UnitResource::make($this->baseUnit)),
            'default_purchase_unit' => $this->whenLoaded('defaultPurchaseUnit', fn () => UnitResource::make($this->defaultPurchaseUnit)),
            'default_recipe_unit' => $this->whenLoaded('defaultRecipeUnit', fn () => UnitResource::make($this->defaultRecipeUnit)),
            'current_stock' => $currentStock,
            'minimum_stock' => $minimumStock,
            'is_active' => $this->is_active,

            'is_low_stock' => $currentStock <= $minimumStock,

            'category' => new RawMaterialCategoryResource($this->whenLoaded('category')),

            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
