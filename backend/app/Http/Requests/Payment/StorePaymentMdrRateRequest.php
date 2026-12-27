<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;

class StorePaymentMdrRateRequest extends FormRequest
{
    private const MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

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
            'outlet_id' => ['sometimes', 'nullable', 'integer', 'exists:outlets,id'],
            'provider' => ['required', 'string', 'in:sandbox,midtrans'],
            'payment_method' => ['sometimes', 'string', 'in:qris,va,ewallet,card_3ds'],
            'min_amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'max_amount' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'percent_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'fixed_fee' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'fee_bearer' => ['sometimes', 'string', 'in:merchant'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after:effective_from'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
