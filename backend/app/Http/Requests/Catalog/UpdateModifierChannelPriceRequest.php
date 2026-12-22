<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;

class UpdateModifierChannelPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The controller authorizes against the resolved sales channel.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'price_delta' => [
                'required',
                'numeric',
                'min:0',
                'max:9999999999999999.99',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
            'expected_version' => ['required', 'integer', 'min:0'],
        ];
    }
}
