<?php

declare(strict_types=1);

namespace App\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class StoreOrderPaymentRequest extends FormRequest
{
    private const MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = ['idempotency_key' => $this->header('Idempotency-Key')];

        if (! $this->has('payment_method') && $this->has('method')) {
            $merge['payment_method'] = $this->input('method');
        }

        if (! $this->has('amount') && $this->has('requested_amount')) {
            $merge['amount'] = $this->input('requested_amount');
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payment_method' => ['required', 'string', 'in:cash,edc,edc_debit,edc_credit,bank_transfer,qris,qris_dynamic'],
            'amount' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'requested_amount' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'applied_amount' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'tendered_amount' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'cash_received' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'reference_number' => ['nullable', 'string', 'max:64'],
            'reference_code' => ['nullable', 'string', 'max:64'],
            'approval_code' => ['nullable', 'string', 'max:64'],
            'external_reference' => ['nullable', 'string', 'max:64'],
            'issuer_label' => ['nullable', 'string', 'max:32'],
            'card_last4' => ['nullable', 'string', 'regex:/^[0-9]{4}$/'],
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
