<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

class InventoryAdjustmentsReportRequest extends InventoryReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'raw_material_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:raw_materials,id'],
            'direction' => ['sometimes', 'nullable', 'string', 'in:surplus,deficit,all'],
            'include_reversed' => ['sometimes', 'nullable', 'boolean'],
        ]);
    }
}
