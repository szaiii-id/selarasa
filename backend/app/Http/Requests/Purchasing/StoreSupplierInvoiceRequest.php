<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchasing;

use Illuminate\Foundation\Http\FormRequest;

class StoreSupplierInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('invoice_number'))) {
            $this->merge(['invoice_number' => trim((string) $this->input('invoice_number'))]);
        }
        if (is_string($this->input('variance_reason'))) {
            $this->merge(['variance_reason' => trim((string) $this->input('variance_reason'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purchase_order_id' => ['required', 'integer', 'min:1', 'exists:purchase_orders,id'],
            'invoice_number' => ['required', 'string', 'min:1', 'max:80'],
            'invoice_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'variance_reason' => ['sometimes', 'nullable', 'string', 'min:3', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.billed_input_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price_gross' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'items.*.line_discount_total' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
