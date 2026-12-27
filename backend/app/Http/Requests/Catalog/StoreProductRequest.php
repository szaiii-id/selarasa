<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Models\Product;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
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

        foreach (['sku', 'default_variant_sku'] as $key) {
            if (is_string($this->input($key))) {
                $merge[$key] = Str::upper(trim($this->input($key)));
            }
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'category_id' => [
                'required',
                'integer',
                'min:1',
                // The category must be live and active.
                Rule::exists('product_categories', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],
            'name' => [
                'required',
                'string',
                'max:150',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $exists = Product::query()
                        ->whereRaw('lower(name) = lower(?)', [(string) $value])
                        ->exists();

                    if ($exists) {
                        $fail('The product name has already been taken.');
                    }
                },
            ],
            'sku' => ['required', 'string', 'max:100', Rule::unique('products', 'sku')],
            'stock_mode' => ['required', Rule::in(Product::STOCK_MODES)],
            'is_taxable' => ['sometimes', 'boolean'],
            'is_service_chargeable' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'allow_restock_on_refund' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'description' => ['sometimes', 'nullable', 'string'],
            'default_price' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'default_variant_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'default_variant_sku' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
                // Permanent uniqueness: soft-deleted variants keep their SKU.
                Rule::unique('product_variants', 'sku'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category_id.required' => 'Please select a product category.',
            'category_id.exists' => 'The selected category does not exist or is inactive.',
            'name.required' => 'The product name is required.',
            'sku.required' => 'The SKU is required.',
            'sku.unique' => 'This SKU is already assigned to another product.',
            'stock_mode.in' => 'The stock mode must be one of: recipe, direct, none.',
            'default_price.required' => 'The default variant price is required.',
            'default_price.regex' => 'The price must be a positive amount with at most two decimals.',
            'default_variant_sku.unique' => 'This variant SKU is already in use.',
        ];
    }
}
