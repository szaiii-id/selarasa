<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\UnitConversion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexUnitConversionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', UnitConversion::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('per_page') && ! is_array($this->input('per_page'))) {
            $this->merge([
                'per_page' => max(1, min((int) $this->input('per_page'), 100)),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'ingredient_id' => ['sometimes', 'nullable', 'integer', 'exists:raw_materials,id', 'prohibits:scope'],
            'scope' => ['sometimes', 'nullable', Rule::in(['global', 'ingredient'])],
            'unit_id' => ['sometimes', 'nullable', 'integer', 'exists:units,id'],
            'is_active' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
            'all' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }
}
