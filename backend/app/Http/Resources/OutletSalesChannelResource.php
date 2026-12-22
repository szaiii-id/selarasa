<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletSalesChannel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OutletSalesChannel */
class OutletSalesChannelResource extends JsonResource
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
            'sales_channel_id' => $this->sales_channel_id,
            'is_active' => $this->is_active,
            'commission_percent' => $this->commission_percent,
            'tax_rate_percent' => $this->tax_rate_percent,
            'service_charge_rate_percent' => $this->service_charge_rate_percent,
            'tax_inclusive' => $this->tax_inclusive,
            'service_charge_taxable' => $this->service_charge_taxable,
            'version' => $this->version,
            'updated_by' => $this->updated_by,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
