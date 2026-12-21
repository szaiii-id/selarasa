<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletModifierOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Outlet modifier setting as seen by the inventory role.
 *
 * Price and the free-text unavailable reason are deliberately absent;
 * availability stays visible because it is operational data.
 *
 * @mixin OutletModifierOption
 */
class OutletModifierOptionInventoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'modifier_option_id' => $this->modifier_option_id,
            'is_available' => $this->is_available,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
