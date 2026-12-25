<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Outlet;
use App\Models\PaymentEvent;
use App\Models\PaymentEventDispatch;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

function webhookSecurityCreateIntent(array $overrides = []): PaymentIntent
{
    $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $user = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]);
    $shift = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $user->id,
    ]);

    return PaymentIntent::query()->create(array_merge([
        'uuid' => (string) Str::uuid(),
        'outlet_id' => $outlet->id,
        'cashier_shift_id' => $shift->id,
        'created_by_user_id' => $user->id,
        'source_type' => PaymentIntent::SOURCE_DIRECT_CHECKOUT,
        'open_bill_id' => null,
        'open_bill_version' => null,
        'settled_order_id' => null,
        'provider' => PaymentIntent::PROVIDER_SANDBOX,
        'credential_profile_key' => 'sandbox_default',
        'payment_method' => PaymentIntent::METHOD_QRIS,
        'merchant_order_id' => 'SR-01-'.Str::upper(Str::random(10)),
        'external_payment_id' => null,
        'qr_string' => null,
        'qr_image_url' => null,
        'amount' => '55000.00',
        'captured_amount' => null,
        'snapshot_version' => 1,
        'pricing_snapshot' => ['grand_total' => '55000.00'],
        'cart_snapshot' => ['items' => []],
        'open_bill_fingerprint' => null,
        'mdr_rate_id' => null,
        'estimated_mdr_amount' => null,
        'actual_mdr_amount' => null,
        'idempotency_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', Str::uuid()->toString()),
        'status' => PaymentIntent::STATUS_PENDING,
        'settled_after_shift_close' => false,
        'version' => 0,
        'expires_at' => now()->addMinutes(5),
    ], $overrides));
}

function webhookSecurityCreateRefund(
    PaymentIntent $intent,
    string $refundKey = 'rf-webhook-1',
    array $overrides = [],
): PaymentRefund {
    return PaymentRefund::query()->create(array_merge([
        'uuid' => (string) Str::uuid(),
        'outlet_id' => $intent->outlet_id,
        'payment_intent_id' => $intent->id,
        'order_id' => null,
        'provider' => $intent->provider,
        'refund_type' => PaymentRefund::TYPE_FULL,
        'amount' => '55000.00',
        'reason' => 'Pesanan dibatalkan',
        'status' => PaymentRefund::STATUS_REQUESTED,
        'resolution_mode' => null,
        'refund_key' => $refundKey,
        'provider_refund_id' => null,
        'idempotency_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', Str::uuid()->toString()),
        'requested_by_user_id' => $intent->created_by_user_id,
        'approved_by_user_id' => null,
        'sync_attempts' => 0,
    ], $overrides));
}

/**
 * @return array<string, mixed>
 */
function webhookSecurityPayload(
    string $merchantOrderId,
    string $eventId = 'evt-1',
    string $eventType = PaymentEvent::TYPE_PAYMENT_CAPTURED,
    string $grossAmount = '55000.00',
): array {
    return [
        'event_id' => $eventId,
        'event_type' => $eventType,
        'order_id' => $merchantOrderId,
        'transaction_id' => 'SBX-EXT-'.$eventId,
        'gross_amount' => $grossAmount,
        'status' => 'settlement',
    ];
}

function postPaymentWebhook(
    $test,
    string $uri,
    string|array $payload,
    ?string $secret = 'sandbox-primary-secret',
): TestResponse {
    $raw = is_string($payload)
        ? $payload
        : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ];

    if ($secret !== null) {
        $server['HTTP_X_SANDBOX_SIGNATURE'] = hash_hmac('sha256', $raw, $secret);
    }

    return $test->call('POST', $uri, [], [], [], $server, $raw);
}

