<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use App\Models\PaymentRefund;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Back Office refund request payload (PRD-SR-PAY-003 §9, §10.2).
 */
class StorePaymentRefundRequest extends FormRequest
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
            'refund_type' => ['required', 'string', Rule::in([
                PaymentRefund::TYPE_FULL,
                PaymentRefund::TYPE_PARTIAL,
            ])],
            'amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'reason' => ['required', 'string', 'min:1', 'max:255'],
            'items' => ['sometimes', 'nullable', 'array', 'max:100'],
            'items.*.order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'allocations' => ['sometimes', 'nullable', 'array', 'max:20'],
            'allocations.*.payment_id' => ['required_without:allocations.*.order_payment_id', 'integer', 'min:1'],
            'allocations.*.order_payment_id' => ['required_without:allocations.*.payment_id', 'integer', 'min:1'],
            'allocations.*.amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'restock' => ['sometimes', 'boolean'],
            'restock_items' => ['sometimes', 'nullable', 'array', 'max:100'],
            'restock_items.*.order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'restock_items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'restock_items.*.restock_qty' => ['nullable', 'integer', 'min:1'],
            'manual_reference' => ['sometimes', 'nullable', 'string', 'max:128'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:128'],
            'manual_note' => ['sometimes', 'nullable', 'string', 'max:255'],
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
