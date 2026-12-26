<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchasing;

use App\Models\GoodsReceipt;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexGoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('per_page') && ! is_array($this->input('per_page'))) {
            $this->merge(['per_page' => max(1, min((int) $this->input('per_page'), 100))]);
        }
        if (is_string($this->input('search'))) {
            $this->merge(['search' => trim((string) $this->input('search'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', 'nullable', 'string', Rule::in([
                GoodsReceipt::STATUS_DRAFT,
                GoodsReceipt::STATUS_POSTED,
                GoodsReceipt::STATUS_CANCELLED,
            ])],
            'purchase_order_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }
}
