<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockMovement */
class StockMovementResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // DL-01: valuation recap fields are for admin/manager only.
        $role = $request->user()?->roleValue();
        $canViewValuation = in_array($role, [Role::Admin->value, Role::Manager->value], true);

        return [
            'id' => $this->id,
            'raw_material_id' => $this->raw_material_id,
            'user_id' => $this->user_id,
            'movement_type' => $this->movement_type,

            'quantity' => (float) $this->quantity,
            'balance_before' => (float) $this->balance_before,
            'balance_after' => (float) $this->balance_after,

            // Costing trail (decimal strings keep the 4-decimal precision).
            'qty_delta' => $this->qty_delta,
            'outlet_id' => $this->outlet_id,
            'input_unit_id' => $this->input_unit_id,
            'input_qty' => $this->input_qty,
            // DL-01: the cost trail (input totals, unit cost, WAC and
            // valuation snapshots, cost source) is admin/manager only. The
            // inventory role receives quantity fields without any Rp values.
            'cost_input_mode' => $this->when($canViewValuation, $this->cost_input_mode),
            'gross_total_cost' => $this->when($canViewValuation, $this->gross_total_cost),
            'discount_amount' => $this->when($canViewValuation, $this->discount_amount),
            'allocated_extra_cost' => $this->when($canViewValuation, $this->allocated_extra_cost),
            'net_total_cost' => $this->when($canViewValuation, $this->net_total_cost),
            'unit_cost_snapshot' => $this->when($canViewValuation, $this->unit_cost_snapshot),
            'wac_before' => $this->when($canViewValuation, $this->wac_before),
            'wac_after' => $this->when($canViewValuation, $this->wac_after),
            'value_before' => $this->when($canViewValuation, $this->value_before),
            'value_delta' => $this->when($canViewValuation, $this->value_delta),
            'value_after' => $this->when($canViewValuation, $this->value_after),
            'cost_source' => $this->when($canViewValuation, $this->cost_source),
            'reference_movement_id' => $this->reference_movement_id,
            'order_item_id' => $this->order_item_id,
            'is_reversal' => in_array($this->movement_type, ['REVERSAL', 'SALE_REVERSAL'], true),
            'reversed_by_movement_id' => $this->whenLoaded('reversal', fn () => $this->reversal?->id),
            'approved_by' => $this->approved_by,

            'reason' => $this->reason,
            'reference_id' => $this->reference_id,

            'created_at' => $this->created_at->toIso8601String(),
            'created_at_human' => $this->created_at->diffForHumans(),

            'raw_material' => new RawMaterialResource($this->whenLoaded('rawMaterial')),

            'user' => $this->whenLoaded('user', function () {
                return [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'role' => $this->user->role,
                ];
            }),
        ];
    }
}
