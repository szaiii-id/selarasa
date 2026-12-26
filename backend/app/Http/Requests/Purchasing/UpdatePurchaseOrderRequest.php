<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchasing;

use App\Models\PurchaseOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePurchaseOrderRequest extends FormRequest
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
            'version' => ['required', 'integer', 'min:1'],
            'supplier_id' => ['sometimes', 'integer', 'min:1', 'exists:suppliers,id'],
            'order_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'expected_delivery_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'payment_terms_days_snapshot' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:180'],
            'tax_treatment' => ['sometimes', 'nullable', 'string', Rule::in(PurchaseOrder::TAX_TREATMENTS)],
            'tax_percent_snapshot' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'tax_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'is_tax_inclusive' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['sometimes', 'array', 'min:1', 'max:500'],
            'items.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.raw_material_id' => ['required_with:items', 'integer', 'min:1', 'distinct'],
            'items.*.purchase_unit_id' => ['sometimes', 'nullable', 'integer', Rule::exists('units', 'id')],
            'items.*.conversion_factor' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'items.*.ordered_input_qty' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.unit_price_gross' => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.line_discount_total' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
