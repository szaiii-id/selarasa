<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

class ProductsReportRequest extends ReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'group_by' => ['sometimes', 'nullable', 'string', 'in:variant,product'],
            'sort_by' => ['sometimes', 'nullable', 'string', 'in:quantity,subtotal,gross_margin'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
    }
}
