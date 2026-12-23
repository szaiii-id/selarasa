<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CashierShiftCashMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One cash drawer movement. No expected-balance fields are exposed.
 *
 * @mixin CashierShiftCashMovement
 */
class CashierShiftCashMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cashier_shift_id' => $this->cashier_shift_id,
            'type' => $this->type,
            'category' => $this->category,
            'amount' => $this->amount,
            'reason' => $this->reason,
            'reference_note' => $this->reference_note,
            'reverses_movement_id' => $this->reverses_movement_id,
            'approved_by_user_id' => $this->approved_by_user_id,
            'occurred_at' => $this->occurred_at->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'created_by' => $this->whenLoaded('createdBy', fn (): ?array => $this->createdBy === null ? null : [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ]),
            'approved_by' => $this->whenLoaded('approvedBy', fn (): ?array => $this->approvedBy === null ? null : [
                'id' => $this->approvedBy->id,
                'name' => $this->approvedBy->name,
            ]),
        ];
    }
}
