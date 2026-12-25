<?php

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

uses(TestCase::class);

function paymentWebhookLimiterRequest(string $provider, ?string $profile): Request
{
    $uri = '/api/v1/webhooks/payments/'.$provider.($profile !== null ? '/'.$profile : '');

    $request = Request::create($uri, 'POST');
    $route = new Route(
        ['POST'],
        'api/v1/webhooks/payments/{provider}'.($profile !== null ? '/{profile}' : ''),
        fn () => null,
    );
    $route->bind($request);
    $route->setParameter('provider', $provider);

    if ($profile !== null) {
        $route->setParameter('profile', $profile);
    }

    $request->setRouteResolver(fn () => $route);

    return $request;
}

describe('payment webhook rate limiter', function () {

    it('allows 300 requests per minute per provider, profile, and IP', function () {
        $limit = RateLimiter::limiter('payment-webhook')(
            paymentWebhookLimiterRequest('sandbox', 'sandbox_secondary')
        );

        expect($limit->maxAttempts)->toBe(300)
            ->and($limit->key)->toBe('webhook:sandbox|sandbox_secondary|127.0.0.1');
    });

    it('uses the default profile segment when the URL profile is absent', function () {
        $limit = RateLimiter::limiter('payment-webhook')(
            paymentWebhookLimiterRequest('sandbox', null)
        );

        expect($limit->maxAttempts)->toBe(300)
            ->and($limit->key)->toBe('webhook:sandbox|default|127.0.0.1');
    });

    it('isolates provider and profile buckets', function () {
        $first = RateLimiter::limiter('payment-webhook')(paymentWebhookLimiterRequest('sandbox', 'sandbox_default'));
        $second = RateLimiter::limiter('payment-webhook')(paymentWebhookLimiterRequest('sandbox', 'sandbox_secondary'));
        $third = RateLimiter::limiter('payment-webhook')(paymentWebhookLimiterRequest('midtrans', 'midtrans_default'));

        expect($first->key)->not->toBe($second->key)
            ->and($first->key)->not->toBe($third->key);
    });
});
