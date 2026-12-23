<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\Models\OutletPaymentSetting;

class OutletPaymentSettingRepository implements OutletPaymentSettingRepositoryInterface
{
    private const DEFAULTS = [
        'cash_rounding_mode' => OutletPaymentSetting::ROUNDING_NONE,
        'enabled_payment_methods' => OutletPaymentSetting::DIRECT_METHODS,
        'require_reference_for_edc' => false,
        'require_reference_for_transfer' => false,
        'max_split_payments' => 4,
        'version' => 0,
    ];

    public function forOutlet(int $outletId): OutletPaymentSetting
    {
        return OutletPaymentSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            self::DEFAULTS,
        );
    }

    public function lockForOutlet(int $outletId): OutletPaymentSetting
    {
        $this->forOutlet($outletId);

        return OutletPaymentSetting::query()
            ->where('outlet_id', $outletId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OutletPaymentSetting $setting, array $data): bool
    {
        return $setting->update($data);
    }
}
