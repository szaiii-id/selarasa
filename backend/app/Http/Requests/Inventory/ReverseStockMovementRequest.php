<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;

class ReverseStockMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('reason') !== null) {
            $this->merge(['reason' => trim((string) $this->input('reason'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => [
                'required',
                'string',
                'min:3',
                'max:255',
                'not_regex:/^\s*$/',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'You must explain why this movement is reversed.',
            'reason.min' => 'The reason must be at least 3 characters long.',
            'reason.max' => 'The reason is too long (maximum 255 characters).',
            'reason.not_regex' => 'The reason cannot be empty or whitespace only.',
        ];
    }
}
