<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Shift;
use Illuminate\Support\Facades\Cache;

class ShiftObserver
{
    public function created(Shift $shift): void
    {
        $this->clearCache($shift->outlet_id);
    }

    public function updated(Shift $shift): void
    {
        $this->clearCache($shift->outlet_id);
    }

    public function deleted(Shift $shift): void
    {
        $this->clearCache($shift->outlet_id);
    }

    public function restored(Shift $shift): void
    {
        $this->clearCache($shift->outlet_id);
    }

    public function forceDeleted(Shift $shift): void
    {
        $this->clearCache($shift->outlet_id);
    }

    protected function clearCache(?int $outletId = null): void
    {
        Cache::forget('shifts:all');
        Cache::forget('shifts:active');

        if ($outletId !== null) {
            Cache::forget("shifts:all:outlet:{$outletId}");
            Cache::forget("shifts:active:outlet:{$outletId}");
        }
    }
}
