<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OfflineSyncIssue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OfflineSyncIssue
 */
class OfflineSyncIssueResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'outlet_id' => (int) $this->outlet_id,
            'order_id' => (int) $this->order_id,
            'pos_device_id' => $this->pos_device_id !== null ? (int) $this->pos_device_id : null,
            'severity' => (string) $this->severity,
            'issue_type' => (string) $this->issue_type,
            'status' => (string) $this->status,
            'details' => $this->details ?? [],
            'resolved_by' => $this->resolved_by,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'resolution_note' => $this->resolution_note,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
            'is_retryable' => $this->isDeferredType() && $this->status === OfflineSyncIssue::STATUS_OPEN,
            'order' => $this->whenLoaded('order', function (): ?array {
                if ($this->order === null) {
                    return null;
                }

                return [
                    'id' => (int) $this->order->id,
                    'order_number' => (string) $this->order->order_number,
                    'client_order_uuid' => $this->order->client_order_uuid,
                    'offline_ref_number' => $this->order->offline_ref_number,
                    'cashier_shift_id' => (int) $this->order->cashier_shift_id,
                    'completed_at' => $this->order->completed_at->toIso8601String(),
                    'offline_occurred_at' => $this->order->offline_occurred_at?->toIso8601String(),
                    'device_occurred_at' => $this->order->device_occurred_at?->toIso8601String(),
                    'grand_total' => (string) $this->order->grand_total,
                    'rounding_amount' => (string) $this->order->rounding_amount,
                    'status' => (string) $this->order->status,
                    'inventory_deduction_status' => (string) $this->order->inventory_deduction_status,
                    'sync_review_status' => (string) $this->order->sync_review_status,
                    'catalog_version_snapshot' => $this->order->catalog_version_snapshot,
                ];
            }),
            'device' => $this->whenLoaded('device', function (): ?array {
                if ($this->device === null) {
                    return null;
                }

                return [
                    'id' => (int) $this->device->id,
                    'device_code' => (string) $this->device->device_code,
                    'label' => (string) $this->device->label,
                    'is_active' => (bool) $this->device->is_active,
                ];
            }),
        ];
    }
}
