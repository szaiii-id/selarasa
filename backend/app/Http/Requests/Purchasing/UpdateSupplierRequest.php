<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchasing;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => trim((string) $this->input('code'))]);
        }
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'code' => ['sometimes', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{0,39}$/'],
            'name' => ['sometimes', 'string', 'min:1', 'max:150'],
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'npwp' => ['sometimes', 'nullable', 'string', 'max:40'],
            'payment_terms_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:180'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'bank_account_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'bank_account_holder' => ['sometimes', 'nullable', 'string', 'max:120'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
