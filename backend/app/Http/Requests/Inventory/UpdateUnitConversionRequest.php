<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUnitConversionRequest extends FormRequest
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
            'ingredient_id' => [
                'nullable',
                'integer',
                Rule::exists('raw_materials', 'id')->whereNull('deleted_at'),
            ],
            'from_unit_id' => [
                'required',
                'integer',
                Rule::exists('units', 'id'),
                Rule::unique('unit_conversions', 'from_unit_id')
                    ->where('to_unit_id', $this->input('to_unit_id'))
                    ->where(fn ($query) => $this->filled('ingredient_id')
                        ? $query->where('ingredient_id', $this->input('ingredient_id'))
                        : $query->whereNull('ingredient_id'))
                    ->ignore($this->route('unit_conversion')),
            ],
            'to_unit_id' => [
                'required',
                'integer',
                'different:from_unit_id',
                Rule::exists('units', 'id'),
            ],
            'multiplier' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'lt:100000000000000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to_unit_id.different' => 'The source and target unit must be different.',
            'multiplier.gt' => 'The multiplier must be greater than zero.',
            'multiplier.decimal' => 'The multiplier supports at most 4 decimal places.',
        ];
    }
}
