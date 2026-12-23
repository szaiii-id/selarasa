<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

class ShiftsReportRequest extends ReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);
    }
}