beforeEach(function () {
    config()->set('payments.providers.sandbox.default_webhook_profile', 'sandbox_default');
    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-primary-secret',
    ]);
    config()->set('payments.profiles.sandbox_secondary', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key-2',
        'client_key' => 'sandbox-client-key-2',
        'webhook_secret' => 'sandbox-secondary-secret',
    ]);
    config()->set('payments.profiles.midtrans_default', [
        'provider' => 'midtrans',
        'server_key' => null,
        'client_key' => null,
    ]);

    foreach ([
        'webhook:sandbox|default|127.0.0.1',
        'webhook:sandbox|sandbox_default|127.0.0.1',
        'webhook:sandbox|sandbox_secondary|127.0.0.1',
        'webhook:sandbox|does_not_exist|127.0.0.1',
        'webhook:sandbox|midtrans_default|127.0.0.1',
        'webhook:unknown|default|127.0.0.1',
    ] as $key) {
        RateLimiter::clear($key);
    }
});

describe('payment webhook intake security', function () {

    it('rejects broken JSON before anything is stored', function () {
        $response = postPaymentWebhook(
            $this,
            '/api/v1/webhooks/payments/sandbox/sandbox_default',
            '{"event_id":',
        );

        $response->assertStatus(400)
            ->assertJsonPath('message', 'Invalid webhook payload.');

        expect(PaymentEvent::query()->count())->toBe(0);
    });

    it('returns the same generic 401 for missing or invalid signatures', function () {
        $intent = webhookSecurityCreateIntent();
        $known = webhookSecurityPayload($intent->merchant_order_id);
        $unknown = webhookSecurityPayload('SR-UNKNOWN-ORDER');

        foreach ([
            [$known, null],
            [$unknown, null],
            [$known, 'totally-wrong-secret'],
        ] as [$payload, $secret]) {
            postPaymentWebhook(
                $this,
                '/api/v1/webhooks/payments/sandbox/sandbox_default',
                $payload,
                $secret,
            )
                ->assertStatus(401)
                ->assertJsonPath('message', 'Invalid webhook signature.');
        }

        expect(PaymentEvent::query()->count())->toBe(0)
            ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING);
    });

    it('rejects unregistered profiles, provider mismatches and unknown providers with 401', function () {
        $payload = webhookSecurityPayload('SR-NO-INTENT');

        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox/does_not_exist', $payload)
            ->assertStatus(401)
            ->assertJsonPath('message', 'Invalid webhook signature.');

        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox/midtrans_default', $payload)
            ->assertStatus(401);

        postPaymentWebhook($this, '/api/v1/webhooks/payments/unknown', $payload)
            ->assertStatus(401);

        expect(PaymentEvent::query()->count())->toBe(0);
    });

    it('verifies the URL profile exclusively and rejects cross-profile intents with 403', function () {
        $intent = webhookSecurityCreateIntent(['credential_profile_key' => 'sandbox_secondary']);
        $payload = webhookSecurityPayload(
            $intent->merchant_order_id,
            eventType: PaymentEvent::TYPE_PAYMENT_PENDING,
            grossAmount: '',
        );

        // Correct profile + secret for its own account.
        postPaymentWebhook(
            $this,
            '/api/v1/webhooks/payments/sandbox/sandbox_secondary',
            $payload,
            'sandbox-secondary-secret',
        )->assertOk()->assertJsonPath('received', true);

        // Another profile secret fails signature verification for the URL profile.
        postPaymentWebhook(
            $this,
            '/api/v1/webhooks/payments/sandbox/sandbox_secondary',
            $payload,
            'sandbox-primary-secret',
        )->assertStatus(401);

        // Valid signature for default profile but the order belongs elsewhere.
        postPaymentWebhook(
            $this,
            '/api/v1/webhooks/payments/sandbox/sandbox_default',
            $payload,
            'sandbox-primary-secret',
        )
            ->assertStatus(403)
            ->assertJsonPath('message', 'Webhook profile mismatch.');

        expect(PaymentEvent::query()->count())->toBe(1)
            ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING);
    });

    it('auto-resolves the implicit profile from the intent or refund lookup', function () {
        $intent = webhookSecurityCreateIntent([
            'credential_profile_key' => 'sandbox_secondary',
            'status' => PaymentIntent::STATUS_SETTLED,
            'captured_amount' => '55000.00',
            'captured_at' => now(),
            'settled_at' => now(),
        ]);
        $payload = webhookSecurityPayload(
            $intent->merchant_order_id,
            eventType: PaymentEvent::TYPE_PAYMENT_PENDING,
            grossAmount: '',
        );

        // Without URL profile, order lookup selects the secondary secret.
        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox', $payload, 'sandbox-secondary-secret')
            ->assertOk();
        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox', $payload, 'sandbox-primary-secret')
            ->assertStatus(401);

        // Refund-only events resolve through refund_key/provider_refund_id.
        $refund = webhookSecurityCreateRefund($intent, 'rf-resolve-profile');
        $refundPayload = [
            'event_id' => 'evt-refund-1',
            'event_type' => PaymentEvent::TYPE_REFUND_SUCCEEDED,
            'refund_key' => $refund->refund_key,
            'provider_refund_id' => 'PRF-1',
            'refund_amount' => '55000.00',
        ];

        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox', $refundPayload, 'sandbox-secondary-secret')
            ->assertOk();
        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox', $refundPayload, 'sandbox-primary-secret')
            ->assertStatus(401);

        expect(PaymentEvent::query()->count())->toBe(2);
    });

    it('falls back to the provider default webhook profile only when configured', function () {
        $payload = webhookSecurityPayload('SR-UNKNOWN-DEFAULT');

        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox', $payload)
            ->assertOk();

        config()->set('payments.providers.sandbox.default_webhook_profile', null);

        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox', $payload)
            ->assertStatus(401);

        expect(PaymentEvent::query()->count())->toBe(1);
    });

    it('requires a positive gross_amount only for captured events', function () {
        $intent = webhookSecurityCreateIntent();
        $base = webhookSecurityPayload($intent->merchant_order_id);
        $url = '/api/v1/webhooks/payments/sandbox/sandbox_default';

        foreach ([
            array_diff_key($base, ['gross_amount' => true]),
            [...$base, 'gross_amount' => null],
            [...$base, 'gross_amount' => ''],
            [...$base, 'gross_amount' => '0.00'],
            [...$base, 'gross_amount' => 'abc'],
        ] as $invalid) {
            postPaymentWebhook($this, $url, $invalid)->assertStatus(400);
        }

        // Non-capture lifecycle events do not require gross_amount.
        postPaymentWebhook($this, $url, [
            'event_id' => 'evt-pending-1',
            'event_type' => PaymentEvent::TYPE_PAYMENT_PENDING,
            'order_id' => $intent->merchant_order_id,
        ])->assertOk();

        // Unknown event types normalize to "unknown" and are accepted.
        postPaymentWebhook($this, $url, [
            'event_id' => 'evt-unknown-1',
            'event_type' => 'payment.brand_new_event',
            'order_id' => $intent->merchant_order_id,
        ])->assertOk();

        expect(PaymentEvent::query()->count())->toBe(2);
    });

    it('flags webhook refund events for manual refunds as needs_attention without mutating them', function () {
        $intent = webhookSecurityCreateIntent([
            'status' => PaymentIntent::STATUS_SETTLED,
            'captured_amount' => '55000.00',
            'captured_at' => now(),
            'settled_at' => now(),
        ]);

        $manualRequired = webhookSecurityCreateRefund($intent, 'rf-manual-required', [
            'status' => PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED,
            'resolution_mode' => null,
        ]);
        $manualSucceeded = webhookSecurityCreateRefund($intent, 'rf-manual-succeeded', [
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'resolution_mode' => PaymentRefund::RESOLUTION_MANUAL,
            'manual_reference' => 'MTR-WEBHOOK-1',
            'manual_settled_at' => now(),
            'manual_settled_by_user_id' => $intent->created_by_user_id,
            'succeeded_at' => now(),
        ]);

        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox/sandbox_default', [
            'event_id' => 'evt-refund-manual-required',
            'event_type' => PaymentEvent::TYPE_REFUND_SUCCEEDED,
            'refund_key' => 'rf-manual-required',
            'provider_refund_id' => 'PRF-MANUAL-1',
            'refund_amount' => '55000.00',
        ])->assertOk();

        $manualRequired->refresh();
        $requiredDispatch = PaymentEvent::query()
            ->where('payment_refund_id', $manualRequired->id)
            ->latest('id')
            ->firstOrFail()
            ->dispatch()
            ->firstOrFail();

        expect($manualRequired->status)->toBe(PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED)
            ->and($manualRequired->resolution_mode)->toBeNull()
            ->and($requiredDispatch->status)->toBe(PaymentEventDispatch::STATUS_NEEDS_ATTENTION)
            ->and($requiredDispatch->last_error_code)->toBe('manual_refund_required_conflict');

        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox/sandbox_default', [
            'event_id' => 'evt-refund-manual-succeeded',
            'event_type' => PaymentEvent::TYPE_REFUND_FAILED,
            'refund_key' => 'rf-manual-succeeded',
            'provider_refund_id' => 'PRF-MANUAL-2',
            'refund_amount' => '55000.00',
        ])->assertOk();

        $manualSucceeded->refresh();
        $succeededDispatch = PaymentEvent::query()
            ->where('payment_refund_id', $manualSucceeded->id)
            ->latest('id')
            ->firstOrFail()
            ->dispatch()
            ->firstOrFail();

        expect($manualSucceeded->status)->toBe(PaymentRefund::STATUS_SUCCEEDED)
            ->and($manualSucceeded->resolution_mode)->toBe(PaymentRefund::RESOLUTION_MANUAL)
            ->and($manualSucceeded->manual_reference)->toBe('MTR-WEBHOOK-1')
            ->and($succeededDispatch->status)->toBe(PaymentEventDispatch::STATUS_NEEDS_ATTENTION)
            ->and($succeededDispatch->last_error_code)->toBe('manual_refund_conflict');
    });

    it('records a second refund webhook for an API-driven succeeded refund as ignored without mutating it', function () {
        $intent = webhookSecurityCreateIntent([
            'status' => PaymentIntent::STATUS_SETTLED,
            'captured_amount' => '55000.00',
            'captured_at' => now(),
            'settled_at' => now(),
        ]);
        $succeededAt = now()->subMinute();
        $apiSucceeded = webhookSecurityCreateRefund($intent, 'rf-api-succeeded', [
            'status' => PaymentRefund::STATUS_SUCCEEDED,
            'resolution_mode' => PaymentRefund::RESOLUTION_API,
            'provider_refund_id' => 'PRF-API-1',
            'succeeded_at' => $succeededAt,
            'last_synced_at' => $succeededAt,
        ]);

        postPaymentWebhook($this, '/api/v1/webhooks/payments/sandbox/sandbox_default', [
            'event_id' => 'evt-refund-api-second',
            'event_type' => PaymentEvent::TYPE_REFUND_SUCCEEDED,
            'refund_key' => 'rf-api-succeeded',
            'provider_refund_id' => 'PRF-API-1',
            'refund_amount' => '55000.00',
        ])->assertOk();

        $apiSucceeded->refresh();
        $dispatch = PaymentEvent::query()
            ->where('payment_refund_id', $apiSucceeded->id)
            ->latest('id')
            ->firstOrFail()
            ->dispatch()
            ->firstOrFail();

        expect($apiSucceeded->status)->toBe(PaymentRefund::STATUS_SUCCEEDED)
            ->and($apiSucceeded->resolution_mode)->toBe(PaymentRefund::RESOLUTION_API)
            ->and($apiSucceeded->provider_refund_id)->toBe('PRF-API-1')
            ->and($apiSucceeded->succeeded_at?->toIso8601String())->toBe($succeededAt->toIso8601String())
            ->and($apiSucceeded->last_synced_at?->toIso8601String())->toBe($succeededAt->toIso8601String())
            ->and($dispatch->status)->toBe(PaymentEventDispatch::STATUS_IGNORED)
            ->and($dispatch->last_error_code)->toBe('refund_already_terminal');
    });

    it('serves the mirrored no-throttle api-test webhook route', function () {
        postPaymentWebhook(
            $this,
            '/api-test/v1/webhooks/payments/sandbox/sandbox_default',
            webhookSecurityPayload('SR-API-TEST'),
        )->assertOk()->assertJsonPath('received', true);

        expect(PaymentEvent::query()->count())->toBe(1);
    });
});
