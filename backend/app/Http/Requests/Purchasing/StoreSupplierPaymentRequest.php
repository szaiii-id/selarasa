<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchasing;

use App\Models\SupplierPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupplierPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('payment_method'))) {
            $this->merge(['payment_method' => strtolower(trim((string) $this->input('payment_method')))]);
        }
        if (is_string($this->input('reference_number'))) {
            $this->merge(['reference_number' => trim((string) $this->input('reference_number'))]);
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
            'supplier_invoice_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:supplier_invoices,id'],
            'invoice_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:supplier_invoices,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', 'string', Rule::in(SupplierPayment::METHODS)],
            'payment_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'reference_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
