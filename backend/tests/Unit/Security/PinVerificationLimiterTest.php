<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

uses(TestCase::class);

function pinLimiterRequest(array $payload): Request
{
    $request = Request::create('/api/v1/pos/shifts/current/cash-movements', 'POST', $payload);
    $request->setUserResolver(fn () => User::factory()->make());

    return $request;
}

describe('pin-verification limiter', function () {

    it('returns two caps when supervisor credentials are sent', function () {
        $limits = RateLimiter::limiter('pin-verification')(pinLimiterRequest([
            'approval_username' => 'Manager',
            'approval_pin' => '123456',
        ]));

        expect($limits)->toHaveCount(2)
            ->and($limits[0]->maxAttempts)->toBe(5)
            ->and($limits[0]->key)->toContain('manager')
            ->and($limits[1]->maxAttempts)->toBe(10);
    });

    it('keeps the single cap for self PIN verification', function () {
        $limits = RateLimiter::limiter('pin-verification')(pinLimiterRequest(['pin_code' => '123456']));

        expect($limits)->toHaveCount(1)
            ->and($limits[0]->maxAttempts)->toBe(5);
    });

    it('applies no cap when no pin is sent', function () {
        $limits = RateLimiter::limiter('pin-verification')(pinLimiterRequest([]));

        expect($limits)->toHaveCount(1)
            ->and($limits[0]->key)->toBe('');
    });
});
