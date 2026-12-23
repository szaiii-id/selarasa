<?php

declare(strict_types=1);

namespace App\Http\Requests\Order;

/**
 * Checkout payload: the quote cart plus the expected_* anti-silent-charge
 * values, payment instruction and the mandatory Idempotency-Key header.
 */
class StoreOrderRequest extends QuoteOrderRequest
{
    private const MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'expected_channel_config_hash' => ['required', 'string', 'max:80'],
            'expected_grand_total' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'customer_note' => ['nullable', 'string', 'max:255'],
            'items.*.expected_unit_price' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'items.*.expected_modifier_price_deltas' => ['nullable', 'array'],
            'expected_rounding_mode' => ['nullable', 'string', 'in:none,nearest_100,nearest_500,down_100,down_500'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.payment_method' => ['required', 'string', 'in:cash,qris,edc_debit,edc_credit,bank_transfer,external_aggregator'],
            'payments.*.amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'payments.*.cash_received' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'payments.*.external_reference' => ['nullable', 'string', 'max:64'],
            'payments.*.reference_number' => ['nullable', 'string', 'max:64'],
            'payments.*.issuer_label' => ['nullable', 'string', 'max:32'],
            'payments.*.card_last4' => ['nullable', 'string', 'regex:/^[0-9]{4}$/'],
            // Server-managed fields: the client must never inject them.
            'payments.*.provider' => ['prohibited'],
            'payments.*.external_payment_id' => ['prohibited'],
            'payments.*.rounding_amount' => ['prohibited'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'idempotency_key.required' => 'The Idempotency-Key header is required for checkout.',
            'idempotency_key.uuid' => 'The Idempotency-Key header must be a valid UUID.',
            'expected_grand_total.regex' => 'The expected grand total must be a non-negative amount with at most two decimals.',
        ]);
    }
}
