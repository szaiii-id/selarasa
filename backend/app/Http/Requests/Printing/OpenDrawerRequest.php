<?php

declare(strict_types=1);

namespace App\Http\Requests\Printing;

use Illuminate\Foundation\Http\FormRequest;

class OpenDrawerRequest extends FormRequest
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
            'reason' => ['required', 'string', 'min:5', 'max:255'],
            'approval_username' => ['sometimes', 'nullable', 'string', 'max:100'],
            'approval_pin' => ['sometimes', 'nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
            'source_job_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
