<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletModifierOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OutletModifierOption */
class OutletModifierOptionResource extends JsonResource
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
            'price_delta' => $this->price_delta,
            'is_available' => $this->is_available,
            'unavailable_reason' => $this->unavailable_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
