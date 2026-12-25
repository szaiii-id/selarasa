<?php

declare(strict_types=1);

namespace App\Services\Shift;

use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\Exceptions\PaymentGatewayValidationException;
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

            $gatewayEnabled = array_key_exists('gateway_enabled', $data)
                ? (bool) $data['gateway_enabled']
                : (bool) $locked->gateway_enabled;
            $gatewayProvider = array_key_exists('gateway_provider', $data)
                ? ($data['gateway_provider'] !== null ? trim((string) $data['gateway_provider']) : null)
                : $locked->gateway_provider;
            $profileKey = array_key_exists('credential_profile_key', $data)
                ? ($data['credential_profile_key'] !== null ? trim((string) $data['credential_profile_key']) : null)
                : $locked->credential_profile_key;
            $qrisMode = array_key_exists('qris_mode', $data)
                ? trim((string) $data['qris_mode'])
                : (string) $locked->qris_mode;
            $expirySeconds = array_key_exists('qris_expiry_seconds', $data)
                ? (int) $data['qris_expiry_seconds']
                : (int) $locked->qris_expiry_seconds;

            if ($gatewayEnabled) {
                $profiles = config('payments.profiles');
                $profile = is_array($profiles) && $profileKey !== null ? ($profiles[$profileKey] ?? null) : null;

                if ($gatewayProvider === null || $gatewayProvider === ''
                    || $profileKey === null || $profileKey === ''
                    || ! is_array($profile)
                    || ($profile['provider'] ?? null) !== $gatewayProvider) {
                    throw ValidationException::withMessages([
                        'credential_profile_key' => ['Gateway provider and credential profile must match a configured profile.'],
                    ]);
                }

                if ($gatewayProvider === 'sandbox' && app()->isProduction()) {
                    throw PaymentGatewayValidationException::sandboxForbiddenInProduction();
                }
            }

            if (in_array($qrisMode, [
                OutletPaymentSetting::QRIS_MODE_DYNAMIC_GATEWAY,
                OutletPaymentSetting::QRIS_MODE_BOTH,
            ], true)
                && (! $gatewayEnabled || ! in_array('qris', $methods, true))) {
                throw ValidationException::withMessages([
                    'qris_mode' => ['Dynamic QRIS mode requires gateway_enabled and qris in enabled_payment_methods.'],
                ]);
            }

            $this->settings->update($locked, [
                'cash_rounding_mode' => (string) $data['cash_rounding_mode'],
                'enabled_payment_methods' => $methods,
                'require_reference_for_edc' => (bool) $data['require_reference_for_edc'],
                'require_reference_for_transfer' => (bool) $data['require_reference_for_transfer'],
                'max_split_payments' => (int) $data['max_split_payments'],
                'gateway_enabled' => $gatewayEnabled,
                'gateway_provider' => $gatewayProvider !== '' ? $gatewayProvider : null,
                'credential_profile_key' => $profileKey !== '' ? $profileKey : null,
                'qris_mode' => $qrisMode,
                'qris_expiry_seconds' => $expirySeconds,
                'version' => (int) $locked->version + 1,
                'updated_by' => $actor->id,
            ]);

            return $locked->fresh();
        });
    }
}
