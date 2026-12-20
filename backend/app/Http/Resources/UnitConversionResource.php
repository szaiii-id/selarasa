<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\UnitConversion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin UnitConversion */
class UnitConversionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ingredient_id' => $this->ingredient_id,
            'scope' => $this->ingredient_id === null ? 'global' : 'ingredient',
            'from_unit_id' => $this->from_unit_id,
            'to_unit_id' => $this->to_unit_id,
            'multiplier' => $this->multiplier,
            'is_active' => $this->is_active,

            'from_unit' => $this->whenLoaded('fromUnit', fn () => UnitResource::make($this->fromUnit)),
            'to_unit' => $this->whenLoaded('toUnit', fn () => UnitResource::make($this->toUnit)),
            'ingredient' => $this->whenLoaded('ingredient', fn () => $this->ingredient === null ? null : [
                'id' => $this->ingredient->id,
                'sku' => $this->ingredient->sku,
                'name' => $this->ingredient->name,
            ]),

            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
