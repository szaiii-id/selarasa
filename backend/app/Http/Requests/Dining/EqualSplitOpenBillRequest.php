<?php

declare(strict_types=1);

namespace App\Http\Requests\Dining;

use Illuminate\Foundation\Http\FormRequest;

class EqualSplitOpenBillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:0'],
            'parts' => ['required', 'integer', 'min:2', 'max:20'],
            'reason' => ['nullable', 'string', 'max:255'],
            'approval_username' => ['nullable', 'string', 'max:100'],
            'approval_pin' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
        ];
    }
}
