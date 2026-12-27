<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PaymentIntent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * POS payment intent payload (PRD-SR-PAY-003 §10).
 *
 * `qr_string` / `qr_image_url` are only exposed while the intent is pending;
 * provider credentials and internal snapshots are never serialized.
 *
 * @mixin PaymentIntent
 */
class PaymentIntentPosResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $pending = $this->status === PaymentIntent::STATUS_PENDING;

        return [
            'uuid' => $this->uuid,
            'source_type' => $this->source_type,
            'status' => $this->status,
            'provider' => $this->provider,
            'payment_method' => $this->payment_method,
            'channel_provider' => $this->channel_provider,
            'is_shift_bound' => (bool) $this->is_shift_bound,
            'payment_link_id' => $this->payment_link_id,
            'instruction_payload' => $this->instruction_payload,
            'fraud_status' => $this->fraud_status,
            'amount' => $this->amount,
            'captured_amount' => $this->captured_amount,
            'merchant_order_id' => $this->merchant_order_id,
            'open_bill_id' => $this->open_bill_id,
            'order_id' => $this->order_id,
            'qr_string' => $pending ? $this->qr_string : null,
            'qr_image_url' => $pending ? $this->qr_image_url : null,
            'expires_at' => $this->expires_at->toIso8601String(),
            'provider_expires_at' => $this->provider_expires_at?->toIso8601String(),
            'failure_reason' => $this->failure_reason,
            'unsettled_reason' => $this->unsettled_reason,
            'settled_order_id' => $this->settled_order_id,
            'last_polled_at' => $this->last_polled_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
