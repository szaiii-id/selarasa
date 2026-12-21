<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ModifierOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Modifier option with its template price and the active outlet's settings.
 *
 * @mixin ModifierOption
 */
class ModifierOptionResource extends JsonResource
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
            'default_price_delta' => $this->default_price_delta,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'version' => $this->version,
            'rules_count' => $this->whenCounted('rules'),
            'outlet_settings' => OutletModifierOptionResource::collection($this->whenLoaded('outletSettings')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
