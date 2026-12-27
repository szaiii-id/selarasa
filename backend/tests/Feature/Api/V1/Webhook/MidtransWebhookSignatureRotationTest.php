<?php

declare(strict_types=1);

use App\Models\PaymentEvent;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const OPS1_CURRENT_SECRET = 'current-secret-0123456789abcdef0123456789';

const OPS1_PREVIOUS_SECRET = 'previous-secret-0123456789abcdef0123456789';

const OPS1_SERVER_KEY = 'server-key-fixture-0123456789';

beforeEach(function () {
    config()->set('payments.providers.midtrans', [
        'default_webhook_profile' => 'midtrans_default',
        'base_url' => 'https://api.sandbox.midtrans.com',
        'is_production' => false,
    ]);
    config()->set('payments.profiles.midtrans_default', [
        'provider' => 'midtrans',
        'server_key' => OPS1_SERVER_KEY,
        'client_key' => 'client-key-fixture',
        'signature_secret_key' => OPS1_CURRENT_SECRET,
        'signature_secret_key_previous' => OPS1_PREVIOUS_SECRET,
        'signature_secret_key_previous_expires_at' => '2026-12-31T23:59:59Z',
        'allow_server_key_signature_fallback' => false,
        'acquirer' => null,
    ]);

    Carbon::setTestNow('2026-12-27 10:00:00');
    RateLimiter::clear('webhook:midtrans|midtrans_default|127.0.0.1');
    RateLimiter::clear('webhook:midtrans|default|127.0.0.1');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array<string, mixed>
 */
function ops1RotationPayload(string $transactionId = 'tx-ops1-1'): array
{
    return [
        'transaction_time' => '2026-12-27 10:00:00',
        'transaction_status' => 'settlement',
        'transaction_id' => $transactionId,
        'status_message' => 'midtrans payment notification',
        'status_code' => '200',
        'payment_type' => 'qris',
        'order_id' => 'SR-OPS1-ROTATE-1',
        'merchant_id' => 'G000000000',
        'gross_amount' => '55000.00',
        'fraud_status' => 'accept',
        'currency' => 'IDR',
    ];
}

function ops1SignedWebhookRequest($test, array $payload, string $secret): TestResponse
{
    $payload['signature_key'] = hash(
        'sha512',
        $payload['order_id'].$payload['status_code'].$payload['gross_amount'].$secret,
    );
    $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    return $test->call(
        'POST',
        '/api/v1/webhooks/payments/midtrans/midtrans_default',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        $raw,
    );
}

it('accepts a current-key webhook without warnings', function () {
    Log::spy();

    $response = ops1SignedWebhookRequest($this, ops1RotationPayload(), OPS1_CURRENT_SECRET);

    $response->assertOk()->assertJsonPath('received', true);
    expect(PaymentEvent::query()->count())->toBe(1);
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('accepts a previous-key webhook before expiry and logs a zero-secret warning', function () {
    Log::spy();
    $payload = ops1RotationPayload('tx-ops1-previous');
    $signature = hash(
        'sha512',
        $payload['order_id'].$payload['status_code'].$payload['gross_amount'].OPS1_PREVIOUS_SECRET,
    );

    $response = ops1SignedWebhookRequest($this, $payload, OPS1_PREVIOUS_SECRET);

    $response->assertOk()->assertJsonPath('received', true);
    expect(PaymentEvent::query()->count())->toBe(1);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context = []) use ($signature): bool {
            $encoded = json_encode([$message, $context], JSON_THROW_ON_ERROR);

            return $message === 'webhook_signature_previous_key_used'
                && $context['matched_key_slot'] === 'previous'
                && $context['profile'] === 'midtrans_default'
                && ! str_contains($encoded, OPS1_CURRENT_SECRET)
                && ! str_contains($encoded, OPS1_PREVIOUS_SECRET)
                && ! str_contains($encoded, $signature);
        });

    expect($response->getContent())
        ->not->toContain(OPS1_CURRENT_SECRET)
        ->not->toContain(OPS1_PREVIOUS_SECRET)
        ->not->toContain($signature);
});

it('returns generic 401 for expired previous keys without storing events', function (string $moment) {
    Carbon::setTestNow($moment);
    Log::spy();
    $payload = ops1RotationPayload('tx-ops1-expired');
    $signature = hash(
        'sha512',
        $payload['order_id'].$payload['status_code'].$payload['gross_amount'].OPS1_PREVIOUS_SECRET,
    );

    $response = ops1SignedWebhookRequest($this, $payload, OPS1_PREVIOUS_SECRET);

    $response->assertStatus(401)->assertJsonPath('message', 'Invalid webhook signature.');
    expect(PaymentEvent::query()->count())->toBe(0)
        ->and($response->getContent())->not->toContain($signature)
        ->not->toContain(OPS1_CURRENT_SECRET)
        ->not->toContain(OPS1_PREVIOUS_SECRET);
    Log::shouldNotHaveReceived('warning');
})->with([
    'exact expiry boundary' => '2026-12-31 23:59:59',
    'after expiry' => '2027-01-01 00:00:00',
]);

it('fails closed for malformed previous expiry with a zero-secret error log', function () {
    config()->set(
        'payments.profiles.midtrans_default.signature_secret_key_previous_expires_at',
        'besok',
    );
    Log::spy();
    $payload = ops1RotationPayload('tx-ops1-malformed');
    $signature = hash(
        'sha512',
        $payload['order_id'].$payload['status_code'].$payload['gross_amount'].OPS1_PREVIOUS_SECRET,
    );

    $response = ops1SignedWebhookRequest($this, $payload, OPS1_PREVIOUS_SECRET);

    $response->assertStatus(401)->assertJsonPath('message', 'Invalid webhook signature.');
    expect(PaymentEvent::query()->count())->toBe(0)
        ->and($response->getContent())->not->toContain($signature)
        ->not->toContain(OPS1_PREVIOUS_SECRET);

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(function (string $message, array $context = []) use ($signature): bool {
            $encoded = json_encode([$message, $context], JSON_THROW_ON_ERROR);

            return $message === 'webhook_signature_previous_expiry_invalid'
                && ! str_contains($encoded, OPS1_PREVIOUS_SECRET)
                && ! str_contains($encoded, $signature);
        });
});

it('ignores a whitespace previous secret and rejects its signature', function () {
    config()->set('payments.profiles.midtrans_default.signature_secret_key_previous', '   ');

    $response = ops1SignedWebhookRequest($this, ops1RotationPayload('tx-ops1-whitespace'), '   ');

    $response->assertStatus(401)->assertJsonPath('message', 'Invalid webhook signature.');
    expect(PaymentEvent::query()->count())->toBe(0);
});

it('rejects server key signatures when fallback is disabled', function () {
    Log::spy();
    $payload = ops1RotationPayload('tx-ops1-server-key');
    $signature = hash(
        'sha512',
        $payload['order_id'].$payload['status_code'].$payload['gross_amount'].OPS1_SERVER_KEY,
    );

    $response = ops1SignedWebhookRequest($this, $payload, OPS1_SERVER_KEY);

    $response->assertStatus(401)->assertJsonPath('message', 'Invalid webhook signature.');
    expect(PaymentEvent::query()->count())->toBe(0)
        ->and($response->getContent())->not->toContain($signature)
        ->not->toContain(OPS1_SERVER_KEY);
    Log::shouldNotHaveReceived('warning');
});

it('fails closed in production when the current secret is missing and fallback is disabled', function () {
    app()->detectEnvironment(static fn (): string => 'production');
    config()->set('payments.profiles.midtrans_default.signature_secret_key', null);
    config()->set('payments.profiles.midtrans_default.signature_secret_key_previous', null);
    config()->set('payments.profiles.midtrans_default.allow_server_key_signature_fallback', false);
    Log::spy();

    $payload = ops1RotationPayload('tx-ops1-prod-missing-current');
    $signature = hash(
        'sha512',
        $payload['order_id'].$payload['status_code'].$payload['gross_amount'].OPS1_SERVER_KEY,
    );

    $response = ops1SignedWebhookRequest($this, $payload, OPS1_SERVER_KEY);

    $response->assertStatus(401)->assertJsonPath('message', 'Invalid webhook signature.');
    expect(PaymentEvent::query()->count())->toBe(0)
        ->and($response->getContent())->not->toContain($signature)
        ->not->toContain(OPS1_SERVER_KEY);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context = []) use ($signature): bool {
            $encoded = json_encode([$message, $context], JSON_THROW_ON_ERROR);

            return $message === 'webhook_signature_secret_key_missing'
                && $context['fallback_allowed'] === false
                && ! str_contains($encoded, OPS1_SERVER_KEY)
                && ! str_contains($encoded, $signature);
        });
});

it('also rejects a missing current secret outside production unless fallback is explicitly enabled', function () {
    config()->set('payments.profiles.midtrans_default.signature_secret_key', null);
    config()->set('payments.profiles.midtrans_default.signature_secret_key_previous', null);
    config()->set('payments.profiles.midtrans_default.allow_server_key_signature_fallback', false);
    Log::spy();

    $payload = ops1RotationPayload('tx-ops1-testing-missing-current');
    $response = ops1SignedWebhookRequest($this, $payload, OPS1_SERVER_KEY);

    $response->assertStatus(401)->assertJsonPath('message', 'Invalid webhook signature.');
    expect(PaymentEvent::query()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->once();

    config()->set('payments.profiles.midtrans_default.allow_server_key_signature_fallback', true);
    $allowed = ops1SignedWebhookRequest($this, ops1RotationPayload('tx-ops1-testing-explicit-fallback'), OPS1_SERVER_KEY);

    $allowed->assertOk()->assertJsonPath('received', true);
    expect(PaymentEvent::query()->count())->toBe(1);
});
