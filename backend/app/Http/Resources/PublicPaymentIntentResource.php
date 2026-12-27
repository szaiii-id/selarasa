<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PaymentIntent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public remote intent payload for the /pay/:token page.
 *
 * @mixin PaymentIntent
 */
class PublicPaymentIntentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $showInstructions = in_array($this->status, [
            PaymentIntent::STATUS_PENDING,
            PaymentIntent::STATUS_PENDING_REVIEW,
        ], true);

        return [
            'uuid' => $this->uuid,
            'status' => $this->status,
            'payment_method' => $this->payment_method,
            'channel_provider' => $this->channel_provider,
            'provider' => $this->provider,
            'amount' => $this->amount,
            'captured_amount' => $this->captured_amount,
            'expires_at' => $this->expires_at->toIso8601String(),
            'provider_expires_at' => $this->provider_expires_at?->toIso8601String(),
            'fraud_status' => $this->fraud_status,
            'failure_reason' => $this->failure_reason,
            'instruction_payload' => $showInstructions ? ($this->instruction_payload ?? []) : null,
            'masked_card' => $this->masked_card,
            'card_type' => $this->card_type,
            'card_bank' => $this->card_bank,
            'approval_code' => $this->approval_code,
            'settled_order_id' => $this->settled_order_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
