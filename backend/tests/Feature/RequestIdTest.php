<?php

use App\Http\Middleware\RequestId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;

it('generates a UUID when the request has no X-Request-Id', function () {
    $response = (new RequestId)->handle(Request::create('/up'), fn () => response('ok'));

    expect(Str::isUuid($response->headers->get('X-Request-Id')))->toBeTrue();
});

it('echoes a valid incoming X-Request-Id', function () {
    $request = Request::create('/up');
    $request->headers->set('X-Request-Id', 'abc-123_XYZ.42');

    $response = (new RequestId)->handle($request, fn () => response('ok'));

    expect($response->headers->get('X-Request-Id'))->toBe('abc-123_XYZ.42');
});

it('trims a valid incoming X-Request-Id', function () {
    $request = Request::create('/up');
    $request->headers->set('X-Request-Id', '  abc-123  ');

    $response = (new RequestId)->handle($request, fn () => response('ok'));

    expect($response->headers->get('X-Request-Id'))->toBe('abc-123');
});

it('accepts an incoming X-Request-Id of exactly 64 characters', function () {
    $incoming = str_repeat('a', 64);
    $request = Request::create('/up');
    $request->headers->set('X-Request-Id', $incoming);

    $response = (new RequestId)->handle($request, fn () => response('ok'));

    expect($response->headers->get('X-Request-Id'))->toBe($incoming);
});

it('ignores an unsafe incoming X-Request-Id', function (string $incoming) {
    $request = Request::create('/up');
    $request->headers->set('X-Request-Id', $incoming);

    $response = (new RequestId)->handle($request, fn () => response('ok'));

    expect($response->headers->get('X-Request-Id'))
        ->not->toBe($incoming)
        ->and(Str::isUuid($response->headers->get('X-Request-Id')))->toBeTrue();
})->with([
    'too long' => [str_repeat('a', 65)],
    'invalid characters' => ['abc 123'],
    'log injection' => ["abc\nDEF"],
    'blank' => ['   '],
]);

it('puts the request id in the shared context', function () {
    $request = Request::create('/up');
    $request->headers->set('X-Request-Id', 'log-correlation-42');

    (new RequestId)->handle($request, fn () => response('ok'));

    expect(Context::get('request_id'))->toBe('log-correlation-42');
});

it('includes the request id in log records written during the request', function () {
    $handler = new TestHandler;
    Log::getLogger()->pushHandler($handler);

    $request = Request::create('/up');
    $request->headers->set('X-Request-Id', 'log-correlation-42');

    (new RequestId)->handle($request, function () {
        Log::info('logged during the request');

        return response('ok');
    });

    $records = $handler->getRecords();

    expect($records)->toHaveCount(1)
        ->and($records[0]->extra['request_id'] ?? null)->toBe('log-correlation-42');
});

it('adds the request id header to http responses', function () {
    $this->get('/up')
        ->assertOk()
        ->assertHeader('X-Request-Id');
});

it('echoes the incoming request id on http responses', function () {
    $this->get('/up', ['X-Request-Id' => 'client-correlation-123'])
        ->assertOk()
        ->assertHeader('X-Request-Id', 'client-correlation-123');
});

it('adds the request id header to error responses', function () {
    $this->getJson('/api/v1/auth/me')
        ->assertStatus(401)
        ->assertHeader('X-Request-Id');
});

it('exposes the request id header to allowed browser origins', function () {
    config(['cors.allowed_origins' => ['http://localhost:5173']]);

    $response = $this->getJson('/api/v1/auth/me', ['Origin' => 'http://localhost:5173']);

    $response->assertStatus(401)
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
        ->assertHeader('X-Request-Id');

    expect($response->headers->get('Access-Control-Expose-Headers'))
        ->toContain('X-Request-Id');
});
