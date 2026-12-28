<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\SelfOrder\SelfOrderQueueService;
use Illuminate\Console\Command;

class ExpirePendingSelfOrders extends Command
{
    protected $signature = 'self-order:expire-pending';

    protected $description = 'Expire pending self-order requests whose confirmation TTL has elapsed';

    public function handle(SelfOrderQueueService $queue): int
    {
        $expired = $queue->expireOverduePending();

        $this->info("Expired {$expired} pending self-order request(s).");

        return self::SUCCESS;
    }
}
