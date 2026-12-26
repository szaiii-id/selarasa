<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\StockOpnameItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStockOpnameItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $items = $this->input('items');

        if (is_array($items)) {
            $normalized = [];

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    $normalized[$index] = $item;

                    continue;
                }

                if (isset($item['reason_code']) && is_string($item['reason_code'])) {
                    $item['reason_code'] = strtolower(trim($item['reason_code']));
                }

                if (isset($item['notes']) && is_string($item['notes'])) {
                    $item['notes'] = trim($item['notes']);
                }

                $normalized[$index] = $item;
            }

            $this->merge(['items' => $normalized]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1', 'max:1000'],
            'items.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.raw_material_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.counted_qty' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.input_unit_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('units', 'id')->where('is_active', true),
            ],
            'items.*.input_qty' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.reason_code' => ['sometimes', 'nullable', 'string', Rule::in(StockOpnameItem::REASON_CODES)],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
