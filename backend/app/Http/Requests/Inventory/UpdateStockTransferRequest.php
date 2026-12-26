<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['notes', 'discrepancy_notes'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => trim((string) $this->input($key))]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'discrepancy_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['sometimes', 'array', 'min:1', 'max:1000'],
            'items.*.raw_material_id' => ['required', 'integer', 'min:1'],
            'items.*.sent_qty' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'items.*.input_unit_id' => ['sometimes', 'nullable', 'integer', Rule::exists('units', 'id')->where('is_active', true)],
            'items.*.input_qty' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
        ];
    }
}
