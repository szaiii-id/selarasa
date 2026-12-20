<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Catalogue policy of the active outlet.
 */
class CatalogSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array{outlet_id: int, target_food_cost_percent: string, updated_by: ?string, updated_at: ?string} $setting */
        $setting = $this->resource;

        return [
            'outlet_id' => $setting['outlet_id'],
            'target_food_cost_percent' => $setting['target_food_cost_percent'],
            'updated_by' => $setting['updated_by'],
            'updated_at' => $setting['updated_at'],
        ];
    }
}
