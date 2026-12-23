<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Models\Outlet;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Atomic per-outlet, per-business-date order numbers.
 *
 * The business date follows the outlet's own timezone, and the counter is
 * incremented with a single upsert so parallel checkouts cannot collide.
 * Format: ORD-{OUTLET_CODE}-{YYYYMMDD}-{SEQ} (SEQ is at least 4 digits and is
 * never truncated above 9999).
 */
final class OrderNumberService
{
    public function next(Outlet $outlet): string
    {
        $localNow = now($outlet->timezone);
        $businessDate = $localNow->toDateString();

        /** @var stdClass $row */
        $row = DB::selectOne(
            <<<'SQL'
                INSERT INTO outlet_order_sequences (outlet_id, business_date, last_value, created_at, updated_at)
                VALUES (?, ?, 1, now(), now())
                ON CONFLICT (outlet_id, business_date)
                DO UPDATE SET last_value = outlet_order_sequences.last_value + 1, updated_at = now()
                RETURNING last_value
            SQL,
            [$outlet->id, $businessDate],
        );

        return sprintf(
            'ORD-%s-%s-%s',
            $outlet->code,
            $localNow->format('Ymd'),
            str_pad((string) (int) $row->last_value, 4, '0', STR_PAD_LEFT),
        );
    }
}
