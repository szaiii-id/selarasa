<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;

class UpdateModifierOutletSettingRequest extends FormRequest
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
            'price_delta' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'is_available' => ['sometimes', 'boolean'],
            'unavailable_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'price_delta.required' => 'The outlet price delta is required.',
            'price_delta.regex' => 'The price delta must be a positive amount with at most two decimals.',
        ];
    }
}
