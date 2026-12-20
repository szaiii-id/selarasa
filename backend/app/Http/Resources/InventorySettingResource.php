<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\InventorySetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InventorySetting */
class InventorySettingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'outlet_code' => $this->whenLoaded('outlet', fn () => $this->outlet->code),
            'outlet_name' => $this->whenLoaded('outlet', fn () => $this->outlet->name),
            'cost_variance_threshold_percent' => $this->cost_variance_threshold_percent,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
