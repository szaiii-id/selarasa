<?php

declare(strict_types=1);

namespace App\Http\Requests\Offline;

use Illuminate\Foundation\Http\FormRequest;

class SyncOfflineOrdersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('device_uuid'))) {
            $this->merge(['device_uuid' => strtolower(trim((string) $this->input('device_uuid')))]);
        }

        if (is_string($this->input('override_reason'))) {
            $this->merge(['override_reason' => trim((string) $this->input('override_reason'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'device_uuid' => ['required', 'uuid'],
            'admin_override' => ['sometimes', 'boolean'],
            'override_reason' => ['nullable', 'required_if:admin_override,true', 'string', 'min:5', 'max:255'],
            'orders' => ['required', 'array', 'min:1', 'max:25'],
        ];
    }
}
