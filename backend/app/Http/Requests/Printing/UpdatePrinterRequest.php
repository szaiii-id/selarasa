<?php

declare(strict_types=1);

namespace App\Http\Requests\Printing;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePrinterRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'connection_type' => ['sometimes', 'required', 'string', 'in:network,usb'],
            'host' => ['nullable', 'string', 'max:255', 'required_if:connection_type,network'],
            'port' => ['nullable', 'integer', 'between:1,65535', 'required_if:connection_type,network'],
            'usb_path' => ['nullable', 'string', 'max:255', 'required_if:connection_type,usb'],
            'chars_per_line' => ['sometimes', 'required', 'integer', 'in:32,42,48'],
            'supports_cash_drawer' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
