<?php

declare(strict_types=1);

namespace App\Http\Requests\Kds;

use Illuminate\Foundation\Http\FormRequest;

class KdsTicketActionRequest extends FormRequest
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
            'action' => ['required', 'string', 'in:start_all,ready_all,bump,recall'],
            'expected_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
