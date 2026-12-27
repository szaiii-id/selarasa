<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payment\RemotePaymentIntentService;
use Illuminate\Console\Command;

/**
 * Remote multi-channel reconciliation sweep (PRD-SR-PAY-003 v1.1):
 * expires due payment links and polls/expires off-shift remote intents.
 */
class ReconcileRemotePayments extends Command
{
    protected $signature = 'payment:reconcile-remote';

    protected $description = 'Reconcile remote payment links and VA/e-wallet/card payment intents';

    public function handle(RemotePaymentIntentService $intents): int
    {
        $result = $intents->reconcileRemote();

        $this->info(sprintf(
            'Expired %d payment link(s); polled %d remote intent(s), captured %d, expired %d.',
            $result['links_expired'],
            $result['polled'],
            $result['captured'],
            $result['expired'],
        ));

        return self::SUCCESS;
    }
}
