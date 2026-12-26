<?php

declare(strict_types=1);

namespace App\Http\Requests\Printing;

use Illuminate\Foundation\Http\FormRequest;

class StorePrintJobRequest extends FormRequest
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
            'document_type' => ['required', 'string', 'in:receipt,kot,proforma,void,shift_report'],
            'order_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'open_bill_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'open_bill_item_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'shift_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'round_no' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
