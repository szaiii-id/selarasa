<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\KdsStation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin KdsStation */
class KdsStationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $activeTicketsCount = $this->resource->getAttribute('active_tickets_count');

        return [
            'id' => (int) $this->id,
            'outlet_id' => (int) $this->outlet_id,
            'code' => $this->code,
            'name' => $this->name,
            'role' => $this->role,
            'linked_printer_id' => $this->linked_printer_id === null ? null : (int) $this->linked_printer_id,
            'linked_printer' => $this->whenLoaded('linkedPrinter', fn (): ?array => $this->linkedPrinter === null ? null : [
                'id' => (int) $this->linkedPrinter->id,
                'name' => $this->linkedPrinter->name,
                'connection_type' => $this->linkedPrinter->connection_type,
                'supports_cash_drawer' => (bool) $this->linkedPrinter->supports_cash_drawer,
                'is_active' => (bool) $this->linkedPrinter->is_active,
            ]),
            'warning_minutes' => (int) $this->warning_minutes,
            'overdue_minutes' => (int) $this->overdue_minutes,
            'recall_window_minutes' => (int) $this->recall_window_minutes,
            'sound_enabled' => (bool) $this->sound_enabled,
            'is_default_for_role' => (bool) $this->is_default_for_role,
            'is_active' => (bool) $this->is_active,
            'active_tickets_count' => $this->when(
                $activeTicketsCount !== null,
                (int) $activeTicketsCount,
            ),
            'version' => (int) $this->version,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
