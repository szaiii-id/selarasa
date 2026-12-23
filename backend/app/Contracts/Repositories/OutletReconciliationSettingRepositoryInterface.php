<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\OutletReconciliationSetting;

interface OutletReconciliationSettingRepositoryInterface
{
    /**
     * Settings of one outlet, created with defaults when missing.
     */
    public function forOutlet(int $outletId): OutletReconciliationSetting;

    /**
     * Settings of one outlet locked for an update transaction.
     */
    public function lockForOutlet(int $outletId): OutletReconciliationSetting;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OutletReconciliationSetting $setting, array $data): bool;
}
