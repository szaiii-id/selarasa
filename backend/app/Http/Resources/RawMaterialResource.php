<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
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

        // Valuation comes from the outlet balance (DL-01: the inventory role
        // never sees the inventory value). Keys are omitted when the balance
        // relation was not loaded, so nested resources stay unchanged.
        $valuationLoaded = $this->relationLoaded('outletIngredients');
        $balance = $valuationLoaded ? $this->outletIngredients->first() : null;
        $role = $request->user()?->roleValue();
        $canViewValue = in_array($role, [Role::Admin->value, Role::Manager->value], true);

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

            // DL-01: WAC and inventory value are valuation data, visible to
            // admin/manager only. The inventory role sees quantities instead.
            'wac_unit_cost' => $this->when($valuationLoaded && $canViewValue, fn () => $balance?->wac_unit_cost),
            'inventory_value' => $this->when($valuationLoaded && $canViewValue, fn () => $balance?->inventory_value),
            'needs_cost_baseline' => $this->when($valuationLoaded, fn () => (bool) $balance?->needs_cost_baseline),

            'category' => new RawMaterialCategoryResource($this->whenLoaded('category')),

            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
