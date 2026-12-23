<?php

declare(strict_types=1);

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Physical count for a shift already cut by a force close (`pending_count`).
 */
class ReconcileShiftRequest extends FormRequest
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
            'denomination_breakdown' => ['nullable', 'array'],
            'denomination_breakdown.*' => ['integer', 'min:0'],
            'notes' => ['nullable', 'string', 'min:5', 'max:255'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
