<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\RawMaterial;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexRawMaterialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', RawMaterial::class) ?? false;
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
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
            'is_low_stock' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
            'is_out_of_stock' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
            'ids' => ['sometimes', 'array', 'max:100'],
            'ids.*' => ['integer', 'min:1'],
            'sort' => ['sometimes', 'nullable', 'string', Rule::in(['latest', 'name_asc'])],
        ];
    }
}
