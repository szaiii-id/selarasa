<?php

declare(strict_types=1);

namespace App\Http\Requests\Offline;

use App\Models\OfflineSyncIssue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexOfflineSyncIssueRequest extends FormRequest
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
                OfflineSyncIssue::STATUS_OPEN,
                OfflineSyncIssue::STATUS_RESOLVED,
                OfflineSyncIssue::STATUS_IGNORED_INFO,
            ])],
            'severity' => ['sometimes', 'nullable', 'string', Rule::in([
                OfflineSyncIssue::SEVERITY_INFO,
                OfflineSyncIssue::SEVERITY_NEEDS_REVIEW,
            ])],
            'issue_type' => ['sometimes', 'nullable', 'string', Rule::in(OfflineSyncIssue::TYPES)],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }
}
