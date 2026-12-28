<?php

declare(strict_types=1);

namespace App\Http\Requests\SelfOrder;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class QuoteSelfOrderRequest extends FormRequest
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
            'guest_name' => ['nullable', 'string', 'max:60'],
            'order_note' => ['nullable', 'string', 'max:250'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_ref' => ['required', 'string', 'uuid'],
            'items.*.variant_ref' => ['required', 'string', 'uuid'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.modifiers' => ['sometimes', 'array', 'max:50'],
            'items.*.modifiers.*' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $ref = is_array($value) ? ($value['modifier_ref'] ?? null) : $value;
                    if (! is_string($ref) || ! Str::isUuid($ref)) {
                        $fail('Modifier tidak valid.');
                    }
                },
            ],
            'items.*.item_note' => ['nullable', 'string', 'max:180'],
        ];
    }
}
