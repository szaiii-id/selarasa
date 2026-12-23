<?php

declare(strict_types=1);

namespace App\Services\Shift;

use App\Contracts\Repositories\OutletReconciliationSettingRepositoryInterface;
use App\Exceptions\ShiftVersionConflictException;
use App\Models\OutletReconciliationSetting;
use App\Models\User;
use App\Support\BcMath;
use Illuminate\Support\Facades\DB;

/**
 * Reads and updates the per-outlet reconciliation thresholds.
 *
 * The approval threshold is metadata the POS needs (to know when to ask for a
 * supervisor PIN); the rest stays Back Office only.
 */
final class ShiftReconciliationSettingService
{
    public function __construct(
        private readonly OutletReconciliationSettingRepositoryInterface $settings,
    ) {}

    public function forOutlet(int $outletId): OutletReconciliationSetting
    {
        return $this->settings->forOutlet($outletId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $outletId, int $expectedVersion, array $data, User $actor): OutletReconciliationSetting
    {
        return DB::transaction(function () use ($outletId, $expectedVersion, $data, $actor): OutletReconciliationSetting {
            $locked = $this->settings->lockForOutlet($outletId);

            if ((int) $locked->version !== $expectedVersion) {
                throw ShiftVersionConflictException::make($expectedVersion, (int) $locked->version);
            }

            $this->settings->update($locked, [
                'cash_out_approval_threshold' => BcMath::round((string) $data['cash_out_approval_threshold'], BcMath::MONEY_SCALE),
                'variance_note_threshold' => BcMath::round((string) $data['variance_note_threshold'], BcMath::MONEY_SCALE),
                'blind_close_enabled' => (bool) $data['blind_close_enabled'],
                'enforce_cash_out_balance_guard' => (bool) $data['enforce_cash_out_balance_guard'],
                'version' => (int) $locked->version + 1,
                'updated_by' => $actor->id,
            ]);

            return $locked->fresh();
        });
    }
}
