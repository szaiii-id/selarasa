<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePaymentSettingRequest extends FormRequest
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
            'expected_version' => ['required', 'integer', 'min:0'],
            'cash_rounding_mode' => ['required', 'string', 'in:none,nearest_100,nearest_500,down_100,down_500'],
            'enabled_payment_methods' => ['required', 'array', 'min:1'],
            'enabled_payment_methods.*' => ['string', 'distinct', 'in:cash,qris,edc_debit,edc_credit,bank_transfer'],
            'require_reference_for_edc' => ['required', 'boolean'],
            'require_reference_for_transfer' => ['required', 'boolean'],
            'max_split_payments' => ['required', 'integer', 'min:1', 'max:10'],
            'gateway_enabled' => ['sometimes', 'boolean'],
            'gateway_provider' => ['sometimes', 'nullable', 'string', 'in:sandbox,midtrans'],
            'credential_profile_key' => ['sometimes', 'nullable', 'string', 'max:64'],
            'qris_mode' => ['sometimes', 'string', 'in:manual_static,dynamic_gateway,both'],
            'qris_expiry_seconds' => ['sometimes', 'integer', 'min:60', 'max:1800'],
        ];
    }
}
