<?php

declare(strict_types=1);

namespace App\Http\Requests\Outlet;

use Illuminate\Foundation\Http\FormRequest;

class StoreOutletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->roleValue() === 'admin';
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', 'unique:outlets,code'],
            'name' => ['required', 'string', 'max:100'],
            'timezone' => ['required', 'string', 'timezone'],
            'address' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'copy_from_outlet_id' => ['nullable', 'integer', 'exists:outlets,id'],
            'copy_channel_prices' => ['sometimes', 'boolean'],
        ];
    }
}
