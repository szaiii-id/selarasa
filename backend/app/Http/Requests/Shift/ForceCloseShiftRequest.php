<?php

declare(strict_types=1);

namespace App\Http\Requests\Shift;

use App\Models\CashierShift;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Two-stage force close: closing_balance present reconciles now, null only
 * cuts the session (`pending_count`).
 */
class ForceCloseShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        $shift = CashierShift::query()->find($this->route('id'));

        // A missing shift returns true so the service can answer 409 with the
        // existing contract; no action runs against a missing model.
        return $shift ? ($this->user()?->can('forceClose', $shift) ?? false) : true;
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
            'closing_balance' => ['nullable', 'string', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'denomination_breakdown' => ['nullable', 'array'],
            'denomination_breakdown.*' => ['integer', 'min:0'],
            'notes' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'notes.required' => 'Please provide a reason for force closing this shift (e.g. device crash, cashier unreachable).',
            'closing_balance.regex' => 'The closing balance must be a non-negative amount with at most two decimals.',
            'idempotency_key.required' => 'The Idempotency-Key header is required.',
        ];
    }
}
