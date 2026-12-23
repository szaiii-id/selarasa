<?php

declare(strict_types=1);

namespace App\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Cart preview payload: channel + items only. Quote is read-only and needs
 * no Idempotency-Key, expected_* values or payment.
 */
class QuoteOrderRequest extends FormRequest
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
            'channel_id' => ['required', 'integer', 'min:1'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.variant_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.selected_option_ids' => ['sometimes', 'array', 'max:50'],
            'items.*.selected_option_ids.*' => ['integer', 'min:1', 'distinct'],
            'items.*.notes' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'An order must contain at least one item.',
            'items.max' => 'An order may contain at most 100 items.',
            'items.*.quantity.max' => 'The quantity may not be greater than 999.',
            'items.*.selected_option_ids.max' => 'At most 50 modifier options may be selected per item.',
        ];
    }
}
