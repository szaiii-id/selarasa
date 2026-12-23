<?php

declare(strict_types=1);

namespace App\Services\Shift;

use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\Exceptions\ShiftVersionConflictException;
use App\Models\OutletPaymentSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reads and updates the per-outlet payment policy (PRD-SR-PAY-002).
 */
final class PaymentSettingService
{
    public function __construct(
        private readonly OutletPaymentSettingRepositoryInterface $settings,
    ) {}

    public function forOutlet(int $outletId): OutletPaymentSetting
    {
        return $this->settings->forOutlet($outletId);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $outletId, int $expectedVersion, array $data, User $actor): OutletPaymentSetting
    {
        $methods = array_values(array_unique(array_map('strval', (array) $data['enabled_payment_methods'])));

        if (! in_array(OutletPaymentSetting::METHOD_CASH, $methods, true)) {
            throw ValidationException::withMessages([
                'enabled_payment_methods' => ['Cash cannot be disabled.'],
            ]);
        }

        return DB::transaction(function () use ($outletId, $expectedVersion, $data, $methods, $actor): OutletPaymentSetting {
            $locked = $this->settings->lockForOutlet($outletId);

            if ((int) $locked->version !== $expectedVersion) {
                throw ShiftVersionConflictException::make($expectedVersion, (int) $locked->version);
            }

            $this->settings->update($locked, [
                'cash_rounding_mode' => (string) $data['cash_rounding_mode'],
                'enabled_payment_methods' => $methods,
                'require_reference_for_edc' => (bool) $data['require_reference_for_edc'],
                'require_reference_for_transfer' => (bool) $data['require_reference_for_transfer'],
                'max_split_payments' => (int) $data['max_split_payments'],
                'version' => (int) $locked->version + 1,
                'updated_by' => $actor->id,
            ]);

            return $locked->fresh();
        });
    }
}
