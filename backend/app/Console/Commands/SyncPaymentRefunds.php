<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payment\PaymentRefundService;
use Illuminate\Console\Command;

/**
 * Crash recovery for gateway refunds (PRD-SR-PAY-003 §9.3, §12).
 *
 * Always checks provider refund status before any retry and only resends
 * `refund()` when the profile supports idempotent refund_key retries.
 */
class SyncPaymentRefunds extends Command
{
    protected $signature = 'payment:refunds:sync';

    protected $description = 'Reconcile processing/stale requested gateway refunds safely';

    public function handle(PaymentRefundService $refunds): int
    {
        $processed = $refunds->syncDueRefunds();

        $this->info("Refund rows observed: {$processed}.");

        return self::SUCCESS;
    }
}
