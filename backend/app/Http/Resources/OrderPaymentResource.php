<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OrderPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderPayment
 */
class OrderPaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'payment_method' => $this->payment_method,
            'provider' => $this->provider,
            'payment_status' => $this->payment_status,
            'status' => $this->status,
            'amount' => $this->amount,
            'applied_amount' => $this->applied_amount,
            'tendered_amount' => $this->tendered_amount,
            'cash_received' => $this->cash_received,
            'change_amount' => $this->change_amount,
            'external_reference' => $this->external_reference,
            'reference_number' => $this->reference_number,
            'issuer_label' => $this->issuer_label,
            'card_last4' => $this->card_last4,
            'payment_intent_id' => $this->payment_intent_id,
            'voided_by' => $this->voided_by,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'void_reason' => $this->void_reason,
            'void_reference' => $this->void_reference,
            'paid_at' => $this->paid_at->toIso8601String(),
        ];
    }
}
