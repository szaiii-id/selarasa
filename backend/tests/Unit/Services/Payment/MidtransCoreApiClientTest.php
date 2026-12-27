<?php

declare(strict_types=1);

use App\DTOs\Payment\CreateChargeRequest;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\Exceptions\PaymentWebhookException;
use App\Models\PaymentEvent;
use App\Services\Payment\GatewayClientRouter;
use App\Services\Payment\MidtransCoreApiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

function midtransFixture(string $file): array
{
    $path = base_path('tests/Fixtures/Midtrans/'.$file);
    $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException('Invalid fixture '.$file);
    }

    return $decoded;
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function midtransSign(array $payload, string $serverKey = 'SB-Mid-server-TESTKEY'): array
{
    $payload['signature_key'] = hash(
        'sha512',
        (string) ($payload['order_id'] ?? '')
        .(string) ($payload['status_code'] ?? '')
        .(string) ($payload['gross_amount'] ?? '')
        .$serverKey,
    );

    return $payload;
}

function midtransWebhookRequest(array $payload, string $serverKey = 'SB-Mid-server-TESTKEY'): Request
{
    $raw = json_encode(midtransSign($payload, $serverKey), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    return Request::create('/api/v1/webhooks/payments/midtrans', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $raw);
}

beforeEach(function () {
    config()->set('payments.providers.midtrans', [
        'default_webhook_profile' => 'midtrans_default',
        'base_url' => 'https://api.sandbox.midtrans.com',
        'is_production' => false,
    ]);
    config()->set('payments.profiles.midtrans_default', [
        'provider' => 'midtrans',
        'server_key' => 'SB-Mid-server-TESTKEY',
        'client_key' => 'SB-Mid-client-TESTKEY',
        'acquirer' => null,
        // Non-production fixture: legacy tests sign with the server key.
        'allow_server_key_signature_fallback' => true,
    ]);

    $this->client = new MidtransCoreApiClient;
    $this->orderId = 'SR-OUTLET-01-FIXTURE001';
});

describe('MidtransCoreApiClient capability flags', function () {

    it('keeps refund capability flags conservative until live Sandbox verification', function () {
        expect($this->client->supportsIdempotentRefundRetry('midtrans_default'))->toBeFalse()
            ->and($this->client->supportsPartialRefundApi('midtrans_default'))->toBeFalse()
            ->and($this->client->supportsPartialRefundApi('midtrans_default', 'gopay'))->toBeFalse()
            ->and($this->client->supportsPartialRefundApi('midtrans_default', 'shopeepay'))->toBeFalse()
            ->and($this->client->supportsPartialRefundApi('midtrans_default', 'airpay shopee'))->toBeFalse()
            ->and($this->client->supportsPartialRefundApi('midtrans_default', 'ovo'))->toBeFalse();
    });

    it('rejects unknown profiles', function () {
        expect(fn () => $this->client->supportsIdempotentRefundRetry('sandbox_default'))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('MidtransCoreApiClient charge', function () {

    it('keeps explicit bounded HTTP connect and total timeouts', function () {
        $reflection = new ReflectionClass(MidtransCoreApiClient::class);

        expect($reflection->getReflectionConstant('TIMEOUT_SECONDS')?->getValue())->toBe(15)
            ->and($reflection->getReflectionConstant('CONNECT_TIMEOUT_SECONDS')?->getValue())->toBe(5);
    });

    it('creates a QRIS charge with Core API payload and maps the response', function () {
        $fixture = midtransFixture('qris_charge_response.json');
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response($fixture, 200),
        ]);

        $result = $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: $this->orderId,
            amount: '55000.00',
            credentialProfileKey: 'midtrans_default',
            expirySeconds: 900,
        ));

        $expectedExpiry = (new DateTimeImmutable('2026-12-25 10:15:00', new DateTimeZone('Asia/Jakarta')))->getTimestamp();

        expect($result->externalPaymentId)->toBe('midtrans-tx-fixture-0001')
            ->and($result->qrString)->toStartWith('000201')
            ->and($result->qrImageUrl)->toBeNull()
            ->and($result->providerExpiresAt?->getTimestamp())->toBe($expectedExpiry)
            ->and($result->sanitizedRawResponse)->not->toHaveKey('qr_string')
            ->and($result->sanitizedRawResponse)->not->toHaveKey('signature_key')
            ->and($result->sanitizedRawResponse)->toHaveKey('order_id', $this->orderId);

        Http::assertSent(function (ClientRequest $request): bool {
            if ($request->url() !== 'https://api.sandbox.midtrans.com/v2/charge') {
                return false;
            }

            $payload = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);

            return $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('SB-Mid-server-TESTKEY:'))
                && ($payload['payment_type'] ?? null) === 'qris'
                && ($payload['transaction_details']['order_id'] ?? null) === $this->orderId
                && ($payload['transaction_details']['gross_amount'] ?? null) === 55000
                && ($payload['custom_expiry'] ?? null) === ['expiry_duration' => 900, 'unit' => 'second']
                && ! array_key_exists('qris', $payload);
        });
    });

    it('enforces Midtrans merchant order_id length and character limits', function () {
        $fixture = midtransFixture('qris_charge_response.json');
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response($fixture, 200),
        ]);

        $result = $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: str_repeat('A', 50),
            amount: '55000.00',
            credentialProfileKey: 'midtrans_default',
        ));

        expect($result->externalPaymentId)->toBe('midtrans-tx-fixture-0001');

        foreach ([str_repeat('A', 51), '', 'SR ORDER 1', 'SR/ORDER'] as $invalid) {
            expect(fn () => $this->client->createQrisCharge(new CreateChargeRequest(
                merchantOrderId: $invalid,
                amount: '55000.00',
                credentialProfileKey: 'midtrans_default',
            )))->toThrow(InvalidArgumentException::class);
        }

        Http::assertSentCount(1);
    });

    it('parses live expiry_time in UTC and still accepts legacy expire_time', function () {
        $fixture = midtransFixture('qris_charge_response.json');
        $fixture['expiry_time'] = '2026-12-25 10:15:00';

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response($fixture, 200),
        ]);

        $result = $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: $this->orderId,
            amount: '55000.00',
            credentialProfileKey: 'midtrans_default',
            expirySeconds: 900,
        ));

        $expectedExpiry = (new DateTimeImmutable('2026-12-25 10:15:00', new DateTimeZone('Asia/Jakarta')))->getTimestamp();

        expect($result->providerExpiresAt?->getTimestamp())->toBe($expectedExpiry)
            ->and($result->providerExpiresAt?->getTimezone()->getName())->toBe('UTC')
            ->and($result->sanitizedRawResponse)->toHaveKey('transaction_type', 'off-us')
            ->and($result->sanitizedRawResponse)->not->toHaveKey('qr_string');

        // Backward compatibility with the old fixture field name.
        unset($fixture['expiry_time']);
        $fixture['expire_time'] = '2026-12-25 10:15:00';
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response($fixture, 200),
        ]);

        $legacy = $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: $this->orderId,
            amount: '55000.00',
            credentialProfileKey: 'midtrans_default',
            expirySeconds: 900,
        ));

        expect($legacy->providerExpiresAt?->getTimestamp())->toBe($expectedExpiry);
    });

    it('sends qris.acquirer when configured and rejects unsupported acquirers', function () {
        $fixture = midtransFixture('qris_charge_response.json');
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response($fixture, 200),
        ]);

        config()->set('payments.profiles.midtrans_default.acquirer', 'airpay shopee');

        $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: $this->orderId,
            amount: '55000.00',
            credentialProfileKey: 'midtrans_default',
        ));

        Http::assertSent(fn (ClientRequest $request): bool => json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR)['qris'] === [
            'acquirer' => 'airpay shopee',
        ]);

        config()->set('payments.profiles.midtrans_default.acquirer', 'unknown-bank');

        expect(fn () => $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: $this->orderId,
            amount: '55000.00',
            credentialProfileKey: 'midtrans_default',
        )))->toThrow(InvalidArgumentException::class);
    });

    it('rejects fractional IDR amounts, missing server keys and provider errors', function () {
        expect(fn () => $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: $this->orderId,
            amount: '55000.50',
            credentialProfileKey: 'midtrans_default',
        )))->toThrow(InvalidArgumentException::class);

        config()->set('payments.profiles.midtrans_default.server_key', '');
        expect(fn () => $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: $this->orderId,
            amount: '55000.00',
            credentialProfileKey: 'midtrans_default',
        )))->toThrow(InvalidArgumentException::class);

        config()->set('payments.profiles.midtrans_default.server_key', 'SB-Mid-server-TESTKEY');
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/charge' => Http::response([
                'status_code' => '406',
                'status_message' => 'The request could not be completed due to a conflict',
            ], 200),
        ]);

        expect(fn () => $this->client->createQrisCharge(new CreateChargeRequest(
            merchantOrderId: $this->orderId,
            amount: '55000.00',
            credentialProfileKey: 'midtrans_default',
        )))->toThrow(RuntimeException::class, '406');
    });
});

