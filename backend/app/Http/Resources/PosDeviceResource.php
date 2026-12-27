<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PosDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PosDevice
 */
class PosDeviceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'outlet_id' => (int) $this->outlet_id,
            'device_uuid' => (string) $this->device_uuid,
            'device_code' => (string) $this->device_code,
            'label' => (string) $this->label,
            'is_active' => (bool) $this->is_active,
            'last_catalog_version' => $this->last_catalog_version,
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
            'last_synced_at' => $this->last_synced_at?->toIso8601String(),
            'deactivated_by' => $this->deactivated_by,
            'deactivated_at' => $this->deactivated_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
