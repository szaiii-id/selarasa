<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

use Illuminate\Validation\Rule;

class InventoryVarianceReportRequest extends InventoryReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'anchor_only' => ['sometimes', 'nullable', 'boolean'],
            'sort' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in([
                    'name_asc', 'name_desc',
                    'variance_desc', 'variance_asc',
                    'variance_qty_desc', 'variance_qty_asc',
                    'actual_desc', 'actual_asc',
                ]),
            ],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
    }
}
