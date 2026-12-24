<?php

declare(strict_types=1);

namespace App\Http\Requests\Outlet;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOutletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->roleValue() === 'admin';
    }

    public function rules(): array
    {
        return [
            'code' => ['sometimes', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/'],
            'name' => ['sometimes', 'string', 'max:100'],
            'timezone' => ['sometimes', 'string', 'timezone'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'expected_version' => ['required', 'integer', 'min:0'],
        ];
    }
}
