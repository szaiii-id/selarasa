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
            'payment' => ['required', 'array'],
            'payment.method' => ['required', 'string', 'in:cash,external_aggregator'],
            'payment.cash_received' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'payment.external_reference' => ['nullable', 'string', 'max:64'],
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
