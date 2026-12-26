<?php

declare(strict_types=1);

namespace App\Http\Requests\Dining;

use Illuminate\Foundation\Http\FormRequest;

class MoveGroupOpenBillRequest extends FormRequest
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
            'expected_group_version' => ['required', 'integer', 'min:0'],
            'expected_bill_version' => ['required', 'integer', 'min:0'],
            'target_dining_table_id' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
