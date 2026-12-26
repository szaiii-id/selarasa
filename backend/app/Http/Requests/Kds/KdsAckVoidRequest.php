<?php

declare(strict_types=1);

namespace App\Http\Requests\Kds;

use Illuminate\Foundation\Http\FormRequest;

class KdsAckVoidRequest extends FormRequest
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
        ];
    }
}
