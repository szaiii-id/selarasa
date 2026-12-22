<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use App\Services\SalesChannel\ChannelBulkPricingCalculator;
use App\Services\SalesChannel\ChannelBulkPricingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SimulateBulkPricingRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The controller authorizes against the resolved sales channel.
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('source_ref'))) {
            $this->merge(['source_ref' => trim($this->input('source_ref'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'scope' => ['required', Rule::in(ChannelBulkPricingService::SCOPES)],
            'source_ref' => ['required', 'string', 'max:40'],
            'markup_type' => ['required', Rule::in(ChannelBulkPricingCalculator::MARKUP_TYPES)],
            'markup_value' => ['required', 'numeric', 'min:0', 'max:1000', 'regex:/^\d+(\.\d{1,2})?$/'],
            'rounding_step' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'rounding_mode' => ['sometimes', Rule::in(ChannelBulkPricingCalculator::ROUNDING_MODES)],
        ];
    }
}
