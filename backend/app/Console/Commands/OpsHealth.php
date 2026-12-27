<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Ops\OpsHealthService;
use Illuminate\Console\Command;

class OpsHealth extends Command
{
    protected $signature = 'ops:health
        {--json : Emit the machine-readable health summary}
        {--allow-stale-heartbeat : Downgrade a missing/stale scheduler heartbeat to a warning}';

    protected $description = 'Report zero-secret operational health for database, Redis, queue worker, scheduler heartbeat, payments config and runtime drivers';

    public function handle(OpsHealthService $health): int
    {
        $result = $health->check((bool) $this->option('allow-stale-heartbeat'));

        if ((bool) $this->option('json')) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('Overall: '.$result['status']);

            foreach ($result['checks'] as $name => $check) {
                $this->line(sprintf('%s: %s', $name, (string) ($check['status'] ?? 'fail')));
            }
        }

        return $result['status'] === 'fail' ? self::FAILURE : self::SUCCESS;
    }
}
