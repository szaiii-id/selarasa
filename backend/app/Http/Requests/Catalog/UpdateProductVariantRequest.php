<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UpdateProductVariantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if (is_string($this->input('name'))) {
            $merge['name'] = trim($this->input('name'));
        }

        if (is_string($this->input('sku'))) {
            $merge['sku'] = Str::upper(trim($this->input('sku')));
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $variantId = (int) $this->route('variant');

        return [
            'name' => ['sometimes', 'string', 'max:100'],
            'sku' => [
                'sometimes',
                'string',
                'max:100',
                // Permanent uniqueness: soft-deleted variants keep their SKU.
                Rule::unique('product_variants', 'sku')->ignore($variantId),
            ],
            'default_price' => ['sometimes', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sku.unique' => 'This variant SKU is already in use.',
            'default_price.regex' => 'The price must be a positive amount with at most two decimals.',
        ];
    }
}
