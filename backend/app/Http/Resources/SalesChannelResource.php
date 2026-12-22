<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SalesChannel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SalesChannel */
class SalesChannelResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * `outlet_setting` is omitted unless the current outlet's configuration
     * was eager loaded, and is null when that outlet has no row yet.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'channel_type' => $this->channel_type,
            'is_default' => $this->is_default,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'version' => $this->version,
            'outlet_setting' => $this->whenLoaded(
                'outletConfigs',
                fn ($configs) => $configs->first() !== null
                    ? new OutletSalesChannelResource($configs->first())
                    : null
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
