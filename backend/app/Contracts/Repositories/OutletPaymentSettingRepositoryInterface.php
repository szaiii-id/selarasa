<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\OutletPaymentSetting;

interface OutletPaymentSettingRepositoryInterface
{
    /**
     * Settings of one outlet, created with defaults when missing.
     */
    public function forOutlet(int $outletId): OutletPaymentSetting;

    /**
     * Settings of one outlet locked for an update transaction.
     */
    public function lockForOutlet(int $outletId): OutletPaymentSetting;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OutletPaymentSetting $setting, array $data): bool;
}
