<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Support\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Back Office payment intent view: never exposes qr_string/qr_image_url.
 *
 * @mixin PaymentIntent
 */
class PaymentIntentBackOfficeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $refunds = $this->relationLoaded('refunds') ? $this->refunds : collect();
        $succeeded = '0.00';
        $outstanding = '0.00';
        $hasManual = false;
        $hasProcessing = false;

        foreach ($refunds as $refund) {
            if ($refund->status === PaymentRefund::STATUS_SUCCEEDED) {
                $succeeded = bcadd($succeeded, (string) $refund->amount, BcMath::SCALE);
            } elseif (in_array($refund->status, [
                PaymentRefund::STATUS_REQUESTED,
                PaymentRefund::STATUS_PROCESSING,
                PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED,
            ], true)) {
                $outstanding = bcadd($outstanding, (string) $refund->amount, BcMath::SCALE);
                $hasManual = $hasManual || $refund->status === PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED;
                $hasProcessing = true;
            }
        }

        $succeeded = BcMath::round($succeeded, BcMath::MONEY_SCALE);
        $outstanding = BcMath::round($outstanding, BcMath::MONEY_SCALE);
        $captured = $this->captured_amount !== null ? BcMath::round((string) $this->captured_amount, BcMath::MONEY_SCALE) : null;

        $refundStatus = 'none';

        if ($captured !== null) {
            if (bccomp($succeeded, $captured, BcMath::MONEY_SCALE) === 0 && bccomp($captured, '0', BcMath::MONEY_SCALE) > 0) {
                $refundStatus = 'refunded';
            } elseif (bccomp($succeeded, '0', BcMath::MONEY_SCALE) > 0) {
                $refundStatus = 'partially_refunded';
            } elseif ($hasManual) {
                $refundStatus = 'manual_refund_required';
            } elseif ($hasProcessing) {
                $refundStatus = 'processing';
            }
        }

        return [
            'uuid' => $this->uuid,
            'outlet_id' => $this->outlet_id,
            'source_type' => $this->source_type,
            'status' => $this->status,
            'provider' => $this->provider,
            'payment_method' => $this->payment_method,
            'channel_provider' => $this->channel_provider,
            'is_shift_bound' => (bool) $this->is_shift_bound,
            'payment_link_id' => $this->payment_link_id,
            'cashier_shift_id' => $this->cashier_shift_id,
            'merchant_order_id' => $this->merchant_order_id,
            'external_payment_id' => $this->external_payment_id,
            'amount' => $this->amount,
            'captured_amount' => $this->captured_amount,
            'fraud_status' => $this->fraud_status,
            'dispute_status' => $this->dispute_status,
            'instruction_payload' => $this->instruction_payload,
            'masked_card' => $this->masked_card,
            'card_type' => $this->card_type,
            'card_bank' => $this->card_bank,
            'approval_code' => $this->approval_code,
            'estimated_mdr_amount' => $this->estimated_mdr_amount,
            'actual_mdr_amount' => $this->actual_mdr_amount,
            'open_bill_id' => $this->open_bill_id,
            'order_id' => $this->order_id,
            'settled_order_id' => $this->settled_order_id,
            'settled_after_shift_close' => (bool) $this->settled_after_shift_close,
            'unsettled_reason' => $this->unsettled_reason,
            'unsettled_detail' => $this->unsettled_detail,
            'unsettled_resolved_at' => $this->unsettled_resolved_at?->toIso8601String(),
            'unsettled_resolved_by_user_id' => $this->unsettled_resolved_by_user_id,
            'unsettled_resolution_note' => $this->unsettled_resolution_note,
            'failure_reason' => $this->failure_reason,
            'refund_status' => $refundStatus,
            'refund_succeeded_total' => $succeeded,
            'refund_outstanding_total' => $outstanding,
            'expires_at' => $this->expires_at->toIso8601String(),
            'provider_expires_at' => $this->provider_expires_at?->toIso8601String(),
            'captured_at' => $this->captured_at?->toIso8601String(),
            'settled_at' => $this->settled_at?->toIso8601String(),
            'created_by_user_id' => $this->created_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'refunds' => $this->whenLoaded('refunds', fn (): array => $this->refunds
                ->map(static fn (PaymentRefund $refund): array => (new PaymentRefundResource($refund))->toArray(new Request))
                ->all()),
        ];
    }
}
