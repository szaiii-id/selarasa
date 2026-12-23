<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CashierShift;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Blind-close allow-list for GET /pos/shifts/current while the shift is open.
 *
 * Deliberately excludes expected_balance, variance, closing_balance and every
 * aggregate that could reconstruct them. Applies to every role on /pos/*.
 * opening_balance is allowed (it is cash the cashier physically started with).
 *
 * @mixin CashierShift
 */
class PosBlindShiftResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'user_id' => $this->user_id,
            'shift_id' => $this->shift_id,
            'opening_balance' => $this->opening_balance,
            'status' => $this->status,
            'version' => $this->version,
            'reconciliation_status' => $this->reconciliation_status,
            'open_bills_count' => (int) ($this->open_bills_count ?? 0),
            'started_at' => $this->started_at->toIso8601String(),
            'user' => new UserResource($this->whenLoaded('user')),
            'shift' => new ShiftResource($this->whenLoaded('shift')),
        ];
    }
}
