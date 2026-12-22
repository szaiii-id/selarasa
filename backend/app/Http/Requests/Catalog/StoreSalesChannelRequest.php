<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Models\SalesChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSalesChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', SalesChannel::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['code', 'name'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Permanent identifier: the unique rule deliberately includes
            // soft-deleted rows, so a retired code is never reused.
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_]+$/', Rule::unique('sales_channels', 'code')],
            'name' => ['required', 'string', 'max:100'],
            'channel_type' => ['required', Rule::in(SalesChannel::TYPES)],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
