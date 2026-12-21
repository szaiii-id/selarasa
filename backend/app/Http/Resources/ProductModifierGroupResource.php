<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ProductModifierGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One product <-> modifier group attachment with the effective limits.
 *
 * No money is exposed here, so inventory and admin share the same view.
 *
 * @mixin ProductModifierGroup
 */
class ProductModifierGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $group = $this->modifierGroup;

        return [
            'modifier_group_id' => $this->modifier_group_id,
            'name' => $group?->name,
            'selection_type' => $group?->selection_type,
            'min_select' => $group?->min_select,
            'max_select' => $group?->max_select,
            'is_active' => $group?->is_active,
            'min_select_override' => $this->min_select_override,
            'max_select_override' => $this->max_select_override,
            'effective_min_select' => $this->min_select_override ?? $group?->min_select,
            'effective_max_select' => $this->max_select_override ?? $group?->max_select,
            'options_count' => $group?->options_count,
            'sort_order' => $this->sort_order,
        ];
    }
}
