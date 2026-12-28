<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\User;
use App\Services\Ops\SchedulerHeartbeat;
use Carbon\Carbon;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

const OPS_HARDENING_SECRET = 'ops1-current-secret-0123456789abcdef0123456789';

beforeEach(function () {
    config()->set('ops.scheduler.store', 'array');
    config()->set('ops.scheduler.heartbeat_url', '');
    config()->set('ops.scheduler.heartbeat_max_age_seconds', 180);
    config()->set('self_order.enabled', false);
    config()->set('payments.providers.midtrans.default_webhook_profile', 'midtrans_default');
    config()->set('payments.profiles.midtrans_default', [
        'provider' => 'midtrans',
        'server_key' => 'ops1-server-key-fixture-0123456789',
        'client_key' => 'ops1-client-key-fixture',
        'signature_secret_key' => OPS_HARDENING_SECRET,
        'signature_secret_key_previous' => null,
        'signature_secret_key_previous_expires_at' => null,
        'allow_server_key_signature_fallback' => false,
        'acquirer' => null,
    ]);

    Cache::store('array')->flush();
    Carbon::setTestNow('2026-12-27 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

function opsHardeningBindRedis(bool $up = true, array $queueSizes = []): void
{
    $ping = static function () use ($up): bool {
        if (! $up) {
            throw new RuntimeException('redis unavailable');
        }

        return true;
    };
    $cache = Mockery::mock();
    $cache->shouldReceive('ping')->andReturnUsing($ping);
    $queue = Mockery::mock();
    $queue->shouldReceive('ping')->andReturnUsing($ping);
    $queue->shouldReceive('llen')->andReturnUsing(static function (string $key) use ($up, $queueSizes): int {
        if (! $up) {
            throw new RuntimeException('redis unavailable');
        }

        $name = str_starts_with($key, 'queues:') ? substr($key, 7) : $key;

        return (int) ($queueSizes[$name] ?? 0);
    });
    $factory = Mockery::mock(RedisFactory::class);
    $factory->shouldReceive('connection')->with('cache')->andReturn($cache);
    $factory->shouldReceive('connection')->with('queue')->andReturn($queue);
    app()->instance(RedisFactory::class, $factory);
}

function opsHardeningHeartbeat(?string $at = null): void
{
    Cache::store('array')->put(
        'ops:scheduler:last_heartbeat_at',
        $at ?? '2026-12-27T10:00:00Z',
        now()->addHour(),
    );
}

/**
 * @param  array<string, bool|string>  $options
 * @return array{exit: int, raw: string, json: array<string, mixed>}
 */
function opsHardeningRunHealth(array $options = []): array
{
    $exit = Artisan::call('ops:health', array_merge(['--json' => true], $options));
    $raw = trim(Artisan::output());
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

    return ['exit' => $exit, 'raw' => $raw, 'json' => $decoded];
}

it('locks redis isolation, queue after_commit and timeout/grace invariants', function () {
    expect((string) config('database.redis.default.database'))->toBe('0')
        ->and((string) config('database.redis.cache.database'))->toBe('1')
        ->and((string) config('database.redis.queue.database'))->toBe('2')
        ->and((string) config('database.redis.session.database'))->toBe('3')
        ->and((string) config('database.redis.queue.prefix'))->toContain('selarasa_horizon:')
        ->and(config('queue.connections.redis.connection'))->toBe('queue')
        ->and(config('queue.connections.redis.after_commit'))->toBeTrue()
        ->and((int) config('queue.connections.redis.retry_after'))
        ->toBeGreaterThan((int) config('ops.worker.timeout_seconds'))
        ->and((int) config('ops.worker.stop_grace_period_seconds'))
        ->toBeGreaterThan((int) config('ops.worker.timeout_seconds'))
        ->and((string) config('cache.stores.redis.lock_connection'))->toBe('cache')
        ->and(app()->isProduction())->toBeFalse();
});

it('writes the scheduler heartbeat to the cache store and pings the optional monitor', function () {
    Http::fake(['https://monitor.example/ping' => Http::response('ok', 200)]);
    config()->set('ops.scheduler.heartbeat_url', 'https://monitor.example/ping');

    app(SchedulerHeartbeat::class)->run();

    expect(Cache::store('array')->get('ops:scheduler:last_heartbeat_at'))
        ->toBe('2026-12-27T10:00:00Z');
    Http::assertSent(static fn ($request): bool => $request->url() === 'https://monitor.example/ping');
});

it('keeps the heartbeat recorded and only warns when the optional ping fails', function () {
    Log::spy();
    Http::fake(['https://monitor.example/ping' => Http::response('down', 500)]);
    config()->set('ops.scheduler.heartbeat_url', 'https://monitor.example/ping');

    app(SchedulerHeartbeat::class)->run();

    expect(Cache::store('array')->get('ops:scheduler:last_heartbeat_at'))
        ->toBe('2026-12-27T10:00:00Z');
    Log::shouldHaveReceived('warning')->once();
});

it('reports healthy zero-secret ops:health JSON output', function () {
    opsHardeningBindRedis(true, ['webhooks' => 0, 'payments' => 1, 'default' => 0]);
    opsHardeningHeartbeat();

    $result = opsHardeningRunHealth();

    expect($result['exit'])->toBe(0)
        ->and($result['json']['status'])->toBe('ok')
        ->and($result['json']['healthy'])->toBeTrue()
        ->and($result['json']['checks']['database']['status'])->toBe('ok')
        ->and($result['json']['checks']['redis_cache'])->toMatchArray([
            'status' => 'ok',
            'isolated_db' => true,
        ])
        ->and($result['json']['checks']['redis_queue']['status'])->toBe('ok')
        ->and($result['json']['checks']['scheduler_heartbeat'])->toMatchArray([
            'status' => 'ok',
            'last_heartbeat_at' => '2026-12-27T10:00:00+00:00',
            'age_seconds' => 0,
        ])
        ->and($result['json']['checks']['queue_worker'])->toMatchArray([
            'status' => 'ok',
            'mode' => 'queue_work',
            'worker_mode' => 'queue_work',
            'queues' => ['webhooks' => 0, 'payments' => 1, 'default' => 0],
            'failed_jobs_total' => 0,
            'failed_jobs_24h' => 0,
        ])
        ->and($result['json']['checks']['payments_config'])->toMatchArray([
            'status' => 'ok',
            'current_configured' => true,
            'previous_configured' => false,
            'previous_expired' => false,
            'previous_matches_current' => false,
            'server_key_fallback_enabled' => false,
        ])
        ->and($result['json']['checks']['runtime_drivers'])->toMatchArray([
            'status' => 'ok',
            'cache_driver' => 'array',
            'queue_driver' => 'sync',
        ])
        ->and($result['raw'])->not->toContain(OPS_HARDENING_SECRET)
        ->and($result['raw'])->not->toContain('ops1-server-key-fixture');
});

it('fails ops:health on a stale heartbeat and supports the bootstrap allow flag', function () {
    opsHardeningBindRedis();
    opsHardeningHeartbeat('2026-12-27T09:56:00Z');

    $stale = opsHardeningRunHealth();

    expect($stale['exit'])->toBe(1)
        ->and($stale['json']['status'])->toBe('fail')
        ->and($stale['json']['checks']['scheduler_heartbeat']['status'])->toBe('fail')
        ->and($stale['json']['checks']['scheduler_heartbeat']['age_seconds'])->toBe(240);

    $allowed = opsHardeningRunHealth(['--allow-stale-heartbeat' => true]);

    expect($allowed['exit'])->toBe(0)
        ->and($allowed['json']['status'])->toBe('degraded')
        ->and($allowed['json']['healthy'])->toBeFalse()
        ->and($allowed['json']['checks']['scheduler_heartbeat']['status'])->toBe('warning');
});

it('fails ops:health when redis is unavailable', function () {
    opsHardeningBindRedis(false);
    opsHardeningHeartbeat();

    $result = opsHardeningRunHealth();

    expect($result['exit'])->toBe(1)
        ->and($result['json']['status'])->toBe('fail')
        ->and($result['json']['checks']['redis_cache']['status'])->toBe('fail')
        ->and($result['json']['checks']['redis_queue']['status'])->toBe('fail')
        ->and($result['json']['checks']['queue_worker']['status'])->toBe('fail');
});

it('enforces production payments configuration and runtime drivers without leaking secrets', function () {
    app()->detectEnvironment(static fn (): string => 'production');
    config()->set('cache.default', 'redis');
    config()->set('queue.default', 'redis');
    opsHardeningBindRedis();
    opsHardeningHeartbeat();

    $healthy = opsHardeningRunHealth();
    expect($healthy['exit'])->toBe(0)
        ->and($healthy['json']['status'])->toBe('ok')
        ->and($healthy['raw'])->not->toContain(OPS_HARDENING_SECRET);

    config()->set('payments.profiles.midtrans_default.signature_secret_key', 'too-short');
    $short = opsHardeningRunHealth();
    expect($short['exit'])->toBe(1)
        ->and($short['json']['checks']['payments_config']['status'])->toBe('fail')
        ->and($short['raw'])->not->toContain('too-short');

    config()->set('payments.profiles.midtrans_default.signature_secret_key', OPS_HARDENING_SECRET);
    config()->set('payments.profiles.midtrans_default.allow_server_key_signature_fallback', true);
    $fallback = opsHardeningRunHealth();
    expect($fallback['exit'])->toBe(1)
        ->and($fallback['json']['checks']['payments_config']['status'])->toBe('fail')
        ->and($fallback['json']['checks']['payments_config']['server_key_fallback_enabled'])->toBeTrue();

    config()->set('payments.profiles.midtrans_default.allow_server_key_signature_fallback', false);
    config()->set('payments.profiles.midtrans_default.signature_secret_key_previous_expires_at', 'besok');
    $badExpiry = opsHardeningRunHealth();
    expect($badExpiry['exit'])->toBe(1)
        ->and($badExpiry['json']['checks']['payments_config']['status'])->toBe('fail')
        ->and($badExpiry['raw'])->not->toContain(OPS_HARDENING_SECRET);
});

it('flags previous_matches_current as a warning and fails when production redis DBs collide', function () {
    app()->detectEnvironment(static fn (): string => 'production');
    config()->set('cache.default', 'redis');
    config()->set('queue.default', 'redis');
    opsHardeningBindRedis();
    opsHardeningHeartbeat();

    config()->set('payments.profiles.midtrans_default.signature_secret_key_previous', OPS_HARDENING_SECRET);
    $duplicate = opsHardeningRunHealth();

    expect($duplicate['exit'])->toBe(0)
        ->and($duplicate['json']['status'])->toBe('degraded')
        ->and($duplicate['json']['checks']['payments_config']['previous_matches_current'])->toBeTrue()
        ->and($duplicate['raw'])->not->toContain(OPS_HARDENING_SECRET);

    config()->set('payments.profiles.midtrans_default.signature_secret_key_previous', null);
    config()->set('database.redis.queue.database', '1');
    $collision = opsHardeningRunHealth();

    expect($collision['exit'])->toBe(1)
        ->and($collision['json']['checks']['redis_cache'])->toMatchArray([
            'status' => 'fail',
            'isolated_db' => false,
        ])
        ->and($collision['json']['checks']['redis_queue']['status'])->toBe('fail');
});

it('fails production runtime drivers when cache or queue is not redis', function () {
    app()->detectEnvironment(static fn (): string => 'production');
    config()->set('cache.default', 'array');
    config()->set('queue.default', 'sync');
    opsHardeningBindRedis();
    opsHardeningHeartbeat();

    $result = opsHardeningRunHealth();

    expect($result['exit'])->toBe(1)
        ->and($result['json']['checks']['runtime_drivers'])->toMatchArray([
            'status' => 'fail',
            'cache_driver' => 'array',
            'queue_driver' => 'sync',
        ]);
});

it('protects the ops health endpoint with active admin only and no outlet header', function () {
    opsHardeningBindRedis();
    opsHardeningHeartbeat();

    $admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    Sanctum::actingAs($admin);

    $response = $this->getJson('/api/v1/backoffice/ops/health')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('healthy', true)
        ->assertJsonMissingPath('checks.secret')
        ->assertJsonPath('checks.queue_worker.worker_mode', 'queue_work');

    expect($response->getContent())->not->toContain(OPS_HARDENING_SECRET);

    Sanctum::actingAs(User::factory()->create(['role' => Role::Admin->value, 'is_active' => false]));
    $this->getJson('/api/v1/backoffice/ops/health')->assertForbidden();

    foreach ([Role::Manager, Role::Cashier, Role::Inventory, Role::Kitchen] as $role) {
        Sanctum::actingAs(User::factory()->create(['role' => $role->value, 'is_active' => true]));
        $this->getJson('/api/v1/backoffice/ops/health')->assertForbidden();
    }
});

it('requires authentication for the ops health endpoint', function () {
    opsHardeningBindRedis();
    opsHardeningHeartbeat();

    $this->getJson('/api/v1/backoffice/ops/health')->assertUnauthorized();
});

it('returns structured fail JSON and 503 when the heartbeat cache store throws', function () {
    opsHardeningBindRedis();
    Cache::shouldReceive('store')
        ->andThrow(new RuntimeException('redis connection lost secret-dsn'));

    $result = opsHardeningRunHealth();

    expect($result['exit'])->toBe(1)
        ->and($result['json']['status'])->toBe('fail')
        ->and($result['json']['healthy'])->toBeFalse()
        ->and($result['json']['checks']['scheduler_heartbeat'])->toMatchArray([
            'status' => 'fail',
            'last_heartbeat_at' => null,
            'age_seconds' => null,
            'error' => 'cache_store_unavailable',
        ])
        ->and($result['raw'])->not->toContain('secret-dsn')
        ->and($result['raw'])->not->toContain('RuntimeException');

    Sanctum::actingAs(User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]));

    $response = $this->getJson('/api/v1/backoffice/ops/health');

    $response->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('checks.scheduler_heartbeat.status', 'fail')
        ->assertJsonPath('checks.scheduler_heartbeat.error', 'cache_store_unavailable');
    expect($response->getContent())->not->toContain('secret-dsn');
});

it('returns 503 from the ops health endpoint when degraded or failing', function () {
    opsHardeningBindRedis();
    opsHardeningHeartbeat('2026-12-27T09:56:00Z');
    Sanctum::actingAs(User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]));

    $this->getJson('/api/v1/backoffice/ops/health')
        ->assertStatus(503)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('checks.scheduler_heartbeat.status', 'fail');
});
