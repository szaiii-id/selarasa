<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\KdsStationRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin KdsStationRoute */
class KdsStationRouteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'outlet_id' => (int) $this->outlet_id,
            'scope_type' => $this->scope_type,
            'category_id' => $this->category_id === null ? null : (int) $this->category_id,
            'product_id' => $this->product_id === null ? null : (int) $this->product_id,
            'station_id' => (int) $this->station_id,
            'station' => $this->whenLoaded('station', fn (): ?array => $this->station === null ? null : [
                'id' => (int) $this->station->id,
                'name' => $this->station->name,
                'code' => $this->station->code,
                'role' => $this->station->role,
                'is_active' => (bool) $this->station->is_active,
            ]),
            'product_category' => $this->whenLoaded('productCategory', fn (): ?array => $this->productCategory === null ? null : [
                'id' => (int) $this->productCategory->id,
                'name' => $this->productCategory->name,
            ]),
            'product' => $this->whenLoaded('product', fn (): ?array => $this->product === null ? null : [
                'id' => (int) $this->product->id,
                'name' => $this->product->name,
                'sku' => $this->product->sku,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
