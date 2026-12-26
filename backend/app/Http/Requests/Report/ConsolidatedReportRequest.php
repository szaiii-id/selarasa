<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Shared validation for timezone-aware multi-outlet consolidated reports
 * (PRD-SR-MOU-002).
 */
class ConsolidatedReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if ($this->has('include_inactive')) {
            $value = filter_var($this->input('include_inactive'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($value !== null) {
                $normalized['include_inactive'] = $value;
            }
        }

        if (! $this->has('tz_mode') || $this->input('tz_mode') === null || $this->input('tz_mode') === '') {
            $normalized['tz_mode'] = 'outlet_local';
        }

        if (is_string($this->input('reference_timezone'))) {
            $normalized['reference_timezone'] = trim((string) $this->input('reference_timezone'));
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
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
            'outlet_ids' => ['sometimes', 'nullable', 'array', 'max:100'],
            'outlet_ids.*' => ['integer', 'min:1', 'exists:outlets,id'],
            'include_inactive' => ['sometimes', 'boolean'],
            'tz_mode' => ['sometimes', 'string', Rule::in(['outlet_local', 'reference_tz'])],
            'reference_timezone' => [
                'string',
                'max:64',
                'timezone',
                'required_if:tz_mode,reference_tz',
            ],
        ];
    }
}
