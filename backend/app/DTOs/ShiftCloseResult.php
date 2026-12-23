<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Models\CashierShift;
use App\Models\CashierShiftReconciliation;

/**
 * Outcome of close/force-close/reconcile: the shift, the Z-Report when one
 * was issued, and whether this was an idempotent replay.
 */
final readonly class ShiftCloseResult
{
    public function __construct(
        public CashierShift $shift,
        public ?CashierShiftReconciliation $reconciliation,
        public bool $replayed = false,
    ) {}
}
