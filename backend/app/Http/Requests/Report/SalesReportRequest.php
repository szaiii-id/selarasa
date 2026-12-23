<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

class SalesReportRequest extends ReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'payment_method' => ['sometimes', 'nullable', 'string', 'in:cash,external_aggregator'],
        ]);
    }
}
