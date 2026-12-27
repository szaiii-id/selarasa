<?php

declare(strict_types=1);

use App\DTOs\Payment\WebhookSignatureResult;
use App\Services\Payment\WebhookSignatureVerifier;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ops1VerifierProfile(array $overrides = []): array
{
    return array_merge([
        'provider' => 'midtrans',
        'server_key' => 'server-key-fixture-0123456789',
        'signature_secret_key' => 'current-secret-0123456789abcdef0123456789',
        'signature_secret_key_previous' => 'previous-secret-0123456789abcdef0123456789',
        'signature_secret_key_previous_expires_at' => '2026-12-31T23:59:59Z',
        'allow_server_key_signature_fallback' => false,
    ], $overrides);
}

function ops1WebhookSign(string $secret, string $orderId = 'SR-OPS1-1', string $statusCode = '200', string $gross = '55000.00'): string
{
    return hash('sha512', $orderId.$statusCode.$gross.$secret);
}

it('accepts the current key without warnings', function () {
    Log::spy();
    $profile = ops1VerifierProfile();

    $result = (new WebhookSignatureVerifier)->verify(
        'midtrans_default',
        $profile,
        'SR-OPS1-1',
        '200',
        '55000.00',
        ops1WebhookSign((string) $profile['signature_secret_key']),
    );

    expect($result->matched)->toBeTrue()
        ->and($result->slot)->toBe(WebhookSignatureResult::SLOT_CURRENT);

    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('accepts the previous key before expiry and logs a zero-secret structured warning', function () {
    Log::spy();
    Carbon::setTestNow('2026-12-30 12:00:00');
    $profile = ops1VerifierProfile();
    $secret = (string) $profile['signature_secret_key_previous'];
    $otherSecret = (string) $profile['signature_secret_key'];
    $signature = ops1WebhookSign($secret);

    $result = (new WebhookSignatureVerifier)->verify(
        'midtrans_default',
        $profile,
        'SR-OPS1-1',
        '200',
        '55000.00',
        $signature,
    );

    expect($result->matched)->toBeTrue()
        ->and($result->slot)->toBe(WebhookSignatureResult::SLOT_PREVIOUS);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context = []) use ($secret, $otherSecret, $signature): bool {
            $encoded = json_encode([$message, $context], JSON_THROW_ON_ERROR);

            return $message === 'webhook_signature_previous_key_used'
                && $context['event'] === 'webhook_signature_previous_key_used'
                && $context['provider'] === 'midtrans'
                && $context['profile'] === 'midtrans_default'
                && $context['matched_key_slot'] === 'previous'
                && $context['previous_expires_at'] === '2026-12-31T23:59:59Z'
                && ! str_contains($encoded, $secret)
                && ! str_contains($encoded, $otherSecret)
                && ! str_contains($encoded, $signature);
        });
});

it('rejects the previous key at and after its expiry boundary', function () {
    Log::spy();
    $profile = ops1VerifierProfile();
    $signature = ops1WebhookSign((string) $profile['signature_secret_key_previous']);
    $verifier = new WebhookSignatureVerifier;

    foreach (['2026-12-31 23:59:59', '2027-01-01 00:00:00'] as $moment) {
        Carbon::setTestNow($moment);
        $result = $verifier->verify(
            'midtrans_default',
            $profile,
            'SR-OPS1-1',
            '200',
            '55000.00',
            $signature,
        );

        expect($result->matched)->toBeFalse()
            ->and($result->slot)->toBeNull();
    }

    Log::shouldNotHaveReceived('warning');
});

it('normalizes whitespace previous keys to null and rejects them', function () {
    $profile = ops1VerifierProfile([
        'signature_secret_key' => 'current-secret-0123456789abcdef0123456789',
        'signature_secret_key_previous' => '   ',
    ]);

    $result = (new WebhookSignatureVerifier)->verify(
        'midtrans_default',
        $profile,
        'SR-OPS1-1',
        '200',
        '55000.00',
        ops1WebhookSign('   '),
    );

    expect($result->matched)->toBeFalse()
        ->and((new WebhookSignatureVerifier)->inspect($profile)['previous_configured'])->toBeFalse();
});

