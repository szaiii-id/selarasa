<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;

class ImportPaymentSettlementRequest extends FormRequest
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
            'provider' => ['required', 'string', 'in:sandbox,midtrans'],
            'settlement_date' => ['required', 'date_format:Y-m-d'],
            'file' => ['required', 'file', 'max:10240'],
        ];
    }
}
