<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;

class ResolveManualRefundRequest extends FormRequest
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
            'manual_reference' => ['required', 'string', 'max:128'],
            'manual_settled_at' => ['required', 'date'],
            'manual_note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
