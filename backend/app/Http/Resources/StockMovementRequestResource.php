<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\StockMovementRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/** @mixin StockMovementRequest */
class StockMovementRequestResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // DL-01: the cost trail of a submitted request is valuation data.
        $role = $request->user()?->roleValue();
        $canViewValuation = in_array($role, [Role::Admin->value, Role::Manager->value], true);
        $payload = $this->payload;
        $visiblePayload = $canViewValuation
            ? $payload
            : Arr::except($payload, [
                'cost_input_mode',
                'gross_total_cost',
                'unit_cost',
                'discount_amount',
                'allocated_extra_cost',
            ]);

        return [
            'id' => $this->id,
            'status' => $this->status,
            'outlet_id' => $this->outlet_id,
            'raw_material_id' => $this->raw_material_id,
            'movement_type' => $this->movement_type,

            // The submitted input, exactly as it will be replayed on approval.
            'payload' => $visiblePayload,
            'quantity' => $payload['quantity'] ?? null,
            'input_qty' => $payload['input_qty'] ?? null,
            'input_unit_id' => $payload['input_unit_id'] ?? null,
            'cost_input_mode' => $this->when($canViewValuation, $payload['cost_input_mode'] ?? null),
            'gross_total_cost' => $this->when($canViewValuation, $payload['gross_total_cost'] ?? null),
            'unit_cost' => $this->when($canViewValuation, $payload['unit_cost'] ?? null),
            'discount_amount' => $this->when($canViewValuation, $payload['discount_amount'] ?? null),
            'allocated_extra_cost' => $this->when($canViewValuation, $payload['allocated_extra_cost'] ?? null),
            'reason' => $payload['reason'] ?? null,
            'reference_id' => $payload['reference_id'] ?? null,

            // Review context.
            'variance_percent' => $this->variance_percent,
            'unit_cost_snapshot' => $this->when($canViewValuation, $this->unit_cost_snapshot),
            'wac_before' => $this->when($canViewValuation, $this->wac_before),

            'request_fingerprint' => $this->request_fingerprint,
            'resulting_movement_id' => $this->resulting_movement_id,
            'review_note' => $this->review_note,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),

            'requested_by' => $this->whenLoaded('requestedBy', fn () => [
                'id' => $this->requestedBy->id,
                'name' => $this->requestedBy->name,
                'role' => $this->requestedBy->role,
            ]),
            'reviewed_by' => $this->whenLoaded('reviewedBy', fn () => $this->reviewedBy === null ? null : [
                'id' => $this->reviewedBy->id,
                'name' => $this->reviewedBy->name,
                'role' => $this->reviewedBy->role,
            ]),

            'raw_material' => new RawMaterialResource($this->whenLoaded('rawMaterial')),

            'resulting_movement' => new StockMovementResource($this->whenLoaded('resultingMovement')),

            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
