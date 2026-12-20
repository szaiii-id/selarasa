<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\DTOs\Recipe\RecipeCostResult;
use App\Enums\Role;
use App\Models\Product;
use App\Models\VariantRecipe;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexRecipeOverviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user->can('viewAny', VariantRecipe::class)) {
            return false;
        }

        // Financial filters are admin/manager only. Inventory gets an
        // explicit 403 instead of a silently ignored parameter, so it can
        // never infer a variant's cost or margin status from the result.
        return ! (
            $user->roleValue() === Role::Inventory->value
            && ($this->query->has('cost_status') || $this->query->has('margin_status'))
        );
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('per_page') && ! is_array($this->input('per_page'))) {
            $this->merge([
                'per_page' => max(1, min((int) $this->input('per_page'), 100)),
            ]);
        }

        if (is_string($this->input('search'))) {
            $this->merge(['search' => trim($this->input('search'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $boolean = Rule::in(['true', 'false', '1', '0']);

        return [
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category_id' => [
                'sometimes',
                'nullable',
                'integer',
                'min:1',
                Rule::exists('product_categories', 'id')->whereNull('deleted_at'),
            ],
            'stock_mode' => ['sometimes', 'nullable', Rule::in(Product::STOCK_MODES)],
            'is_active' => ['sometimes', 'nullable', $boolean],
            'has_recipe' => ['sometimes', 'nullable', $boolean],
            'cost_status' => [
                'sometimes',
                'nullable',
                Rule::in([
                    RecipeCostResult::COST_NOT_APPLICABLE,
                    RecipeCostResult::COST_MISSING_RECIPE,
                    RecipeCostResult::COST_INCOMPLETE,
                    RecipeCostResult::COST_COMPLETE,
                ]),
            ],
            'margin_status' => [
                'sometimes',
                'nullable',
                Rule::in([
                    RecipeCostResult::MARGIN_NOT_APPLICABLE,
                    RecipeCostResult::MARGIN_INCOMPLETE,
                    RecipeCostResult::MARGIN_PRICING_MISSING,
                    RecipeCostResult::MARGIN_UNPRICED,
                    RecipeCostResult::MARGIN_NEGATIVE,
                    RecipeCostResult::MARGIN_WARNING,
                    RecipeCostResult::MARGIN_HEALTHY,
                ]),
            ],
        ];
    }
}