it('fails closed and logs an error when the previous expiry is malformed', function () {
    Log::spy();
    $profile = ops1VerifierProfile([
        'signature_secret_key_previous_expires_at' => 'besok',
    ]);
    $secret = (string) $profile['signature_secret_key_previous'];
    $signature = ops1WebhookSign($secret);

    $result = (new WebhookSignatureVerifier)->verify(
        'midtrans_default',
        $profile,
        'SR-OPS1-1',
        '200',
        '55000.00',
        $signature,
    );

    expect($result->matched)->toBeFalse()
        ->and((new WebhookSignatureVerifier)->inspect($profile)['previous_expires_at_valid'])->toBeFalse();

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(function (string $message, array $context = []) use ($secret, $signature): bool {
            $encoded = json_encode([$message, $context], JSON_THROW_ON_ERROR);

            return $message === 'webhook_signature_previous_expiry_invalid'
                && $context['event'] === 'webhook_signature_previous_expiry_invalid'
                && $context['provider'] === 'midtrans'
                && $context['profile'] === 'midtrans_default'
                && ! str_contains($encoded, $secret)
                && ! str_contains($encoded, $signature);
        });
});

it('rejects server key signatures when current is missing and fallback is disabled with a zero-secret warning', function () {
    Log::spy();
    $profile = ops1VerifierProfile([
        'signature_secret_key' => null,
        'signature_secret_key_previous' => null,
        'allow_server_key_signature_fallback' => false,
    ]);
    $serverKey = (string) $profile['server_key'];
    $signature = ops1WebhookSign($serverKey);

    $result = (new WebhookSignatureVerifier)->verify(
        'midtrans_default',
        $profile,
        'SR-OPS1-1',
        '200',
        '55000.00',
        $signature,
    );

    expect($result->matched)->toBeFalse()
        ->and($result->slot)->toBeNull()
        ->and($result->reason)->toBe('signature_secret_key_missing');

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context = []) use ($serverKey, $signature): bool {
            $encoded = json_encode([$message, $context], JSON_THROW_ON_ERROR);

            return $message === 'webhook_signature_secret_key_missing'
                && $context['event'] === 'webhook_signature_secret_key_missing'
                && $context['fallback_allowed'] === false
                && ! str_contains($encoded, $serverKey)
                && ! str_contains($encoded, $signature);
        });
});

it('allows server key fallback when current is missing only with explicit opt-in', function () {
    Log::spy();
    $profile = ops1VerifierProfile([
        'signature_secret_key' => null,
        'signature_secret_key_previous' => null,
        'allow_server_key_signature_fallback' => true,
    ]);

    $result = (new WebhookSignatureVerifier)->verify(
        'midtrans_default',
        $profile,
        'SR-OPS1-1',
        '200',
        '55000.00',
        ops1WebhookSign((string) $profile['server_key']),
    );

    expect($result->matched)->toBeTrue()
        ->and($result->slot)->toBe(WebhookSignatureResult::SLOT_SERVER_KEY_FALLBACK)
        ->and($result->reason)->toBe('signature_secret_key_missing');

    Log::shouldHaveReceived('warning')->once();
});

it('rejects server key signatures while fallback is disabled and accepts them only when opted in', function () {
    Log::spy();
    $profile = ops1VerifierProfile();
    $signature = ops1WebhookSign((string) $profile['server_key']);
    $verifier = new WebhookSignatureVerifier;

    expect($verifier->verify(
        'midtrans_default',
        $profile,
        'SR-OPS1-1',
        '200',
        '55000.00',
        $signature,
    )->matched)->toBeFalse();

    $result = $verifier->verify(
        'midtrans_default',
        ops1VerifierProfile(['allow_server_key_signature_fallback' => true]),
        'SR-OPS1-1',
        '200',
        '55000.00',
        $signature,
    );

    expect($result->matched)->toBeTrue()
        ->and($result->slot)->toBe(WebhookSignatureResult::SLOT_SERVER_KEY_FALLBACK);

    Log::shouldHaveReceived('warning')->once();
});

it('inspects zero-secret configuration flags including duplicate previous keys', function () {
    $inspection = (new WebhookSignatureVerifier)->inspect(ops1VerifierProfile([
        'signature_secret_key_previous' => 'current-secret-0123456789abcdef0123456789',
    ]), Carbon::parse('2026-12-30T00:00:00Z'));

    expect($inspection)->toMatchArray([
        'current_configured' => true,
        'previous_configured' => true,
        'previous_expires_at_configured' => true,
        'previous_expires_at_valid' => true,
        'previous_expired' => false,
        'previous_matches_current' => true,
        'server_key_fallback_enabled' => false,
    ])->and(json_encode($inspection))->not->toContain('current-secret');
});
