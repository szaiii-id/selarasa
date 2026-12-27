<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;

class ReissuePaymentLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('ttl_minutes') && $this->has('expires_in_minutes')) {
            $this->merge(['ttl_minutes' => $this->input('expires_in_minutes')]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'allowed_channels' => ['sometimes', 'array', 'min:1', 'max:3'],
            'allowed_channels.*' => ['string', 'distinct', 'in:va,ewallet,card_3ds,card,e_wallet'],
            'customer_label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'ttl_minutes' => ['sometimes', 'integer', 'min:1', 'max:10080'],
            'expires_in_minutes' => ['sometimes', 'integer', 'min:1', 'max:10080'],
        ];
    }
}
