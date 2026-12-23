<?php

declare(strict_types=1);

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;

class HandoverShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'to_user_id' => ['required', 'uuid', 'exists:users,id'],
            'to_user_pin' => ['required', 'string', 'size:6', 'regex:/^[0-9]+$/'],
            'pin_code' => ['required', 'string', 'size:6', 'regex:/^[0-9]+$/'],
            'amount_counted' => ['required', 'string', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'denomination_breakdown' => ['nullable', 'array'],
            'denomination_breakdown.*' => ['integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to_user_id.required' => 'Please select the cashier who will receive this shift.',
            'to_user_pin.required' => 'The receiving cashier must enter their PIN to confirm.',
            'amount_counted.required' => 'Please count the physical cash in the drawer before handing over.',
            'amount_counted.regex' => 'The counted amount must be a non-negative amount with at most two decimals.',
        ];
    }
}
