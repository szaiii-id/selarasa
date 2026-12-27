<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;

class StorePaymentLinkRequest extends FormRequest
{
    private const MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = ['idempotency_key' => $this->header('Idempotency-Key')];

        if (! $this->has('ttl_minutes') && $this->has('expires_in_minutes')) {
            $merge['ttl_minutes'] = $this->input('expires_in_minutes');
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sales_channel_id' => ['required', 'integer', 'min:1'],
            'expected_grand_total' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'customer_note' => ['nullable', 'string', 'max:255'],
            'customer_label' => ['nullable', 'string', 'max:120'],
            'fulfillment_mode' => ['sometimes', 'string', 'in:immediate,preorder'],
            'suppress_kds' => ['sometimes', 'boolean'],
            'allowed_channels' => ['sometimes', 'array', 'min:1', 'max:3'],
            'allowed_channels.*' => ['string', 'distinct', 'in:va,ewallet,card_3ds,card,e_wallet'],
            'ttl_minutes' => ['sometimes', 'integer', 'min:1', 'max:10080'],
            'expires_in_minutes' => ['sometimes', 'integer', 'min:1', 'max:10080'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.variant_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.selected_option_ids' => ['sometimes', 'array', 'max:50'],
            'items.*.selected_option_ids.*' => ['integer', 'min:1', 'distinct'],
            'items.*.notes' => ['nullable', 'string', 'max:200'],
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
