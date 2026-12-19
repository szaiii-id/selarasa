<?php

declare(strict_types=1);

namespace App\Http\Requests\Shift;

use App\Models\CashierShift;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexCashierShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', CashierShift::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('per_page') && ! is_array($this->input('per_page'))) {
            $this->merge([
                'per_page' => max(1, min((int) $this->input('per_page'), 100)),
            ]);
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
            'status' => ['sometimes', 'nullable', Rule::in([CashierShift::STATUS_OPEN, CashierShift::STATUS_CLOSED])],
            'user_id' => ['sometimes', 'nullable', 'uuid'],
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }
}
