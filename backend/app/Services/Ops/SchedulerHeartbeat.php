<?php

declare(strict_types=1);

namespace App\Services\Ops;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Scheduler liveness signal stored in the configured cache store (Redis in
 * production) and, optionally, forwarded to an external dead-man monitor.
 */
final class SchedulerHeartbeat
{
    public function run(): void
    {
        $now = now('UTC');
        $key = (string) config('ops.scheduler.heartbeat_key', 'ops:scheduler:last_heartbeat_at');
        $ttl = max(60, (int) config('ops.scheduler.heartbeat_ttl_seconds', 3600));
        $store = config('ops.scheduler.store');
        $cache = Cache::store(is_string($store) && trim($store) !== '' ? trim($store) : null);

        $cache->put($key, $now->format('Y-m-d\TH:i:s\Z'), now()->addSeconds($ttl));

        $url = config('ops.scheduler.heartbeat_url');

        if (! is_string($url) || trim($url) === '') {
            return;
        }

        try {
            $timeout = max(1, (int) config('ops.scheduler.heartbeat_timeout_seconds', 5));
            $response = Http::timeout($timeout)->get(trim($url));

            if (! $response->successful()) {
                Log::warning('Scheduler heartbeat ping returned non-success status.', [
                    'context' => 'ops_scheduler_heartbeat',
                    'status' => $response->status(),
                ]);
            }
        } catch (Throwable $exception) {
            Log::warning('Scheduler heartbeat ping failed.', [
                'context' => 'ops_scheduler_heartbeat',
                'error' => $exception::class,
            ]);
        }
    }
}
