<?php

declare(strict_types=1);

namespace App\Http\Requests\Printing;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStationRouteRequest extends FormRequest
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
            'expected_version' => ['required', 'integer', 'min:1'],
            'station_key' => ['sometimes', 'required', 'string', 'max:32', 'regex:/^[a-z0-9][a-z0-9_-]*$/'],
            'name' => ['sometimes', 'required', 'string', 'max:64'],
            'document_type' => ['sometimes', 'required', 'string', 'in:receipt,kot,proforma,void,shift_report'],
            'product_category_id' => ['sometimes', 'nullable', 'integer', 'exists:product_categories,id'],
            'printer_id' => ['sometimes', 'required', 'integer', 'exists:outlet_printers,id'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
