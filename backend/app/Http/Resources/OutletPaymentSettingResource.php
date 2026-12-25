<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletPaymentSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Per-outlet payment policy. Not sensitive: the POS needs the enabled methods
 * and the rounding mode to build the payment screen.
 *
 * @mixin OutletPaymentSetting
 */
class OutletPaymentSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'outlet_id' => $this->outlet_id,
            'cash_rounding_mode' => $this->cash_rounding_mode,
            'enabled_payment_methods' => $this->enabled_payment_methods,
            'require_reference_for_edc' => (bool) $this->require_reference_for_edc,
            'require_reference_for_transfer' => (bool) $this->require_reference_for_transfer,
            'max_split_payments' => (int) $this->max_split_payments,
            'gateway_enabled' => (bool) $this->gateway_enabled,
            'gateway_provider' => $this->gateway_provider,
            'credential_profile_key' => $this->credential_profile_key,
            'qris_mode' => (string) $this->qris_mode,
            'qris_expiry_seconds' => (int) $this->qris_expiry_seconds,
            'version' => (int) $this->version,
            'updated_by' => $this->updated_by,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
