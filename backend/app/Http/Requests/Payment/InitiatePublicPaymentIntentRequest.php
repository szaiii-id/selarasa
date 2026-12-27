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
