<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OfflineSyncEvent;
use App\Models\Outlet;
use App\Models\PosDevice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Device registry and lifecycle for the bounded offline outbox
 * (PRD-SR-OFF-001).
 */
final class OfflineDeviceService
{
    public function register(Outlet $outlet, User $actor, string $deviceUuid, ?string $label = null): PosDevice
    {
        $uuid = strtolower(trim($deviceUuid));
        $cleanLabel = $label !== null ? trim($label) : null;

        return DB::transaction(function () use ($outlet, $actor, $uuid, $cleanLabel): PosDevice {
            // Serialize device_code allocation per outlet.
            Outlet::query()->whereKey($outlet->id)->lockForUpdate()->first();

            $existing = PosDevice::query()
                ->where('device_uuid', $uuid)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ((int) $existing->outlet_id !== (int) $outlet->id) {
                    throw ValidationException::withMessages([
                        'device_uuid' => ['This device UUID is already registered at another outlet.'],
                    ]);
                }

                $updates = ['last_seen_at' => now()];

                if ($cleanLabel !== null && $cleanLabel !== '') {
                    $updates['label'] = mb_substr($cleanLabel, 0, 100);
                }

                $existing->update($updates);

                return $existing->refresh();
            }

            $nextSequence = 0;
            $codes = PosDevice::query()
                ->where('outlet_id', $outlet->id)
                ->pluck('device_code');

            foreach ($codes as $code) {
                if (preg_match('/^POS(\d+)$/', (string) $code, $matches) === 1) {
                    $nextSequence = max($nextSequence, (int) $matches[1]);
                }
            }

            $nextSequence++;

            if ($nextSequence > 99999) {
                throw new ConflictHttpException('device_code_exhausted');
            }

            $deviceCode = 'POS'.$nextSequence;
            $resolvedLabel = $cleanLabel !== null && $cleanLabel !== ''
                ? mb_substr($cleanLabel, 0, 100)
                : 'Perangkat '.$deviceCode;

            $device = PosDevice::query()->create([
                'outlet_id' => $outlet->id,
                'device_uuid' => $uuid,
                'device_code' => $deviceCode,
                'label' => $resolvedLabel,
                'is_active' => true,
                'last_seen_at' => now(),
                'registered_by' => $actor->id,
            ]);

            OfflineSyncEvent::query()->create([
                'outlet_id' => $outlet->id,
                'order_id' => null,
                'issue_id' => null,
                'event_type' => OfflineSyncEvent::EVENT_DEVICE_REGISTERED,
                'actor_id' => $actor->id,
                'payload' => [
                    'pos_device_id' => (int) $device->id,
                    'device_uuid' => $device->device_uuid,
                    'device_code' => $device->device_code,
                ],
                'created_at' => now(),
            ]);

            return $device;
        });
    }

    public function deactivate(int $outletId, int $deviceId, User $actor, ?string $reason = null): PosDevice
    {
        return DB::transaction(function () use ($outletId, $deviceId, $actor, $reason): PosDevice {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->first();

            $device = PosDevice::query()
                ->where('outlet_id', $outletId)
                ->whereKey($deviceId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $device->is_active) {
                return $device;
            }

            $device->update([
                'is_active' => false,
                'deactivated_by' => $actor->id,
                'deactivated_at' => now(),
            ]);

            OfflineSyncEvent::query()->create([
                'outlet_id' => $outletId,
                'order_id' => null,
                'issue_id' => null,
                'event_type' => OfflineSyncEvent::EVENT_DEVICE_DEACTIVATED,
                'actor_id' => $actor->id,
                'payload' => [
                    'pos_device_id' => (int) $device->id,
                    'device_uuid' => $device->device_uuid,
                    'device_code' => $device->device_code,
                    'reason' => $reason,
                ],
                'created_at' => now(),
            ]);

            return $device->refresh();
        });
    }
}
