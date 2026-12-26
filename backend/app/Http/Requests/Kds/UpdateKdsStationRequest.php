<?php

declare(strict_types=1);

namespace App\Http\Requests\Kds;

use Illuminate\Foundation\Http\FormRequest;

class UpdateKdsStationRequest extends FormRequest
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
            'expected_version' => ['required', 'integer', 'min:1'],
            'code' => ['sometimes', 'required', 'string', 'max:40', 'regex:/^[a-z0-9][a-z0-9_-]*$/'],
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'role' => ['sometimes', 'required', 'string', 'in:kitchen,bar,checker'],
            'linked_printer_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'warning_minutes' => ['sometimes', 'integer', 'between:1,120'],
            'overdue_minutes' => ['sometimes', 'integer', 'between:2,240'],
            'recall_window_minutes' => ['sometimes', 'integer', 'between:5,720'],
            'sound_enabled' => ['sometimes', 'boolean'],
            'is_default_for_role' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
