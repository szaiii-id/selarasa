<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSalesChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The controller authorizes against the resolved channel.
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'expected_version' => ['required', 'integer', 'min:0'],
            // Immutable identity: reject instead of silently ignoring.
            'code' => ['prohibited'],
            'channel_type' => ['prohibited'],
            'is_default' => ['prohibited'],
        ];
    }
}
