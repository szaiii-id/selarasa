<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

class InventorySummaryReportRequest extends InventoryReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'only_with_movements' => ['sometimes', 'nullable', 'boolean'],
        ]);
    }
}
