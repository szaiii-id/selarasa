<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ModifierOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Modifier option as seen by the inventory role.
 *
 * `default_price_delta` is absent, and outlet settings use the inventory
 * resource that drops `price_delta` and `unavailable_reason`. It extends
 * JsonResource directly so nothing of the priced payload can leak in.
 *
 * @mixin ModifierOption
 */
class ModifierOptionInventoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'modifier_group_id' => $this->modifier_group_id,
            'name' => $this->name,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'version' => $this->version,
            'rules_count' => $this->whenCounted('rules'),
            'outlet_settings' => OutletModifierOptionInventoryResource::collection($this->whenLoaded('outletSettings')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
