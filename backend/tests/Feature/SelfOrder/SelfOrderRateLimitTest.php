<?php

use App\Models\DiningTable;
use App\Models\SelfOrderRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\SelfOrderApiWorld;

uses(RefreshDatabase::class, SelfOrderApiWorld::class);

beforeEach(function () {
    $this->setUpSelfOrderWorld();
});

function selfOrderLimitRequest(string $method, string $uri, string $token, string $ip): Request
{
    $request = Request::create(
        str_replace(['{token}', '{trackingToken}'], [$token, str_repeat('a', 64)], $uri),
        $method,
        server: ['REMOTE_ADDR' => $ip],
    );
    $route = new Route([$method], $uri, static fn () => null);
    $route->bind($request);
    $request->setRouteResolver(static fn () => $route);

    return $request;
}

it('keys submit limiters by token hash and exposes the required thresholds', function () {
    $token = str_repeat('a', 64);
    $ip = '203.0.113.10';
    $hash = hash('sha256', $token);

    $read = RateLimiter::limiter('public-self-order-read')(
        selfOrderLimitRequest('GET', '/api/v1/public/self-order/{token}/menu', $token, $ip),
    );
    $submit = RateLimiter::limiter('public-self-order-submit')(
        selfOrderLimitRequest('POST', '/api/v1/public/self-order/{token}/requests', $token, $ip),
    );
    $tracking = RateLimiter::limiter('public-self-order-tracking')(
        selfOrderLimitRequest('GET', '/api/v1/public/self-order/{token}/requests/{trackingToken}', $token, $ip),
    );

    expect($read->maxAttempts)->toBe(60)
        ->and($read->key)->toContain($ip)
        ->and($submit)->toHaveCount(2)
        ->and($submit[0]->maxAttempts)->toBe(10)
        ->and($submit[1]->maxAttempts)->toBe(30)
        ->and($submit[0]->key)->toContain($hash)
        ->and($submit[0]->key)->not->toContain($token)
        ->and($submit[1]->key)->toContain($ip)
        ->and($submit[1]->key)->not->toContain($token)
        ->and($tracking->maxAttempts)->toBe(30)
        ->and($tracking->key)->toContain($ip)
        ->and($tracking->key)->not->toContain($token);
});

it('limits one table submit spam without blocking another table on the same IP', function () {
    $ip = '203.0.113.11';
    $otherTable = DiningTable::factory()->create([
        'outlet_id' => $this->outlet->id,
        'dining_area_id' => $this->table->dining_area_id,
        'code' => 'A02',
        'name' => 'Meja A02',
    ]);
    $otherToken = $this->issueQr(tableId: (int) $otherTable->id);

    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    for ($i = 0; $i < 10; $i++) {
        $this->withHeaders([
            'Accept' => 'application/json',
            'Idempotency-Key' => (string) Str::uuid(),
        ])->postJson('/api/v1/public/self-order/'.$this->qrToken.'/requests', [])
            ->assertUnprocessable();
    }

    $this->withHeaders([
        'Accept' => 'application/json',
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/api/v1/public/self-order/'.$this->qrToken.'/requests', [])
        ->assertStatus(429);

    $this->withHeaders([
        'Accept' => 'application/json',
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/api/v1/public/self-order/'.$otherToken.'/requests', [])
        ->assertUnprocessable();

    expect(SelfOrderRequest::query()->count())->toBe(0);
    $this->flushHeaders();
});

it('uses a separate tracking limiter capped at 30 requests per IP per minute', function () {
    $ip = '203.0.113.12';
    $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    for ($i = 0; $i < 30; $i++) {
        $this->getJson('/api/v1/public/self-order/'.$this->qrToken.'/requests/'.str_repeat('a', 64))
            ->assertNotFound();
    }

    $this->getJson('/api/v1/public/self-order/'.$this->qrToken.'/requests/'.str_repeat('a', 64))
        ->assertStatus(429);

    $this->flushHeaders();
});
