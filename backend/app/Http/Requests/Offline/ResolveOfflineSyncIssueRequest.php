<?php

declare(strict_types=1);

namespace App\Http\Requests\Offline;

use Illuminate\Foundation\Http\FormRequest;

class ResolveOfflineSyncIssueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('resolution_note'))) {
            $this->merge(['resolution_note' => trim((string) $this->input('resolution_note'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'resolution_note' => ['required', 'string', 'max:1000'],
        ];
    }
}
