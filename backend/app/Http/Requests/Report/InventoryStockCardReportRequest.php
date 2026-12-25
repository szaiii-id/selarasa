<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

use App\Models\StockMovement;
use Illuminate\Validation\Rule;

class InventoryStockCardReportRequest extends InventoryReportRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'raw_material_id' => ['required', 'integer', 'min:1', 'exists:raw_materials,id'],
            'movement_type' => ['sometimes', 'nullable', 'string', Rule::in(StockMovement::TYPES)],
        ]);
    }
}
