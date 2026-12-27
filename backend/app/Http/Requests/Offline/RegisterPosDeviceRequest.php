<?php

declare(strict_types=1);

namespace App\Http\Requests\Offline;

use Illuminate\Foundation\Http\FormRequest;

class RegisterPosDeviceRequest extends FormRequest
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

        if (is_string($this->input('label'))) {
            $this->merge(['label' => trim((string) $this->input('label'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'device_uuid' => ['required', 'uuid'],
            'label' => ['nullable', 'string', 'max:100'],
        ];
    }
}
