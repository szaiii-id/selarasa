<?php

declare(strict_types=1);

namespace App\Services\Dining;

use App\Exceptions\ShiftVersionConflictException;
use App\Models\OutletDiningSetting;
use App\Models\User;
use App\Support\OutletContext;
use Illuminate\Support\Facades\DB;

/**
 * Per-outlet Open Bill settings (admin writes, manager reads).
 */
final class DiningSettingService
{
    public function __construct(private readonly OutletContext $outletContext) {}

    public function show(): OutletDiningSetting
    {
        return OutletDiningSetting::query()->firstOrCreate(
            ['outlet_id' => $this->outletContext->id()],
            [
                'enforce_stock_soft_check' => true,
                'require_pin_for_reprint' => false,
                'allow_hold_without_table' => true,
                'version' => 0,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $expectedVersion, array $data, User $actor): OutletDiningSetting
    {
        return DB::transaction(function () use ($expectedVersion, $data, $actor): OutletDiningSetting {
            $this->show();

            $locked = OutletDiningSetting::query()
                ->where('outlet_id', $this->outletContext->id())
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $locked->version !== $expectedVersion) {
                throw ShiftVersionConflictException::make($expectedVersion, (int) $locked->version);
            }

            $locked->update([
                'enforce_stock_soft_check' => (bool) $data['enforce_stock_soft_check'],
                'require_pin_for_reprint' => (bool) $data['require_pin_for_reprint'],
                'allow_hold_without_table' => (bool) $data['allow_hold_without_table'],
                'version' => (int) $locked->version + 1,
                'updated_by' => $actor->id,
            ]);

            return $locked->fresh();
        });
    }
}
