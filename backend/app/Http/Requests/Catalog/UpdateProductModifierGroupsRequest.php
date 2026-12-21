<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductModifierGroupsRequest extends FormRequest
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
            'groups' => ['present', 'array', 'max:20'],
            'groups.*.modifier_group_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('modifier_groups', 'id')->whereNull('deleted_at'),
            ],
            'groups.*.min_select_override' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'groups.*.max_select_override' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'groups.*.sort_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'groups.max' => 'A product can have at most 20 modifier groups.',
            'groups.*.modifier_group_id.distinct' => 'A modifier group may be attached only once per product.',
            'groups.*.modifier_group_id.exists' => 'The modifier group does not exist.',
        ];
    }
}
