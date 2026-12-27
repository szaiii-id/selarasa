<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Models\Product;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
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
        $productId = (int) $this->route('id');

        // Keeping the current category must stay possible even after it was
        // deactivated, otherwise unrelated edits become unsaveable.
        $currentCategoryId = $productId > 0
            ? Product::query()->whereKey($productId)->value('category_id')
            : null;

        return [
            'category_id' => [
                'sometimes',
                'integer',
                'min:1',
                // The category must be live and either active or unchanged.
                Rule::exists('product_categories', 'id')
                    ->whereNull('deleted_at')
                    ->where(function ($query) use ($currentCategoryId): void {
                        $query->where('is_active', true);

                        if ($currentCategoryId !== null) {
                            $query->orWhere('id', $currentCategoryId);
                        }
                    }),
            ],
            'name' => [
                'sometimes',
                'string',
                'max:150',
                function (string $attribute, mixed $value, Closure $fail) use ($productId): void {
                    $exists = Product::query()
                        ->whereRaw('lower(name) = lower(?)', [(string) $value])
                        ->when($productId > 0, fn ($query) => $query->where('id', '!=', $productId))
                        ->exists();

                    if ($exists) {
                        $fail('The product name has already been taken.');
                    }
                },
            ],
            'sku' => [
                'sometimes',
                'string',
                'max:100',
                Rule::unique('products', 'sku')->ignore($productId),
            ],
            'stock_mode' => ['sometimes', Rule::in(Product::STOCK_MODES)],
            'is_taxable' => ['sometimes', 'boolean'],
            'is_service_chargeable' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'allow_restock_on_refund' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'description' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category_id.exists' => 'The selected category does not exist or is inactive.',
            'sku.unique' => 'This SKU is already assigned to another product.',
            'stock_mode.in' => 'The stock mode must be one of: recipe, direct, none.',
        ];
    }
}
