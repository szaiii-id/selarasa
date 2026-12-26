<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\StockOpname;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockOpnameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', StockOpname::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('scope_type') === null || $this->input('scope_type') === '') {
            $this->merge(['scope_type' => StockOpname::SCOPE_FULL]);
        }

        if ($this->input('scope_type') !== null) {
            $this->merge(['scope_type' => strtolower(trim((string) $this->input('scope_type')))]);
        }

        if (is_string($this->input('notes'))) {
            $this->merge(['notes' => trim((string) $this->input('notes'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scope_type' => ['sometimes', 'string', Rule::in(StockOpname::SCOPE_TYPES)],
            'scope_meta' => ['sometimes', 'nullable', 'array'],
            'scope_meta.category_ids' => ['sometimes', 'array', 'min:1', 'max:100'],
            'scope_meta.category_ids.*' => ['integer', 'min:1'],
            'scope_meta.category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'scope_meta.raw_material_ids' => ['sometimes', 'array', 'min:1', 'max:1000'],
            'scope_meta.raw_material_ids.*' => ['integer', 'min:1'],
            'scope_meta.raw_material_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'category_ids' => ['sometimes', 'array', 'min:1', 'max:100'],
            'category_ids.*' => ['integer', 'min:1'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'raw_material_ids' => ['sometimes', 'array', 'min:1', 'max:1000'],
            'raw_material_ids.*' => ['integer', 'min:1'],
            'raw_material_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_blind_count' => ['sometimes', 'boolean'],
        ];
    }
}
