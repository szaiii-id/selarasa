<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Services\Payment\WebhookSignatureVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only, zero-secret operational health contract for SelaRasa.
 */
final class OpsHealthService
{
    public function __construct(
        private readonly RedisFactory $redis,
        private readonly WebhookSignatureVerifier $signatures,
    ) {}

    /**
     * @return array{
     *     status: string,
     *     healthy: bool,
     *     checked_at: string,
     *     checks: array<string, array<string, mixed>>
     * }
     */
    public function check(bool $allowStaleHeartbeat = false): array
    {
        $checks = [
            'database' => $this->checkDatabase(),
            'redis_cache' => $this->checkRedis(),
            'redis_queue' => $this->checkRedis(),
            'scheduler_heartbeat' => $this->checkHeartbeat($allowStaleHeartbeat),
            'queue_worker' => $this->checkQueueWorker(),
            'payments_config' => $this->checkPaymentsConfig(),
            'payment_channels' => $this->checkPaymentChannels(),
            'self_order' => $this->checkSelfOrder(),
            'runtime_drivers' => $this->checkRuntimeDrivers(),
        ];

        $hasFail = false;
        $hasWarning = false;

        foreach ($checks as $check) {
            $status = (string) ($check['status'] ?? 'fail');
            $hasFail = $hasFail || $status === 'fail';
            $hasWarning = $hasWarning || $status === 'warning';
        }

        $status = $hasFail ? 'fail' : ($hasWarning ? 'degraded' : 'ok');

        return [
            'status' => $status,
            'healthy' => $status === 'ok',
            'checked_at' => now('UTC')->toIso8601String(),
            'checks' => $checks,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkDatabase(): array
    {
        $started = hrtime(true);

        try {
            DB::select('SELECT 1');

            return [
                'status' => 'ok',
                'latency_ms' => round((hrtime(true) - $started) / 1_000_000, 2),
            ];
        } catch (Throwable) {
            return ['status' => 'fail', 'latency_ms' => null];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function checkRedis(): array
    {
        $cacheDb = (string) config('database.redis.cache.database', '');
        $queueDb = (string) config('database.redis.queue.database', '');
        $isolated = $cacheDb !== '' && $queueDb !== '' && $cacheDb !== $queueDb;
        $status = 'ok';

        foreach (['cache', 'queue'] as $connection) {
            try {
                $pong = $this->redis->connection($connection)->ping();

                if ($pong === false || $pong === '') {
                    $status = 'fail';
                }
            } catch (Throwable) {
                $status = 'fail';
            }
        }

        if (app()->isProduction() && ! $isolated) {
            $status = 'fail';
        }

        return ['status' => $status, 'isolated_db' => $isolated];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkHeartbeat(bool $allowStaleHeartbeat): array
    {
        $store = config('ops.scheduler.store');

        try {
            $raw = Cache::store(is_string($store) && trim($store) !== '' ? trim($store) : null)
                ->get((string) config('ops.scheduler.heartbeat_key', 'ops:scheduler:last_heartbeat_at'));
        } catch (Throwable) {
            return [
                'status' => $allowStaleHeartbeat ? 'warning' : 'fail',
                'last_heartbeat_at' => null,
                'age_seconds' => null,
                'error' => 'cache_store_unavailable',
            ];
        }

        if (! is_string($raw) || trim($raw) === '') {
            return [
                'status' => $allowStaleHeartbeat ? 'warning' : 'fail',
                'last_heartbeat_at' => null,
                'age_seconds' => null,
            ];
        }

        try {
            $heartbeatAt = CarbonImmutable::parse($raw)->utc();
        } catch (Throwable) {
            return [
                'status' => $allowStaleHeartbeat ? 'warning' : 'fail',
                'last_heartbeat_at' => null,
                'age_seconds' => null,
            ];
        }

        $now = CarbonImmutable::now('UTC');
        $age = max(0, $now->getTimestamp() - $heartbeatAt->getTimestamp());
        $maxAge = max(1, (int) config('ops.scheduler.heartbeat_max_age_seconds', 180));
        $stale = $age > $maxAge;

        return [
            'status' => $stale ? ($allowStaleHeartbeat ? 'warning' : 'fail') : 'ok',
            'last_heartbeat_at' => $heartbeatAt->toIso8601String(),
            'age_seconds' => $age,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkQueueWorker(): array
    {
        $mode = (string) config('ops.worker.mode', 'queue_work');
        $status = 'ok';
        $queues = [];
        $names = (array) config('ops.queues.priority', ['webhooks', 'payments', 'default']);

        try {
            $connection = $this->redis->connection('queue');

            foreach ($names as $queue) {
                $queues[(string) $queue] = (int) $connection->llen('queues:'.$queue);
            }
        } catch (Throwable) {
            $status = 'fail';

            foreach ($names as $queue) {
                $queues[(string) $queue] = null;
            }
        }

        $failedTotal = null;
        $failed24h = null;

        try {
            $failedTotal = (int) DB::table('failed_jobs')->count();
            $failed24h = (int) DB::table('failed_jobs')
                ->where('failed_at', '>=', now()->subDay())
                ->count();
        } catch (Throwable) {
            $status = 'fail';
        }

        return [
            'status' => $status,
            'mode' => $mode,
            'worker_mode' => $mode,
            'queues' => $queues,
            'failed_jobs_total' => $failedTotal,
            'failed_jobs_24h' => $failed24h,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkPaymentsConfig(): array
    {
        $profileKey = (string) (
            config('payments.providers.midtrans.default_webhook_profile')
            ?: config('ops.payments.default_profile', 'midtrans_default')
        );
        $profile = config('payments.profiles.'.$profileKey);
        $inspection = $this->signatures->inspect(is_array($profile) ? $profile : []);
        $status = 'ok';

        if (app()->isProduction()) {
            $minLength = max(1, (int) config('ops.payments.midtrans_min_secret_length', 32));

            if (! $inspection['current_configured'] || $inspection['current_length'] < $minLength) {
                $status = 'fail';
            }

            if ($inspection['server_key_fallback_enabled']) {
                $status = 'fail';
            }

            if (! $inspection['previous_expires_at_valid']) {
                $status = 'fail';
            }
        } else {
            if (! $inspection['current_configured']) {
                $status = 'warning';
            }

            if ($inspection['server_key_fallback_enabled'] || ! $inspection['previous_expires_at_valid']) {
                $status = 'warning';
            }
        }

        if ($inspection['previous_matches_current'] && $status !== 'fail') {
            $status = 'warning';
        }

        return [
            'status' => $status,
            'current_configured' => $inspection['current_configured'],
            'previous_configured' => $inspection['previous_configured'],
            'previous_expired' => $inspection['previous_expired'],
            'previous_matches_current' => $inspection['previous_matches_current'],
            'server_key_fallback_enabled' => $inspection['server_key_fallback_enabled'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkPaymentChannels(): array
    {
        $channels = (array) config('payments.channels', []);
        $flags = [
            'va' => (bool) ($channels['va_enabled'] ?? false),
            'ewallet' => (bool) ($channels['ewallet_enabled'] ?? false),
            'card_3ds' => (bool) ($channels['card_3ds_enabled'] ?? false),
        ];
        $status = 'ok';
        $counters = [
            'links_active' => 0,
            'intents_pending' => 0,
            'intents_pending_review' => 0,
            'intents_unsettled' => 0,
            'disputes_open' => 0,
        ];

        try {
            $counters = [
                'links_active' => (int) DB::table('payment_links')->where('status', 'active')->count(),
                'intents_pending' => (int) DB::table('payment_intents')->where('is_shift_bound', false)->where('status', 'pending')->count(),
                'intents_pending_review' => (int) DB::table('payment_intents')->where('status', 'pending_review')->count(),
                'intents_unsettled' => (int) DB::table('payment_intents')->where('status', 'captured_unsettled')->count(),
                'disputes_open' => (int) DB::table('payment_intents')->where('dispute_status', 'open')->count(),
            ];
        } catch (Throwable) {
            $status = 'fail';
        }

        if (array_filter($flags)) {
            $profileKey = (string) (
                config('payments.providers.midtrans.default_webhook_profile')
                ?: config('ops.payments.default_profile', 'midtrans_default')
            );
            $profile = config('payments.profiles.'.$profileKey, []);
            $serverKey = is_array($profile) ? trim((string) ($profile['server_key'] ?? '')) : '';

            if ($serverKey === '') {
                $status = app()->isProduction() ? 'fail' : 'warning';
            }
        }

        return [
            'status' => $status,
            'flags' => $flags,
            'counters' => $counters,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkSelfOrder(): array
    {
        $enabled = (bool) config('self_order.enabled', false);

        try {
            $activeQrCount = (int) DB::table('table_qr_tokens')->where('status', 'active')->count();
            $pendingCount = (int) DB::table('self_order_requests')
                ->where('status', 'pending_confirmation')
                ->count();
        } catch (Throwable) {
            return [
                'status' => 'fail',
                'enabled' => $enabled,
                'active_qr_count' => null,
                'pending_confirmation_count' => null,
            ];
        }

        return [
            'status' => $enabled && $activeQrCount === 0 ? 'warning' : 'ok',
            'enabled' => $enabled,
            'active_qr_count' => $activeQrCount,
            'pending_confirmation_count' => $pendingCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkRuntimeDrivers(): array
    {
        $cacheDriver = (string) config('cache.default');
        $queueDriver = (string) config('queue.default');
        $status = 'ok';

        if (app()->isProduction() && ($cacheDriver !== 'redis' || $queueDriver !== 'redis')) {
            $status = 'fail';
        }

        return [
            'status' => $status,
            'cache_driver' => $cacheDriver,
            'queue_driver' => $queueDriver,
        ];
    }
}