describe('MidtransCoreApiClient status and cancel', function () {

    it('maps provider transaction statuses', function (string $transactionStatus, string $fraud, string $expected, ?string $captured, ?string $failure) {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/status' => Http::response([
                'status_code' => '200',
                'transaction_status' => $transactionStatus,
                'fraud_status' => $fraud,
                'transaction_id' => 'tx-status',
                'order_id' => $this->orderId,
                'gross_amount' => '55000.00',
                'signature_key' => 'drop-me',
            ], 200),
        ]);

        $result = $this->client->fetchStatus($this->orderId, 'midtrans_default');

        expect($result->status)->toBe($expected)
            ->and($result->capturedAmount)->toBe($captured)
            ->and($result->externalPaymentId)->toBe('tx-status')
            ->and($result->failureReason)->toBe($failure)
            ->and($result->sanitizedRawResponse)->not->toHaveKey('signature_key');
    })->with([
        'pending' => ['pending', 'accept', GatewayStatusResult::STATUS_PENDING, null, null],
        'settlement' => ['settlement', 'accept', GatewayStatusResult::STATUS_CAPTURED, '55000.00', null],
        'capture accept' => ['capture', 'accept', GatewayStatusResult::STATUS_CAPTURED, '55000.00', null],
        'capture deny' => ['capture', 'deny', GatewayStatusResult::STATUS_FAILED, null, 'midtrans_fraud_denied'],
        'expire' => ['expire', 'accept', GatewayStatusResult::STATUS_EXPIRED, null, null],
        'cancel' => ['cancel', 'accept', GatewayStatusResult::STATUS_CANCELLED, null, null],
        'deny' => ['deny', 'accept', GatewayStatusResult::STATUS_FAILED, null, 'midtrans_deny'],
        'partial refund' => ['partial_refund', 'accept', GatewayStatusResult::STATUS_CAPTURED, '55000.00', null],
    ]);

    it('maps 404 and connection failures to unknown without mutating state', function () {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/status' => Http::response([
                'status_code' => '404',
                'status_message' => 'The requested resource is not found',
            ], 404),
        ]);

        $missing = $this->client->fetchStatus($this->orderId, 'midtrans_default');
        expect($missing->status)->toBe(GatewayStatusResult::STATUS_UNKNOWN)
            ->and($missing->failureReason)->toBe('transaction_not_found');

        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $timeout = $this->client->fetchStatus($this->orderId, 'midtrans_default');
        expect($timeout->status)->toBe(GatewayStatusResult::STATUS_UNKNOWN)
            ->and($timeout->failureReason)->toBe('provider_timeout');
    });

    it('cancels a pending QRIS charge with an empty JSON body', function () {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/cancel' => Http::response([
                'status_code' => '200',
                'status_message' => 'Success, transaction is canceled',
                'transaction_id' => 'tx-cancel',
                'order_id' => $this->orderId,
                'transaction_status' => 'cancel',
                'gross_amount' => '55000.00',
            ], 200),
        ]);

        $result = $this->client->cancelCharge($this->orderId, 'midtrans_default');

        expect($result->status)->toBe(GatewayStatusResult::STATUS_CANCELLED);

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/cancel'
            && $request->method() === 'POST'
            && $request->body() === '{}');
    });

    it('fetches authoritative status when cancel is rejected with 412', function () {
        $settlement = midtransFixture('status_settlement_response.json');
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/cancel' => Http::response([
                'status_code' => '412',
                'status_message' => 'Merchant cannot modify the status of the transaction',
            ], 200),
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/status' => Http::response($settlement, 200),
        ]);

        $result = $this->client->cancelCharge($this->orderId, 'midtrans_default');

        expect($result->status)->toBe(GatewayStatusResult::STATUS_CAPTURED)
            ->and($result->capturedAmount)->toBe('55000.00');
    });

    it('does not cancel locally on cancel timeout', function () {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $result = $this->client->cancelCharge($this->orderId, 'midtrans_default');

        expect($result->status)->toBe(GatewayStatusResult::STATUS_UNKNOWN)
            ->and($result->failureReason)->toBe('provider_timeout');
    });
});

