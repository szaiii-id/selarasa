<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

use App\Models\StockMovement;
use Illuminate\Validation\Rule;

class InventoryReportExportRequest extends InventoryReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'type' => ['required', 'string', 'in:summary,adjustments,waste,stock-card,variance'],
            'raw_material_id' => [
                'nullable',
                'integer',
                'min:1',
                'exists:raw_materials,id',
                'required_if:type,stock-card',
            ],
            'only_with_movements' => ['sometimes', 'nullable', 'boolean'],
            'direction' => ['sometimes', 'nullable', 'string', 'in:surplus,deficit,all'],
            'include_reversed' => ['sometimes', 'nullable', 'boolean'],
            'anchor_only' => ['sometimes', 'nullable', 'boolean'],
            'sort' => ['sometimes', 'nullable', 'string', 'in:name_asc,name_desc,variance_desc,variance_asc,variance_qty_desc,variance_qty_asc,actual_desc,actual_asc'],
            'movement_type' => ['sometimes', 'nullable', 'string', Rule::in(StockMovement::TYPES)],
        ]);
    }
}
