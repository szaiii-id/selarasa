<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchasing;

use App\Models\GoodsReceiptItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateGoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'received_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'delivery_note_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['sometimes', 'array', 'min:1', 'max:500'],
            'items.*.purchase_order_item_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.raw_material_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.received_input_qty' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.rejected_input_qty' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.reject_reason' => ['sometimes', 'nullable', 'string', Rule::in(GoodsReceiptItem::REJECT_REASONS)],
            'items.*.reject_notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
