<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class OutletService
{
    public function __construct(
        private readonly OutletBootstrapService $bootstrap,
    ) {}

    public function create(array $data, User $actor): Outlet
    {
        return DB::transaction(function () use ($data): Outlet {
            $outlet = Outlet::query()->create([
                'code' => $data['code'],
                'name' => $data['name'],
                'timezone' => $data['timezone'] ?? 'Asia/Makassar',
                'address' => $data['address'] ?? null,
                'phone' => $data['phone'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'version' => 0,
            ]);

            $this->bootstrap->bootstrap($outlet, [
                'copy_from_outlet_id' => $data['copy_from_outlet_id'] ?? null,
                'copy_channel_prices' => $data['copy_channel_prices'] ?? false,
            ]);

            return $outlet->fresh();
        });
    }

    public function update(Outlet $outlet, array $data, int $expectedVersion, User $actor): Outlet
    {
        return DB::transaction(function () use ($outlet, $data, $expectedVersion): Outlet {
            $locked = Outlet::query()->whereKey($outlet->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->version !== $expectedVersion) {
                throw new ConflictHttpException('Version conflict.');
            }

            $newActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $locked->is_active;

            if ($locked->is_active && ! $newActive) {
                $this->assertNoOpenShifts((int) $locked->id);
                $this->assertNoOpenBills((int) $locked->id);
            }

            $locked->update([
                'code' => $data['code'] ?? $locked->code,
                'name' => $data['name'] ?? $locked->name,
                'timezone' => $data['timezone'] ?? $locked->timezone,
                'address' => array_key_exists('address', $data) ? $data['address'] : $locked->address,
                'phone' => array_key_exists('phone', $data) ? $data['phone'] : $locked->phone,
                'is_active' => $newActive,
                'version' => (int) $locked->version + 1,
            ]);

            return $locked->fresh();
        });
    }

    private function assertNoOpenShifts(int $outletId): void
    {
        if (CashierShift::query()->where('outlet_id', $outletId)->where('status', CashierShift::STATUS_OPEN)->exists()) {
            throw new ConflictHttpException('outlet_has_open_shifts');
        }
    }

    private function assertNoOpenBills(int $outletId): void
    {
        if (OpenBill::query()->where('outlet_id', $outletId)->where('status', OpenBill::STATUS_OPEN)->exists()) {
            throw new ConflictHttpException('outlet_has_open_bills');
        }
    }
}
