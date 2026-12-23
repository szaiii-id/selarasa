<?php

declare(strict_types=1);

namespace App\Services\Shift;

use App\Exceptions\GracePeriodExhaustedException;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Shift;

/**
 * Single source of truth for shift overtime and the single grace-period
 * transaction (PRD-SR-ORD-001, reused by Open Bill).
 */
final class ShiftOvertimeGuard
{
    /**
     * Whether this checkout is the single grace-period transaction allowed
     * for an overtime shift. The shift row must already be locked.
     */
    public function resolveGracePeriod(CashierShift $shift, Outlet $outlet): bool
    {
        if (! $this->isOvertime($shift, $outlet)) {
            return false;
        }

        $alreadyUsed = Order::query()
            ->where('cashier_shift_id', $shift->id)
            ->where('is_grace_period_order', true)
            ->exists();

        if ($alreadyUsed) {
            throw new GracePeriodExhaustedException;
        }

        return true;
    }

    /**
     * Mirror frontend-pos shiftStore: build the master shift end time in the
     * outlet timezone (adding a day for an overnight shift) and treat
     * "now at or after end" as overtime.
     */
    public function isOvertime(CashierShift $shift, Outlet $outlet): bool
    {
        $shift->loadMissing('shift');
        $master = $shift->shift;

        if (! $master instanceof Shift) {
            return false;
        }

        $start = $this->normalizeTime((string) $master->start_time);
        $end = $this->normalizeTime((string) $master->end_time);

        if ($start === null || $end === null) {
            return false;
        }

        $now = now($outlet->timezone);
        $endAt = $now->copy()->setTime(
            (int) substr($end, 0, 2),
            (int) substr($end, 3, 2),
            (int) substr($end, 6, 2),
        );

        if ($end <= $start && $now->format('H:i:s') >= $start) {
            $endAt = $endAt->addDay();
        }

        return $now->greaterThanOrEqualTo($endAt);
    }

    private function normalizeTime(string $value): ?string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?/', trim($value), $matches) !== 1) {
            return null;
        }

        return sprintf(
            '%02d:%02d:%02d',
            (int) $matches[1],
            (int) $matches[2],
            (int) ($matches[3] ?? 0),
        );
    }
}
