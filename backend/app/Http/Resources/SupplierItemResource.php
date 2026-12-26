<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SupplierItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierItem */
class SupplierItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'supplier_id' => (int) $this->supplier_id,
            'raw_material_id' => (int) $this->raw_material_id,
            'supplier_sku' => $this->supplier_sku,
            'purchase_unit_id' => $this->purchase_unit_id,
            'purchase_unit' => $this->whenLoaded('purchaseUnit', fn () => $this->purchaseUnit === null ? null : [
                'id' => (int) $this->purchaseUnit->id,
                'code' => $this->purchaseUnit->code,
                'name' => $this->purchaseUnit->name,
            ]),
            'conversion_factor' => (string) $this->conversion_factor,
            'last_unit_price' => (string) $this->last_unit_price,
            'min_order_qty' => $this->min_order_qty !== null ? (string) $this->min_order_qty : null,
            'is_active' => (bool) $this->is_active,
            'raw_material' => $this->whenLoaded('rawMaterial', fn () => $this->rawMaterial === null ? null : [
                'id' => (int) $this->rawMaterial->id,
                'sku' => $this->rawMaterial->sku,
                'name' => $this->rawMaterial->name,
                'base_unit_id' => $this->rawMaterial->base_unit_id,
                'base_unit' => $this->rawMaterial->relationLoaded('baseUnit') && $this->rawMaterial->baseUnit !== null
                    ? ['id' => (int) $this->rawMaterial->baseUnit->id, 'code' => $this->rawMaterial->baseUnit->code, 'name' => $this->rawMaterial->baseUnit->name]
                    : null,
                'is_active' => (bool) $this->rawMaterial->is_active,
                'is_deleted' => $this->rawMaterial->trashed(),
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
