<?php

declare(strict_types=1);

namespace App\Http\Requests\Printing;

use Illuminate\Foundation\Http\FormRequest;

class StoreStationRouteRequest extends FormRequest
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
            'station_key' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9][a-z0-9_-]*$/'],
            'name' => ['required', 'string', 'max:64'],
            'document_type' => ['required', 'string', 'in:receipt,kot,proforma,void,shift_report'],
            'product_category_id' => ['nullable', 'integer', 'exists:product_categories,id'],
            'printer_id' => ['required', 'integer', 'exists:outlet_printers,id'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
