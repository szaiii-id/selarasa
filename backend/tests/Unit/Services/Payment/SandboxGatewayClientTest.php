<?php

use App\Contracts\Payments\GatewayClientInterface;
use App\DTOs\Payment\CreateChargeRequest;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\Exceptions\PaymentWebhookException;
use App\Models\PaymentEvent;
use App\Models\PaymentRefund;
use App\Services\Payment\GatewayClientRouter;
use App\Services\Payment\SandboxGatewayClient;
use Illuminate\Http\Request;
use Tests\TestCase;

uses(TestCase::class);

function sandboxWebhookRequest(string|array $payload, ?string $secret = 'sandbox-webhook-secret'): Request
{
    $raw = is_string($payload)
        ? $payload
        : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    $request = Request::create('/api/v1/webhooks/payments/sandbox', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $raw);

    if ($secret !== null) {
        $request->headers->set('X-Sandbox-Signature', hash_hmac('sha256', $raw, $secret));
    }

    return $request;
}

beforeEach(function () {
    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-webhook-secret',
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

    $this->client = new SandboxGatewayClient;
});

describe('SandboxGatewayClient', function () {

    it('is registered behind the gateway router with midtrans in non-production', function () {
        $gateway = app(GatewayClientInterface::class);

        expect($gateway)->toBeInstanceOf(GatewayClientRouter::class)
            ->and($gateway->supportsIdempotentRefundRetry('sandbox_default'))->toBeFalse();
    });

    it('is hard-blocked outside local/testing/staging', function () {
        $original = (string) $this->app['env'];

        try {
            $this->app['env'] = 'production';

            expect(fn () => new SandboxGatewayClient)->toThrow(RuntimeException::class);
        } finally {
            $this->app['env'] = $original;
        }
    });

    it('keeps capability flags conservative and rejects unknown profiles', function () {
        expect($this->client->supportsIdempotentRefundRetry('sandbox_default'))->toBeFalse()
            ->and($this->client->supportsPartialRefundApi('sandbox_default'))->toBeFalse()
            ->and($this->client->supportsPartialRefundApi('sandbox_default', 'bni'))->toBeFalse();

        expect(fn () => $this->client->supportsIdempotentRefundRetry('missing_profile'))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->client->supportsPartialRefundApi('midtrans_default'))
            ->toThrow(InvalidArgumentException::class);
    });

    it('creates deterministic offline QRIS charges and strips QR from the raw response', function () {
        $request = new CreateChargeRequest(
            merchantOrderId: 'SR-01-ABC',
            amount: '55000.00',
            credentialProfileKey: 'sandbox_default',
            expirySeconds: 300,
        );

        $first = $this->client->createQrisCharge($request);
        $second = $this->client->createQrisCharge($request);

        expect($first->externalPaymentId)->toStartWith('SBX-')
            ->and($first->externalPaymentId)->toBe($second->externalPaymentId)
            ->and($first->qrString)->toBe($second->qrString)
            ->and($first->qrString)->toContain('SR-01-ABC', '55000.00')
            ->and($first->qrImageUrl)->toBeNull()
            ->and($first->providerExpiresAt)->not->toBeNull()
            ->and($first->sanitizedRawResponse)->toHaveKey('transaction_id', $first->externalPaymentId)
            ->and($first->sanitizedRawResponse)->not->toHaveKey('qr_string');

        expect(fn () => $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: 'SR-01-CASH',
            amount: '55000.00',
            credentialProfileKey: 'sandbox_default',
            paymentMethod: 'cash',
        )))->toThrow(InvalidArgumentException::class);
    });

    it('returns deterministic offline charge status, cancel and refund results', function () {
        $status = $this->client->fetchStatus('SR-01-ABC', 'sandbox_default');
        $cancelled = $this->client->cancelCharge('SR-01-ABC', 'sandbox_default');

        expect($status->status)->toBe(GatewayStatusResult::STATUS_PENDING)
            ->and($status->capturedAmount)->toBeNull()
            ->and($cancelled->status)->toBe(GatewayStatusResult::STATUS_CANCELLED);

        $request = new RefundRequest(
            merchantOrderId: 'SR-01-ABC',
            refundKey: 'rf-sandbox-1',
            amount: '25000.00',
            reason: 'Minuman tumpah',
            credentialProfileKey: 'sandbox_default',
            refundType: PaymentRefund::TYPE_PARTIAL,
        );

        $refund = $this->client->refund($request);
        $replay = $this->client->refund($request);

        expect($refund->status)->toBe(RefundResult::STATUS_SUCCEEDED)
            ->and($refund->providerRefundId)->toStartWith('SBXRF-')
            ->and($replay->providerRefundId)->toBe($refund->providerRefundId)
            ->and($refund->sanitizedRawResponse)->not->toHaveKey('qr_string');

        $fetched = $this->client->fetchRefundStatus(
            'SR-01-ABC',
            'rf-sandbox-1',
            $refund->providerRefundId,
            'sandbox_default',
        );
        $missing = $this->client->fetchRefundStatus('SR-01-ABC', 'rf-unknown', null, 'sandbox_default');

        expect($fetched->status)->toBe(RefundResult::STATUS_SUCCEEDED)
            ->and($fetched->providerRefundId)->toBe($refund->providerRefundId)
            ->and($missing->status)->toBe(RefundResult::STATUS_NOT_FOUND);
    });

    it('rejects missing, wrong, or unsupported-profile webhook signatures generically', function () {
        $payload = ['event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED, 'order_id' => 'SR-01-ABC'];

        foreach ([
            sandboxWebhookRequest($payload, secret: null),
            sandboxWebhookRequest($payload, secret: 'wrong-secret'),
        ] as $request) {
            try {
                $this->client->verifyAndParseWebhook($request, 'sandbox_default');
                $this->fail('Expected a webhook signature rejection.');
            } catch (PaymentWebhookException $exception) {
                expect($exception->statusCode())->toBe(401)
                    ->and($exception->getMessage())->toBe('Invalid webhook signature.');
            }
        }

        $request = sandboxWebhookRequest($payload);

        expect(fn () => $this->client->verifyAndParseWebhook($request, 'missing_profile'))
            ->toThrow(PaymentWebhookException::class);

        try {
            $this->client->verifyAndParseWebhook($request, 'midtrans_default');
            $this->fail('Expected a profile-provider mismatch rejection.');
        } catch (PaymentWebhookException $exception) {
            expect($exception->statusCode())->toBe(401);
        }
    });

    it('verifies raw-body signatures, normalises fields, and sanitizes the payload', function () {
        $payload = [
            'event_id' => 'evt-123',
            'event_type' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
            'order_id' => 'merchant-order-1',
            'transaction_id' => 'tx-abc',
            'gross_amount' => '55000',
            'refund_key' => 'rf-1',
            'provider_refund_id' => 'prf-1',
            'bank_confirmed_at' => '2026-12-25T08:00:00Z',
            'signature_key' => 'must-drop',
            'token' => 'must-drop',
            'qr_string' => 'must-drop',
            'card' => [
                'pan' => '4111111111111111',
                'cvv' => '123',
                'issuer' => 'BNI',
            ],
            'nested' => [
                'secret' => 'must-drop',
                'webhook-secret' => 'must-drop',
                'safe' => 'kept',
            ],
        ];

        $result = $this->client->verifyAndParseWebhook(
            sandboxWebhookRequest($payload),
            'sandbox_default',
        );

        expect($result->providerEventId)->toBe('sandbox:evt-123')
            ->and($result->eventType)->toBe(PaymentEvent::TYPE_PAYMENT_CAPTURED)
            ->and($result->merchantOrderId)->toBe('merchant-order-1')
            ->and($result->externalPaymentId)->toBe('tx-abc')
            ->and($result->refundKey)->toBe('rf-1')
            ->and($result->providerRefundId)->toBe('prf-1')
            ->and($result->grossAmount)->toBe('55000.00');

        $sanitized = $result->sanitizedPayload;

        expect($sanitized)->toHaveKey('order_id', 'merchant-order-1')
            ->and($sanitized)->toHaveKey('bank_confirmed_at', '2026-12-25T08:00:00Z')
            ->and($sanitized)->not->toHaveKey('signature_key')
            ->and($sanitized)->not->toHaveKey('token')
            ->and($sanitized)->not->toHaveKey('qr_string')
            ->and($sanitized['card'])->toBe(['issuer' => 'BNI'])
            ->and($sanitized['nested'])->toBe(['safe' => 'kept']);
    });

    it('derives a deterministic fallback event id and maps unknown event types', function () {
        $payload = [
            'order_id' => 'merchant-order-2',
            'event_type' => 'payment.something_new',
        ];

        $first = $this->client->verifyAndParseWebhook(sandboxWebhookRequest($payload), 'sandbox_default');
        $second = $this->client->verifyAndParseWebhook(sandboxWebhookRequest($payload), 'sandbox_default');
        $other = $this->client->verifyAndParseWebhook(
            sandboxWebhookRequest(['order_id' => 'merchant-order-3', 'event_type' => 'payment.something_new']),
            'sandbox_default',
        );

        expect($first->eventType)->toBe(PaymentEvent::TYPE_UNKNOWN)
            ->and($first->providerEventId)->toStartWith('sandbox:')
            ->and($second->providerEventId)->toBe($first->providerEventId)
            ->and($other->providerEventId)->not->toBe($first->providerEventId);
    });

    it('rejects malformed payloads and non-positive gross amounts with 400', function (string|array $payload) {
        try {
            $this->client->verifyAndParseWebhook(sandboxWebhookRequest($payload), 'sandbox_default');
            $this->fail('Expected an invalid webhook payload rejection.');
        } catch (PaymentWebhookException $exception) {
            expect($exception->statusCode())->toBe(400);
        }
    })->with([
        'broken json' => ['{"event_type":'],
        'json list' => [[1, 2, 3]],
        'non numeric gross' => [['event_type' => 'payment.captured', 'gross_amount' => 'abc']],
        'zero gross' => [['event_type' => 'payment.captured', 'gross_amount' => 0]],
        'negative gross' => [['event_type' => 'payment.captured', 'gross_amount' => '-100.00']],
    ]);
});
