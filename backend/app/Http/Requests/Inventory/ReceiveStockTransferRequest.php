<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceiveStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('discrepancy_notes'))) {
            $this->merge(['discrepancy_notes' => trim((string) $this->input('discrepancy_notes'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'discrepancy_resolution' => ['sometimes', 'nullable', 'string', Rule::in(StockTransfer::RESOLUTIONS)],
            'discrepancy_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.raw_material_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.received_qty' => ['required', 'numeric', 'min:0'],
            'items.*.discrepancy_reason' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(StockTransferItem::DISCREPANCY_REASONS),
            ],
        ];
    }
}
