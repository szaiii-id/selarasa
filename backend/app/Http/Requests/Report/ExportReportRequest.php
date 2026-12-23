<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

class ExportReportRequest extends ReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'type' => ['required', 'string', 'in:sales,products,shifts'],
            'payment_method' => ['sometimes', 'nullable', 'string', 'in:cash,external_aggregator'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'group_by' => ['sometimes', 'nullable', 'string', 'in:variant,product'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['type' => (string) $this->route('type')]);
    }
}
