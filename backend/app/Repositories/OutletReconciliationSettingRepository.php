<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\OutletReconciliationSettingRepositoryInterface;
use App\Models\OutletReconciliationSetting;

class OutletReconciliationSettingRepository implements OutletReconciliationSettingRepositoryInterface
{
    private const DEFAULTS = [
        'cash_out_approval_threshold' => '100000.00',
        'variance_note_threshold' => '0.00',
        'blind_close_enabled' => true,
        'enforce_cash_out_balance_guard' => true,
        'version' => 0,
    ];

    public function forOutlet(int $outletId): OutletReconciliationSetting
    {
        return OutletReconciliationSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            self::DEFAULTS,
        );
    }

    public function lockForOutlet(int $outletId): OutletReconciliationSetting
    {
        $this->forOutlet($outletId);

        return OutletReconciliationSetting::query()
            ->where('outlet_id', $outletId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OutletReconciliationSetting $setting, array $data): bool
    {
        return $setting->update($data);
    }
}
