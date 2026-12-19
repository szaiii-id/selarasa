<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Models\RawMaterial;
use Illuminate\Foundation\Http\FormRequest;

class IndexCostHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewCostHistory', RawMaterial::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ];
    }
}
