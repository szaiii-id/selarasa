<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;

class InitiatePublicPaymentIntentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = ['idempotency_key' => $this->header('Idempotency-Key')];

        if (! $this->has('provider')) {
            $merge['provider'] = $this->input('bank')
                ?? $this->input('provider_code')
                ?? $this->input('wallet');
        }

        if (! $this->has('channel') && $this->has('payment_method')) {
            $merge['channel'] = $this->input('payment_method');
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'channel' => ['required', 'string', 'in:va,ewallet,card_3ds,card,e_wallet'],
            'provider' => ['nullable', 'string', 'max:40'],
            'idempotency_key' => ['required', 'uuid'],
            // PCI SAQ-A contract: raw cardholder data fields are forbidden.
            'pan' => ['prohibited'],
            'card_number' => ['prohibited'],
            'cardnumber' => ['prohibited'],
            'cvv' => ['prohibited'],
            'cvv2' => ['prohibited'],
            'cvc' => ['prohibited'],
            'security_code' => ['prohibited'],
            'expiry' => ['prohibited'],
            'expiry_date' => ['prohibited'],
            'expiry_month' => ['prohibited'],
            'expiry_year' => ['prohibited'],
            'exp_month' => ['prohibited'],
            'exp_year' => ['prohibited'],
            'card_exp' => ['prohibited'],
            'track_data' => ['prohibited'],
            'pin_block' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'idempotency_key.required' => 'The Idempotency-Key header is required.',
            'idempotency_key.uuid' => 'The Idempotency-Key header must be a valid UUID.',
        ];
    }
}
