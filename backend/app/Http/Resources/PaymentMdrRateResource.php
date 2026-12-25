<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PaymentMdrRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PaymentMdrRate
 */
class PaymentMdrRateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'provider' => $this->provider,
            'payment_method' => $this->payment_method,
            'min_amount' => $this->min_amount,
            'max_amount' => $this->max_amount,
            'percent_rate' => $this->percent_rate,
            'fixed_fee' => $this->fixed_fee,
            'fee_bearer' => $this->fee_bearer,
            'effective_from' => $this->effective_from->toIso8601String(),
            'effective_to' => $this->effective_to?->toIso8601String(),
            'created_by_user_id' => $this->created_by_user_id,
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
