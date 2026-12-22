<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared by variant and modifier channel availability patches.
 */
class UpdateChannelAvailabilityRequest extends FormRequest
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
            'is_available_on_channel' => ['required', 'boolean'],
            'unavailable_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'expected_version' => ['required', 'integer', 'min:0'],
        ];
    }
}
