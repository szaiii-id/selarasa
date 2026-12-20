<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\Unit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('code') && is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => [
                'required',
                'string',
                'max:20',
                Rule::unique('units', 'code')->ignore($this->route('unit')),
            ],
            'name' => ['required', 'string', 'max:100'],
            'dimension' => ['required', Rule::in(Unit::DIMENSIONS)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.unique' => 'This unit code already exists.',
            'dimension.in' => 'The dimension must be one of: '.implode(', ', Unit::DIMENSIONS).'.',
        ];
    }
}
