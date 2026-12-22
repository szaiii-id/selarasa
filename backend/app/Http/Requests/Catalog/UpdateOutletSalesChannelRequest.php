<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOutletSalesChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The controller authorizes against the resolved sales channel.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_active' => ['sometimes', 'boolean'],
            // Strict decimal form: no scientific notation, no more than two
            // decimals, and within the range the database constraint allows.
            'commission_percent' => ['sometimes', 'numeric', 'between:0,99.99', 'regex:/^\d{1,2}(\.\d{1,2})?$/'],
            'tax_rate_percent' => ['sometimes', 'numeric', 'between:0,100', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'service_charge_rate_percent' => ['sometimes', 'numeric', 'between:0,100', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'tax_inclusive' => ['sometimes', 'boolean'],
            'service_charge_taxable' => ['sometimes', 'boolean'],
            'expected_version' => ['required', 'integer', 'min:0'],
        ];
    }
}
