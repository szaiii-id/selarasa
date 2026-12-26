<?php

declare(strict_types=1);

namespace App\Http\Requests\Kds;

use Illuminate\Foundation\Http\FormRequest;

class KdsBumpGroupRequest extends FormRequest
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
            'source_group_key' => ['required', 'string', 'max:100'],
            'expected_versions' => ['required', 'array', 'min:1'],
            'expected_versions.*' => ['integer', 'min:1'],
        ];
    }
}
