<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\Shift;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Back Office order monitoring row (all outlets).
 *
 * @mixin Order
 */
class OrderBackOfficeIndexResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'version' => $this->version,
            'outlet' => [
                'id' => $this->outlet_id,
                'code' => $this->whenLoaded('outlet', fn (): ?string => $this->outlet?->code),
                'name' => $this->whenLoaded('outlet', fn (): ?string => $this->outlet?->name),
            ],
            'cashier' => $this->whenLoaded('cashier', fn (): ?array => $this->cashier === null ? null : [
                'id' => $this->cashier->id,
                'name' => $this->cashier->name,
            ]),
            'cashier_shift_id' => $this->cashier_shift_id,
            'shift' => $this->whenLoaded('cashierShift', function (): ?array {
                $shift = $this->cashierShift;

                if ($shift === null) {
                    return null;
                }

                $master = $shift->shift;

                return [
                    'id' => $shift->id,
                    'name' => $master instanceof Shift ? $master->name : null,
                ];
            }),
            'channel' => [
                'id' => $this->sales_channel_id,
                'code' => $this->channel_code_snapshot,
                'name' => $this->channel_name_snapshot,
                'type' => $this->channel_type_snapshot,
            ],
            'item_count' => (int) ($this->items_count ?? 0),
            'payment_method' => $this->whenLoaded('payments', fn (): ?string => $this->payments->first()?->payment_method),
            'grand_total' => $this->grand_total,
            'commission_amount' => $this->commission_amount,
            'net_proceeds' => $this->net_proceeds,
            'merchant_payout_estimate' => $this->merchant_payout_estimate,
            'total_hpp' => $this->total_hpp_snapshot,
            'hpp_status' => $this->hpp_status,
            'is_grace_period_order' => (bool) $this->is_grace_period_order,
            'has_stock_warning' => (bool) $this->has_stock_warning,
            'is_remote_order' => (bool) $this->is_remote_order,
            'suppress_kds' => (bool) $this->suppress_kds,
            'kds_released_at' => $this->kds_released_at?->toIso8601String(),
            'inventory_deduction_status' => $this->inventory_deduction_status,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'voided_at' => $this->voided_at?->toIso8601String(),
        ];
    }
}
