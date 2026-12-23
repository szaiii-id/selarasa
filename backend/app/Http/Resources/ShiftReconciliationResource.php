<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CashierShiftReconciliation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Frozen Z-Report. `post_close_voids` is a dynamic block computed from orders
 * and never persisted into this snapshot.
 *
 * @mixin CashierShiftReconciliation
 */
class ShiftReconciliationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $varianceStatus = match (true) {
            bccomp((string) $this->variance, '0', 2) < 0 => 'short',
            bccomp((string) $this->variance, '0', 2) > 0 => 'over',
            default => 'balanced',
        };

        $postCloseVoids = $this->resource instanceof CashierShiftReconciliation
            ? $this->resource->getAttribute('postCloseVoids')
            : null;

        return [
            'id' => $this->id,
            'shift_id' => $this->cashier_shift_id,
            'outlet_id' => $this->outlet_id,
            'reconciliation_type' => $this->reconciliation_type,
            'blind_close_applied' => (bool) $this->blind_close_applied,
            'requires_variance_note' => (bool) $this->requires_variance_note,
            'variance_note' => $this->whenLoaded('note', fn (): ?string => $this->note?->note),
            'variance_status' => $varianceStatus,
            'opening_balance' => $this->opening_balance,
            'cash_sales_gross' => $this->cash_sales_gross,
            'in_shift_void_cash_total' => $this->in_shift_void_cash_total,
            'aggregator_sales_total' => $this->aggregator_sales_total,
            'in_shift_void_aggregator_total' => $this->in_shift_void_aggregator_total,
            'cash_in_total' => $this->cash_in_total,
            'cash_out_total' => $this->cash_out_total,
            'expected_balance' => $this->expected_balance,
            'closing_balance' => $this->closing_balance,
            'variance' => $this->variance,
            'cash_rounding_total' => $this->cash_rounding_total,
            'non_cash_direct_sales_total' => $this->non_cash_direct_sales_total,
            'in_shift_void_non_cash_direct_total' => $this->in_shift_void_non_cash_direct_total,
            'payment_method_breakdown' => $this->payment_method_breakdown_snapshot,
            'order_count_completed' => $this->order_count_completed,
            'order_count_voided_in_shift' => $this->order_count_voided_in_shift,
            'cash_movement_count' => $this->cash_movement_count,
            'reversal_count' => $this->reversal_count,
            'channel_breakdown' => $this->channel_breakdown_snapshot,
            'handover_segments' => $this->handover_segments_snapshot,
            'denomination_breakdown' => $this->denomination_breakdown,
            'post_close_voids' => $this->when($postCloseVoids !== null, fn (): mixed => $postCloseVoids),
            'shift_ended_at' => $this->shift_ended_at->toIso8601String(),
            'reconciled_at' => $this->reconciled_at->toIso8601String(),
        ];
    }
}
