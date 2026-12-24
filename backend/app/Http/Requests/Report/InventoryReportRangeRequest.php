<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared date-range and pagination validation for inventory operational
 * reports (PRD-SR-REP-002).
 */
class InventoryReportRangeRequest extends FormRequest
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
            'preset' => ['sometimes', 'nullable', 'string', 'in:today,7d,30d,this_month,custom'],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'required_if:preset,custom'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'required_if:preset,custom', 'after_or_equal:date_from'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['only_with_movements', 'include_reversed'] as $key) {
            if (! $this->has($key) || ! is_string($this->input($key))) {
                continue;
            }

            $value = strtolower(trim((string) $this->input($key)));

            if (in_array($value, ['true', 'false'], true)) {
                $normalized[$key] = $value === 'true' ? '1' : '0';
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }
}
