<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared date-range filters for every report endpoint (FR-REP-01).
 */
class ReportRangeRequest extends FormRequest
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
            'channel_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
