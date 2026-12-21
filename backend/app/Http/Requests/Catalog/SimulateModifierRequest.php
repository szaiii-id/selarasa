<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SimulateModifierRequest extends FormRequest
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
            'variant_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists('product_variants', 'id')->whereNull('deleted_at'),
            ],
            'selected_option_ids' => ['sometimes', 'array', 'max:50'],
            'selected_option_ids.*' => [
                'integer',
                'min:1',
                'distinct',
                Rule::exists('modifier_options', 'id')->whereNull('deleted_at'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'variant_id.exists' => 'The selected variant does not exist.',
            'selected_option_ids.max' => 'A simulation can select at most 50 modifier options.',
            'selected_option_ids.*.distinct' => 'Each modifier option may be selected only once.',
            'selected_option_ids.*.exists' => 'The selected modifier option does not exist.',
        ];
    }
}
