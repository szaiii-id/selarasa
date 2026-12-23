<?php

declare(strict_types=1);

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Cash drawer movement. Supervisor credentials are optional fields: the
 * service decides when they are required (large cash-out / cash-in reversal).
 */
class CashMovementRequest extends FormRequest
{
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
            'type' => ['required', 'string', 'in:CASH_IN,CASH_OUT'],
            'category' => ['required', 'string', 'max:32'],
            'amount' => ['required', 'string', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'reference_note' => ['nullable', 'string', 'max:64'],
            'approval_username' => ['nullable', 'string', 'max:100'],
            'approval_pin' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.regex' => 'The amount must be a positive amount with at most two decimals.',
            'reason.min' => 'The reason must be at least 5 characters.',
            'idempotency_key.required' => 'The Idempotency-Key header is required.',
        ];
    }
}
