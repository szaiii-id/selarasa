<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchasing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReplaceSupplierItemsRequest extends FormRequest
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
            'items' => ['present', 'array', 'max:1000'],
            'items.*.raw_material_id' => ['required', 'integer', 'min:1', 'distinct', 'exists:raw_materials,id'],
            'items.*.supplier_sku' => ['sometimes', 'nullable', 'string', 'max:60'],
            'items.*.purchase_unit_id' => ['sometimes', 'nullable', 'integer', Rule::exists('units', 'id')],
            'items.*.conversion_factor' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'items.*.last_unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.min_order_qty' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'items.*.is_active' => ['sometimes', 'boolean'],
        ];
    }
}
