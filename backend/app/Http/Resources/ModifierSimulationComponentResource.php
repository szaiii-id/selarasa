<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Recipe\ModifierSimulationComponentResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of the simulated composition.
 *
 * @mixin ModifierSimulationComponentResult
 */
class ModifierSimulationComponentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ModifierSimulationComponentResult $component */
        $component = $this->resource;

        return [
            'raw_material_id' => $component->rawMaterialId,
            'raw_material_name' => $component->rawMaterialName,
            'raw_material_sku' => $component->rawMaterialSku,
            'base_unit_id' => $component->baseUnitId,
            'base_unit_code' => $component->baseUnitCode,
            'net_qty_base' => $component->netQtyBase,
            'yield_percent' => $component->yieldPercent,
            'gross_qty_base' => $component->grossQtyBase,
            'cost_available' => $component->costAvailable,
            'wac_unit_cost' => $component->wacUnitCost,
            'line_hpp' => $component->lineHpp,
        ];
    }
}
