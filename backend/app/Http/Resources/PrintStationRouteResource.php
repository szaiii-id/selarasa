<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PrintStationRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PrintStationRoute
 */
class PrintStationRouteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'outlet_id' => (int) $this->outlet_id,
            'station_key' => $this->station_key,
            'name' => $this->name,
            'document_type' => $this->document_type,
            'product_category_id' => $this->product_category_id === null ? null : (int) $this->product_category_id,
            'printer_id' => (int) $this->printer_id,
            'printer' => $this->whenLoaded('printer', fn (): ?OutletPrinterResource => $this->printer === null ? null : new OutletPrinterResource($this->printer)),
            'product_category' => $this->whenLoaded('productCategory', fn (): ?array => $this->productCategory === null ? null : [
                'id' => (int) $this->productCategory->id,
                'name' => $this->productCategory->name,
            ]),
            'is_active' => (bool) $this->is_active,
            'version' => (int) $this->version,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