describe('MidtransCoreApiClient refunds', function () {

    it('approves a partial refund and sends refund_key, integer amount and reason', function () {
        $fixture = midtransFixture('refund_response_success.json');
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/refund' => Http::response($fixture, 200),
        ]);

        $result = $this->client->refund(new RefundRequest(
            merchantOrderId: $this->orderId,
            refundKey: 'rf-fixture-partial',
            amount: '12000.00',
            reason: 'Fixture partial refund',
            credentialProfileKey: 'midtrans_default',
            refundType: 'partial',
        ));

        expect($result->status)->toBe(RefundResult::STATUS_SUCCEEDED)
            ->and($result->providerRefundId)->toBe('00000000-0000-4000-8000-000000000001');

        Http::assertSent(function (ClientRequest $request): bool {
            $payload = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);

            return $request->url() === 'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/refund'
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('SB-Mid-server-TESTKEY:'))
                && $payload === [
                    'refund_key' => 'rf-fixture-partial',
                    'amount' => 12000,
                    'reason' => 'Fixture partial refund',
                ];
        });
    });

    it('maps definite errors to failed and ambiguous outcomes to processing', function () {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/refund' => Http::sequence()
                ->push(midtransFixture('refund_response_invalid_amount.json'), 200)
                ->push(midtransFixture('refund_response_duplicate_key.json'), 200)
                ->push(['message' => 'boom'], 503),
        ]);

        $failed = $this->client->refund(new RefundRequest($this->orderId, 'rf-1', '12000.00', 'reason', 'midtrans_default'));
        expect($failed->status)->toBe(RefundResult::STATUS_FAILED)
            ->and($failed->failureCode)->toBe('midtrans_414');

        $duplicate = $this->client->refund(new RefundRequest($this->orderId, 'rf-1', '12000.00', 'reason', 'midtrans_default'));
        expect($duplicate->status)->toBe(RefundResult::STATUS_PROCESSING)
            ->and($duplicate->failureCode)->toBe('midtrans_406');

        $serverError = $this->client->refund(new RefundRequest($this->orderId, 'rf-1', '12000.00', 'reason', 'midtrans_default'));
        expect($serverError->status)->toBe(RefundResult::STATUS_PROCESSING)
            ->and($serverError->failureCode)->toBe('http_503');
    });

    it('maps a refund connection timeout to processing', function () {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));
        $timeout = $this->client->refund(new RefundRequest($this->orderId, 'rf-1', '12000.00', 'reason', 'midtrans_default'));

        expect($timeout->status)->toBe(RefundResult::STATUS_PROCESSING)
            ->and($timeout->failureCode)->toBe('provider_timeout');
    });

    it('fetches refund status before allowing any retry decision', function () {
        $fixture = midtransFixture('webhook_refund_partial.json');
        $unconfirmed = $fixture;
        unset($unconfirmed['refunds'][0]['bank_confirmed_at']);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/status' => Http::sequence()
                ->push($fixture, 200)
                ->push($unconfirmed, 200)
                ->push($unconfirmed, 200),
        ]);

        $confirmed = $this->client->fetchRefundStatus($this->orderId, 'rf-fixture-partial', null, 'midtrans_default');
        expect($confirmed->status)->toBe(RefundResult::STATUS_SUCCEEDED)
            ->and($confirmed->providerRefundId)->toBe('00000000-0000-4000-8000-000000000001');

        $processing = $this->client->fetchRefundStatus($this->orderId, 'rf-fixture-partial', null, 'midtrans_default');
        expect($processing->status)->toBe(RefundResult::STATUS_PROCESSING)
            ->and($processing->failureCode)->toBe('awaiting_bank_confirmation');

        $missing = $this->client->fetchRefundStatus($this->orderId, 'rf-unknown', null, 'midtrans_default');
        expect($missing->status)->toBe(RefundResult::STATUS_NOT_FOUND);
    });

    it('maps refund status 404 to not_found and timeout to processing', function () {
        Http::fake([
            'https://api.sandbox.midtrans.com/v2/'.$this->orderId.'/status' => Http::response([
                'status_code' => '404',
            ], 404),
        ]);
        $notFoundTx = $this->client->fetchRefundStatus($this->orderId, 'rf-fixture-partial', null, 'midtrans_default');
        expect($notFoundTx->status)->toBe(RefundResult::STATUS_NOT_FOUND);
    });

    it('maps a refund status connection timeout to processing', function () {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));
        $timeout = $this->client->fetchRefundStatus($this->orderId, 'rf-fixture-partial', null, 'midtrans_default');
        expect($timeout->status)->toBe(RefundResult::STATUS_PROCESSING)
            ->and($timeout->failureCode)->toBe('provider_timeout');
    });
});

