<?php

declare(strict_types=1);

namespace App\Http\Requests\Kds;

use Illuminate\Foundation\Http\FormRequest;

class UpdateKdsRoutesRequest extends FormRequest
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
            'routes' => ['present', 'array', 'max:200'],
            'routes.*.scope_type' => ['required', 'string', 'in:category,product'],
            'routes.*.category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'routes.*.product_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'routes.*.station_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
