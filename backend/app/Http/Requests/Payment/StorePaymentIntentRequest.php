<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use App\Models\PaymentIntent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POS dynamic QRIS payment intent payload (PRD-SR-PAY-003 §10.2).
 */
class StorePaymentIntentRequest extends FormRequest
{
    private const MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source_type' => ['required', 'string', Rule::in([
                PaymentIntent::SOURCE_DIRECT_CHECKOUT,
                PaymentIntent::SOURCE_OPEN_BILL,
            ])],
            'open_bill_id' => ['required_if:source_type,'.PaymentIntent::SOURCE_OPEN_BILL, 'prohibited_if:source_type,'.PaymentIntent::SOURCE_DIRECT_CHECKOUT, 'integer', 'min:1'],
            'expected_bill_version' => ['required_if:source_type,'.PaymentIntent::SOURCE_OPEN_BILL, 'prohibited_if:source_type,'.PaymentIntent::SOURCE_DIRECT_CHECKOUT, 'integer', 'min:0'],
            'sales_channel_id' => ['required_if:source_type,'.PaymentIntent::SOURCE_DIRECT_CHECKOUT, 'prohibited_if:source_type,'.PaymentIntent::SOURCE_OPEN_BILL, 'integer', 'min:1'],
            'expected_grand_total' => ['required_if:source_type,'.PaymentIntent::SOURCE_DIRECT_CHECKOUT, 'prohibited_if:source_type,'.PaymentIntent::SOURCE_OPEN_BILL, 'string', 'regex:'.self::MONEY_PATTERN],
            'customer_note' => ['nullable', 'string', 'max:255'],
            'items' => ['required_if:source_type,'.PaymentIntent::SOURCE_DIRECT_CHECKOUT, 'prohibited_if:source_type,'.PaymentIntent::SOURCE_OPEN_BILL, 'array', 'min:1', 'max:100'],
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
            'expected_grand_total.regex' => 'The expected grand total must be a non-negative amount with at most two decimals.',
        ];
    }
}
