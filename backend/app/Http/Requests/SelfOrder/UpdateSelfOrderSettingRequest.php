<?php

declare(strict_types=1);

namespace App\Http\Requests\SelfOrder;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSelfOrderSettingRequest extends FormRequest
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
            'self_order_enabled' => ['required', 'boolean'],
            'self_order_require_confirmation' => ['sometimes', 'boolean'],
            'self_order_sales_channel_id' => ['nullable', 'integer', 'min:1'],
            'max_pending_per_table' => ['required', 'integer', 'between:1,10'],
            'max_items_per_request' => ['required', 'integer', 'between:1,100'],
            'request_ttl_minutes' => ['required', 'integer', 'between:5,180'],
        ];
    }
}
