<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOutletProductVariantRequest extends FormRequest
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
            'price' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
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
            'price.required' => 'The outlet price is required.',
            'price.regex' => 'The price must be a positive amount with at most two decimals.',
        ];
    }
}
