<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CashierShift;
use App\Models\CashierShiftHandover;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Cashier shift for Back Office and authorised POS readers.
 *
 * All money is a bcmath string: the frontend never parses it as a float.
 *
 * @mixin CashierShift
 */
class CashierShiftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'user_id' => $this->user_id,
            'shift_id' => $this->shift_id,
            'opening_balance' => $this->opening_balance,
            'closing_balance' => $this->closing_balance,
            'expected_balance' => $this->expected_balance,
            'variance' => $this->variance,
            'status' => $this->status,
            'version' => $this->version,
            'reconciliation_status' => $this->reconciliation_status,
            'open_bills_count' => (int) ($this->open_bills_count ?? 0),
            'notes' => $this->notes,
            'started_at' => $this->started_at->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),

            'user' => new UserResource($this->whenLoaded('user')),
            'shift' => new ShiftResource($this->whenLoaded('shift')),
            'closed_by_user' => new UserResource($this->whenLoaded('closedByUser')),
            'reconciliation' => new ShiftReconciliationResource($this->whenLoaded('reconciliation')),

            'handovers' => $this->whenLoaded('handovers', function () {
                return $this->handovers->map(fn (CashierShiftHandover $handover): array => [
                    'id' => $handover->id,
                    'from_user_id' => $handover->from_user_id,
                    'to_user_id' => $handover->to_user_id,
                    'amount_counted' => $handover->amount_counted,
                    'expected_at_handover' => $handover->expected_at_handover,
                    'variance_at_handover' => $handover->variance_at_handover,
                    'blind_close_applied' => (bool) $handover->blind_close_applied,
                    'denomination_breakdown' => $handover->denomination_breakdown,
                    'notes' => $handover->notes,
                    'counted_at' => $handover->counted_at?->toIso8601String(),
                    'created_at' => $handover->created_at?->toIso8601String(),
                    'from_user' => [
                        'id' => $handover->fromUser?->id,
                        'name' => $handover->fromUser?->name,
                    ],
                    'to_user' => [
                        'id' => $handover->toUser?->id,
                        'name' => $handover->toUser?->name,
                    ],
                ]);
            }),
        ];
    }
}