describe('MidtransCoreApiClient webhooks', function () {

    it('verifies SHA512 signature and parses a settlement notification with sanitization', function () {
        $payload = midtransFixture('webhook_payment_settlement.json');
        $result = $this->client->verifyAndParseWebhook(midtransWebhookRequest($payload), 'midtrans_default');

        expect($result->providerEventId)->toBe('midtrans:midtrans-tx-fixture-0001:settlement:accept')
            ->and($result->eventType)->toBe(PaymentEvent::TYPE_PAYMENT_CAPTURED)
            ->and($result->merchantOrderId)->toBe($this->orderId)
            ->and($result->externalPaymentId)->toBe('midtrans-tx-fixture-0001')
            ->and($result->grossAmount)->toBe('55000.00')
            ->and($result->refundKey)->toBeNull()
            ->and($result->providerRefundId)->toBeNull()
            ->and($result->sanitizedPayload)->not->toHaveKey('signature_key')
            ->and($result->sanitizedPayload)->not->toHaveKey('qr_string')
            ->and($result->sanitizedPayload)->toHaveKey('order_id', $this->orderId);
    });

    it('requires explicit opt-in for server key webhook fallback during rotation', function () {
        Log::spy();
        config()->set('payments.profiles.midtrans_default', [
            'provider' => 'midtrans',
            'server_key' => 'SB-Mid-server-ROTATION-OLD',
            'client_key' => 'SB-Mid-client-TESTKEY',
            'signature_secret_key' => 'SIG-SECRET-LIVE-TEST',
            'allow_server_key_signature_fallback' => false,
            'acquirer' => null,
        ]);

        $payload = [
            'transaction_time' => '2026-12-25 10:00:00',
            'transaction_status' => 'settlement',
            'transaction_id' => 'tx-sig-secret',
            'status_message' => 'midtrans payment notification',
            'status_code' => '200',
            'payment_type' => 'qris',
            'order_id' => $this->orderId,
            'merchant_id' => 'G000000000',
            'gross_amount' => '55000.00',
            'fraud_status' => 'accept',
            'currency' => 'IDR',
        ];
        $payload['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'SIG-SECRET-LIVE-TEST',
        );

        $rawRequest = static fn (array $body): Request => Request::create(
            '/api/v1/webhooks/payments/midtrans',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );

        $result = $this->client->verifyAndParseWebhook($rawRequest($payload), 'midtrans_default');

        expect($result->eventType)->toBe(PaymentEvent::TYPE_PAYMENT_CAPTURED)
            ->and($result->providerEventId)->toBe('midtrans:tx-sig-secret:settlement:accept');

        // Steady state (flag false): a server-key signature must be rejected.
        $oldSigned = $payload;
        $oldSigned['signature_key'] = hash(
            'sha512',
            $payload['order_id'].$payload['status_code'].$payload['gross_amount'].'SB-Mid-server-ROTATION-OLD',
        );

        expect(fn () => $this->client->verifyAndParseWebhook($rawRequest($oldSigned), 'midtrans_default'))
            ->toThrow(PaymentWebhookException::class);
        Log::shouldNotHaveReceived('warning');

        // Explicit rotation opt-in accepts the previous server key and warns.
        config()->set('payments.profiles.midtrans_default.allow_server_key_signature_fallback', true);
        $rotated = $this->client->verifyAndParseWebhook($rawRequest($oldSigned), 'midtrans_default');

        expect($rotated->eventType)->toBe(PaymentEvent::TYPE_PAYMENT_CAPTURED);
        Log::shouldHaveReceived('warning')->once();

        $bad = $payload;
        $bad['signature_key'] = hash('sha512', 'not-a-real-signature');

        expect(fn () => $this->client->verifyAndParseWebhook($rawRequest($bad), 'midtrans_default'))
            ->toThrow(PaymentWebhookException::class);
    });

    it('maps transaction statuses and fraud statuses to canonical event types', function (array $fields, string $eventType) {
        $payload = array_merge([
            'order_id' => $this->orderId,
            'status_code' => '200',
            'gross_amount' => '55000.00',
            'transaction_id' => 'tx-map-1',
            'payment_type' => 'qris',
        ], $fields);

        $result = $this->client->verifyAndParseWebhook(midtransWebhookRequest($payload), 'midtrans_default');

        expect($result->eventType)->toBe($eventType);
    })->with([
        'pending' => [['transaction_status' => 'pending'], PaymentEvent::TYPE_PAYMENT_PENDING],
        'capture accept' => [['transaction_status' => 'capture', 'fraud_status' => 'accept'], PaymentEvent::TYPE_PAYMENT_CAPTURED],
        'capture deny' => [['transaction_status' => 'capture', 'fraud_status' => 'deny'], PaymentEvent::TYPE_PAYMENT_FAILED],
        'capture review' => [['transaction_status' => 'capture', 'fraud_status' => 'challenge'], PaymentEvent::TYPE_PAYMENT_CAPTURE_REVIEW],
        'expire' => [['transaction_status' => 'expire'], PaymentEvent::TYPE_PAYMENT_EXPIRED],
        'cancel' => [['transaction_status' => 'cancel'], PaymentEvent::TYPE_PAYMENT_CANCELLED],
        'deny' => [['transaction_status' => 'deny'], PaymentEvent::TYPE_PAYMENT_FAILED],
        'chargeback' => [['transaction_status' => 'chargeback'], PaymentEvent::TYPE_PAYMENT_CHARGEBACK],
        'authorize' => [['transaction_status' => 'authorize'], PaymentEvent::TYPE_PAYMENT_PENDING],
    ]);

    it('rejects invalid signatures, malformed JSON and invalid gross amounts', function () {
        $payload = midtransFixture('webhook_payment_settlement.json');

        $bad = $payload;
        $bad['signature_key'] = str_repeat('0', 128);
        $rawBad = json_encode($bad, JSON_THROW_ON_ERROR);
        $badRequest = Request::create('/api/v1/webhooks/payments/midtrans', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $rawBad);

        try {
            $this->client->verifyAndParseWebhook($badRequest, 'midtrans_default');
            $this->fail('Expected invalid signature.');
        } catch (PaymentWebhookException $exception) {
            expect($exception->statusCode())->toBe(401);
        }

        $missingSignature = $payload;
        unset($missingSignature['signature_key']);
        $missingRequest = Request::create('/api/v1/webhooks/payments/midtrans', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($missingSignature, JSON_THROW_ON_ERROR));

        expect(fn () => $this->client->verifyAndParseWebhook($missingRequest, 'midtrans_default'))
            ->toThrow(PaymentWebhookException::class);

        $broken = Request::create('/api/v1/webhooks/payments/midtrans', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], '{"order_id":');

        try {
            $this->client->verifyAndParseWebhook($broken, 'midtrans_default');
            $this->fail('Expected invalid payload.');
        } catch (PaymentWebhookException $exception) {
            expect($exception->statusCode())->toBe(400);
        }

        $badAmount = midtransWebhookRequest([
            'order_id' => $this->orderId,
            'status_code' => '200',
            'gross_amount' => 'abc',
            'transaction_id' => 'tx-bad',
            'transaction_status' => 'settlement',
        ]);

        try {
            $this->client->verifyAndParseWebhook($badAmount, 'midtrans_default');
            $this->fail('Expected invalid payload.');
        } catch (PaymentWebhookException $exception) {
            expect($exception->statusCode())->toBe(400);
        }
    });

    it('derives deterministic providerEventId fallbacks from docs formulas', function () {
        $paymentFallback = $this->client->verifyAndParseWebhook(midtransWebhookRequest([
            'order_id' => 'ORDER-FALLBACK',
            'status_code' => '200',
            'gross_amount' => '10000.00',
            'transaction_status' => 'settlement',
        ]), 'midtrans_default');

        expect($paymentFallback->providerEventId)->toBe('midtrans:order:ORDER-FALLBACK:200:settlement:10000.00');

        $refundKeyOnly = $this->client->verifyAndParseWebhook(midtransWebhookRequest([
            'order_id' => 'ORDER-R',
            'status_code' => '200',
            'gross_amount' => '10000.00',
            'transaction_status' => 'partial_refund',
            'transaction_id' => 'tx-refund-key',
            'refunds' => [[
                'refund_key' => 'rf-key-only',
                'refund_amount' => '2000.00',
                'refund_method' => 'online',
            ]],
        ]), 'midtrans_default');

        expect($refundKeyOnly->providerEventId)->toBe('midtrans:refund:key:rf-key-only:partial_refund:none')
            ->and($refundKeyOnly->refundKey)->toBe('rf-key-only')
            ->and($refundKeyOnly->providerRefundId)->toBeNull();

        $refundTxFallback = $this->client->verifyAndParseWebhook(midtransWebhookRequest([
            'order_id' => 'ORDER-R2',
            'status_code' => '200',
            'gross_amount' => '10000.00',
            'transaction_status' => 'refund',
            'transaction_id' => 'tx-refund-fallback',
            'refund_amount' => '2000.00',
            'refund_time' => '2026-12-25 11:00:00',
        ]), 'midtrans_default');

        expect($refundTxFallback->providerEventId)->toBe('midtrans:refund:tx:tx-refund-fallback:2000.00:2026-12-25 11:00:00:refund');
    });

    it('parses refund notifications with refunds[] and bank confirmation', function () {
        $payload = midtransFixture('webhook_refund_partial.json');
        $result = $this->client->verifyAndParseWebhook(midtransWebhookRequest($payload), 'midtrans_default');

        expect($result->eventType)->toBe(PaymentEvent::TYPE_REFUND_SUCCEEDED)
            ->and($result->merchantOrderId)->toBe($this->orderId)
            ->and($result->externalPaymentId)->toBe('midtrans-tx-fixture-0001')
            ->and($result->refundKey)->toBe('rf-fixture-partial')
            ->and($result->providerRefundId)->toBe('00000000-0000-4000-8000-000000000001')
            ->and($result->grossAmount)->toBe('55000.00')
            ->and($result->providerEventId)->toBe('midtrans:refund:00000000-0000-4000-8000-000000000001:partial_refund:2026-12-25 10:35:00')
            ->and($result->sanitizedPayload)->not->toHaveKey('signature_key');
    });

    it('maps live refund notifications without and with bank_confirmed_at to distinct event ids', function () {
        $first = midtransFixture('webhook_refund_partial.json');
        unset($first['refunds'][0]['refund_method'], $first['refunds'][0]['bank_confirmed_at']);

        $without = $this->client->verifyAndParseWebhook(
            midtransWebhookRequest($first),
            'midtrans_default',
        );
        $with = $this->client->verifyAndParseWebhook(
            midtransWebhookRequest(midtransFixture('webhook_refund_partial.json')),
            'midtrans_default',
        );

        expect($without->eventType)->toBe(PaymentEvent::TYPE_REFUND_SUCCEEDED)
            ->and($without->providerRefundId)->toBe('00000000-0000-4000-8000-000000000001')
            ->and($without->providerEventId)->toBe('midtrans:refund:00000000-0000-4000-8000-000000000001:partial_refund:none')
            ->and($with->eventType)->toBe(PaymentEvent::TYPE_REFUND_SUCCEEDED)
            ->and($with->providerEventId)->toBe('midtrans:refund:00000000-0000-4000-8000-000000000001:partial_refund:2026-12-25 10:35:00')
            ->and($with->providerEventId)->not->toBe($without->providerEventId);
    });

    it('parses live pending, cancel, expire and full-refund notification fixtures', function () {
        $pending = $this->client->verifyAndParseWebhook(
            midtransWebhookRequest(midtransFixture('webhook_payment_pending.json')),
            'midtrans_default',
        );
        $cancel = $this->client->verifyAndParseWebhook(
            midtransWebhookRequest(midtransFixture('webhook_payment_cancel.json')),
            'midtrans_default',
        );
        $expire = $this->client->verifyAndParseWebhook(
            midtransWebhookRequest(midtransFixture('webhook_payment_expire.json')),
            'midtrans_default',
        );
        $fullRefund = $this->client->verifyAndParseWebhook(
            midtransWebhookRequest(midtransFixture('webhook_refund_full.json')),
            'midtrans_default',
        );

        expect($pending->eventType)->toBe(PaymentEvent::TYPE_PAYMENT_PENDING)
            ->and($pending->providerEventId)->toBe('midtrans:midtrans-tx-fixture-0002:pending:accept')
            ->and($cancel->eventType)->toBe(PaymentEvent::TYPE_PAYMENT_CANCELLED)
            ->and($cancel->providerEventId)->toBe('midtrans:midtrans-tx-fixture-0003:cancel:accept')
            ->and($expire->eventType)->toBe(PaymentEvent::TYPE_PAYMENT_EXPIRED)
            ->and($expire->providerEventId)->toBe('midtrans:midtrans-tx-fixture-0004:expire:accept')
            ->and($fullRefund->eventType)->toBe(PaymentEvent::TYPE_REFUND_SUCCEEDED)
            ->and($fullRefund->providerRefundId)->toBe('00000000-0000-4000-8000-000000000002')
            ->and($fullRefund->providerEventId)->toBe('midtrans:refund:00000000-0000-4000-8000-000000000002:refund:2026-12-25 10:40:00')
            ->and($fullRefund->sanitizedPayload)->toHaveKey('refunds');
    });

    it('routes calls through GatewayClientRouter by credential profile provider', function () {
        $router = new GatewayClientRouter(['midtrans' => $this->client]);

        expect($router->supportsIdempotentRefundRetry('midtrans_default'))->toBeFalse();

        $payload = midtransFixture('webhook_payment_settlement.json');
        expect($router->verifyAndParseWebhook(midtransWebhookRequest($payload), 'midtrans_default')->eventType)
            ->toBe(PaymentEvent::TYPE_PAYMENT_CAPTURED);

        expect(fn () => $router->fetchStatus('x', 'missing_profile'))
            ->toThrow(InvalidArgumentException::class);

        try {
            $router->verifyAndParseWebhook(midtransWebhookRequest($payload), 'missing_profile');
            $this->fail('Expected generic webhook rejection.');
        } catch (PaymentWebhookException $exception) {
            expect($exception->statusCode())->toBe(401);
        }
    });
});
