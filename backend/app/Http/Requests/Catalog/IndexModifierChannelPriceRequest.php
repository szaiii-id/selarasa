<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Models\SalesChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexModifierChannelPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', SalesChannel::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('per_page') && ! is_array($this->input('per_page'))) {
            $this->merge(['per_page' => max(1, min((int) $this->input('per_page'), 100))]);
        }

        if (is_string($this->input('search'))) {
            $this->merge(['search' => trim($this->input('search'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'modifier_group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'availability' => ['sometimes', 'nullable', Rule::in(['available', 'unavailable', 'price_missing'])],
            'all' => ['sometimes', 'nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }
}
