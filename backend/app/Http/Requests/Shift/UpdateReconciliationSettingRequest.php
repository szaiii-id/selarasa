<?php

declare(strict_types=1);

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;

class UpdateReconciliationSettingRequest extends FormRequest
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
            'expected_version' => ['required', 'integer', 'min:0'],
            'cash_out_approval_threshold' => ['required', 'string', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'variance_note_threshold' => ['required', 'string', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
            'blind_close_enabled' => ['required', 'boolean'],
            'enforce_cash_out_balance_guard' => ['required', 'boolean'],
        ];
    }
}
