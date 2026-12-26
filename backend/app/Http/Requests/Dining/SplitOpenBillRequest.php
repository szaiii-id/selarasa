<?php

declare(strict_types=1);

namespace App\Http\Requests\Dining;

use Illuminate\Foundation\Http\FormRequest;

class SplitOpenBillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:0'],
            'item_ids' => ['sometimes', 'array', 'min:1'],
            'item_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'items' => ['sometimes', 'array', 'min:1', 'max:1000'],
            'items.*' => ['required', 'array'],
            'items.*.open_bill_item_id' => ['sometimes', 'integer', 'min:1'],
            'items.*.item_id' => ['sometimes', 'integer', 'min:1'],
            'items.*.id' => ['sometimes', 'integer', 'min:1'],
            'items.*.qty' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
            'approval_username' => ['nullable', 'string', 'max:100'],
            'approval_pin' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
        ];
    }
}
