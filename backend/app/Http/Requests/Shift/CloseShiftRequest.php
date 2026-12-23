<?php

declare(strict_types=1);

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Blind close: the client never sends expected_balance.
 */
class CloseShiftRequest extends FormRequest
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
            'expected_version' => ['required', 'integer', 'min:0'],
            'closing_balance' => ['required', 'string', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'pin_code' => ['required', 'string', 'size:6', 'regex:/^[0-9]+$/'],
            'denomination_breakdown' => ['nullable', 'array'],
            'denomination_breakdown.*' => ['integer', 'min:0'],
            'closing_note' => ['nullable', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'closing_balance.required' => 'Please enter the physical cash amount in the drawer.',
            'closing_balance.regex' => 'The closing balance must be a non-negative amount with at most two decimals.',
            'pin_code.required' => 'PIN code is required to authorize the shift closure.',
            'expected_version.required' => 'The shift version is required.',
            'idempotency_key.required' => 'The Idempotency-Key header is required.',
        ];
    }
}
