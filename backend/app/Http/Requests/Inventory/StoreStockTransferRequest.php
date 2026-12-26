<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\StockTransfer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', StockTransfer::class) ?? false;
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
            'source_outlet_id' => ['sometimes', 'nullable', 'integer', 'exists:outlets,id'],
            'destination_outlet_id' => ['required', 'integer', 'min:1', 'exists:outlets,id'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'discrepancy_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.raw_material_id' => ['required', 'integer', 'min:1'],
            'items.*.sent_qty' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'items.*.input_unit_id' => ['sometimes', 'nullable', 'integer', Rule::exists('units', 'id')->where('is_active', true)],
            'items.*.input_qty' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
        ];
    }
}
