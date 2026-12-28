<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletSelfOrderSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OutletSelfOrderSetting */
class SelfOrderSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var OutletSelfOrderSetting $setting */
        $setting = $this->resource;

        return [
            'outlet_id' => (int) $setting->outlet_id,
            'self_order_enabled' => (bool) $setting->self_order_enabled,
            'self_order_require_confirmation' => (bool) $setting->self_order_require_confirmation,
            'self_order_sales_channel_id' => $setting->self_order_sales_channel_id !== null
                ? (int) $setting->self_order_sales_channel_id
                : null,
            'max_pending_per_table' => (int) $setting->max_pending_per_table,
            'max_items_per_request' => (int) $setting->max_items_per_request,
            'request_ttl_minutes' => (int) $setting->request_ttl_minutes,
            'version' => (int) $setting->version,
            'updated_by' => $setting->updated_by,
            'updated_at' => $setting->updated_at?->toIso8601String(),
        ];
    }
}
