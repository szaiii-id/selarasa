<?php

declare(strict_types=1);

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;

/**
 * X-Report request: cashiers must send supervisor credentials, admins and
 * managers do not.
 */
class XReportRequest extends FormRequest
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
            'approval_username' => ['nullable', 'string', 'max:100'],
            'approval_pin' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
        ];
    }
}
