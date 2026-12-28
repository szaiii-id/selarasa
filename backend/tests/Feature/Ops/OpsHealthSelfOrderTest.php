<?php

use App\Services\SelfOrder\TableQrService;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SelfOrderApiWorld;

uses(RefreshDatabase::class, SelfOrderApiWorld::class);

beforeEach(function () {
    $this->setUpSelfOrderWorld();
    config()->set('ops.scheduler.store', 'array');
    config()->set('ops.scheduler.heartbeat_url', '');
    config()->set('ops.scheduler.heartbeat_max_age_seconds', 180);
    config()->set('payments.providers.midtrans.default_webhook_profile', 'midtrans_default');
    config()->set('payments.profiles.midtrans_default', [
        'provider' => 'midtrans',
        'server_key' => 'ops-self-order-server-key-0123456789',
        'client_key' => 'ops-self-order-client-key',
        'signature_secret_key' => 'ops-self-order-secret-0123456789abcdef',
        'signature_secret_key_previous' => null,
        'signature_secret_key_previous_expires_at' => null,
        'allow_server_key_signature_fallback' => false,
        'acquirer' => null,
    ]);
    Cache::store('array')->flush();
    Cache::store('array')->put('ops:scheduler:last_heartbeat_at', now('UTC')->toIso8601String(), now()->addHour());
});

function opsSelfOrderBindRedis(): void
{
    $cache = Mockery::mock();
    $cache->shouldReceive('ping')->andReturnTrue();
    $queue = Mockery::mock();
    $queue->shouldReceive('ping')->andReturnTrue();
    $queue->shouldReceive('llen')->andReturn(0);
    $factory = Mockery::mock(RedisFactory::class);
    $factory->shouldReceive('connection')->with('cache')->andReturn($cache);
    $factory->shouldReceive('connection')->with('queue')->andReturn($queue);
    app()->instance(RedisFactory::class, $factory);
}

/**
 * @return array{exit: int, raw: string, json: array<string, mixed>}
 */
function opsSelfOrderRunHealth(): array
{
    $exit = Artisan::call('ops:health', ['--json' => true]);
    $raw = trim(Artisan::output());
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

    return ['exit' => $exit, 'raw' => $raw, 'json' => $decoded];
}

it('reports zero-secret self_order counts and warns when enabled without an active QR', function () {
    opsSelfOrderBindRedis();
    $submitted = $this->submitPublic()->assertCreated();
    $this->flushHeaders();

    $healthy = opsSelfOrderRunHealth();
    expect($healthy['json']['checks']['self_order'])->toMatchArray([
        'status' => 'ok',
        'enabled' => true,
        'active_qr_count' => 1,
        'pending_confirmation_count' => 1,
    ])->and($healthy['raw'])->not->toContain('ops-self-order-secret')
        ->and($healthy['raw'])->not->toContain($submitted->json('data.tracking_token'));

    app(TableQrService::class)->revoke((int) $this->outlet->id, (int) $this->table->id, null, $this->admin);

    $warning = opsSelfOrderRunHealth();
    expect($warning['json']['checks']['self_order'])->toMatchArray([
        'status' => 'warning',
        'enabled' => true,
        'active_qr_count' => 0,
        'pending_confirmation_count' => 1,
    ]);
});

it('catches self_order query failures without throwing a 500 or leaking database errors', function () {
    opsSelfOrderBindRedis();
    Schema::rename('self_order_requests', 'self_order_requests_health_broken');
    DB::beginTransaction();

    try {
        $failed = opsSelfOrderRunHealth();

        expect($failed['exit'])->toBe(1)
            ->and($failed['json']['status'])->toBe('fail')
            ->and($failed['json']['checks']['self_order'])->toMatchArray([
                'status' => 'fail',
                'enabled' => true,
                'active_qr_count' => null,
                'pending_confirmation_count' => null,
            ])
            ->and($failed['raw'])->not->toContain('SQLSTATE')
            ->and($failed['raw'])->not->toContain('Exception');
    } finally {
        if (DB::transactionLevel() > 1) {
            DB::rollBack();
        }
        Schema::rename('self_order_requests_health_broken', 'self_order_requests');
    }
});
