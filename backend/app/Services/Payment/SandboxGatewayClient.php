<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\GatewayClientInterface;
use App\DTOs\Payment\ChargeResult;
use App\DTOs\Payment\CreateChargeRequest;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\DTOs\Payment\WebhookVerificationResult;
use App\Exceptions\PaymentWebhookException;
use App\Models\OrderPayment;
use App\Models\PaymentEvent;
use App\Support\BcMath;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * Offline deterministic gateway used by CI, local dev, and E2E
 * (PRD-SR-PAY-003 §5.1). Forbidden outside local/testing/staging.
 */
final class SandboxGatewayClient implements GatewayClientInterface
{
    private const PROVIDER = 'sandbox';

    private const SIGNATURE_HEADER = 'X-Sandbox-Signature';

    private const MAX_JSON_DEPTH = 8;

    public function __construct()
    {
        if (! app()->environment(['local', 'testing', 'staging'])) {
            throw new RuntimeException('SandboxGatewayClient is only available in local, testing, and staging environments.');
        }
    }

    public function supportsIdempotentRefundRetry(string $credentialProfileKey): bool
    {
        $this->requireProfile($credentialProfileKey);

        return false;
    }

    public function supportsPartialRefundApi(string $credentialProfileKey, ?string $acquirer = null): bool
    {
        $this->requireProfile($credentialProfileKey);

        return false;
    }

    public function createQrisCharge(CreateChargeRequest $request): ChargeResult
    {
        $this->requireProfile($request->credentialProfileKey);

        if ($request->paymentMethod !== OrderPayment::METHOD_QRIS) {
            throw new InvalidArgumentException('SandboxGatewayClient only supports QRIS charges.');
        }

        $digest = hash('sha256', implode('|', [
            'sandbox-charge',
            $request->credentialProfileKey,
            $request->merchantOrderId,
            $request->amount,
            (string) ($request->expirySeconds ?? ''),
        ]));

        $externalPaymentId = 'SBX-'.strtoupper(substr($digest, 0, 24));
        $qrString = 'SANDBOX-QRIS|'.$externalPaymentId.'|'.$request->merchantOrderId.'|'.$request->amount;

        $providerExpiresAt = $request->expirySeconds !== null
            ? now()->addSeconds($request->expirySeconds)->toDateTimeImmutable()
            : null;

        $raw = $this->sanitizeArray([
            'status_code' => '201',
            'transaction_status' => GatewayStatusResult::STATUS_PENDING,
            'transaction_id' => $externalPaymentId,
            'order_id' => $request->merchantOrderId,
            'gross_amount' => $request->amount,
            'payment_type' => $request->paymentMethod,
            'qr_string' => $qrString,
            'acquirer' => $request->acquirer,
            'profile' => $request->credentialProfileKey,
        ]);

        return new ChargeResult(
            externalPaymentId: $externalPaymentId,
            qrString: $qrString,
            qrImageUrl: null,
            providerExpiresAt: $providerExpiresAt,
            sanitizedRawResponse: $raw,
        );
    }

    public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        $this->requireProfile($credentialProfileKey);

        return new GatewayStatusResult(
            status: GatewayStatusResult::STATUS_PENDING,
            capturedAmount: null,
            externalPaymentId: null,
            sanitizedRawResponse: [
                'provider' => self::PROVIDER,
                'transaction_status' => GatewayStatusResult::STATUS_PENDING,
                'order_id' => $merchantOrderId,
            ],
        );
    }

    public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        $this->requireProfile($credentialProfileKey);

        return new GatewayStatusResult(
            status: GatewayStatusResult::STATUS_CANCELLED,
            capturedAmount: null,
            externalPaymentId: null,
            sanitizedRawResponse: [
                'provider' => self::PROVIDER,
                'transaction_status' => GatewayStatusResult::STATUS_CANCELLED,
                'order_id' => $merchantOrderId,
            ],
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $this->requireProfile($request->credentialProfileKey);

        $digest = hash('sha256', implode('|', [
            'sandbox-refund',
            $request->credentialProfileKey,
            $request->merchantOrderId,
            $request->refundKey,
            $request->amount,
        ]));

        $providerRefundId = 'SBXRF-'.strtoupper(substr($digest, 0, 24));

        return new RefundResult(
            status: RefundResult::STATUS_SUCCEEDED,
            providerRefundId: $providerRefundId,
            sanitizedRawResponse: $this->sanitizeArray([
                'provider' => self::PROVIDER,
                'refund_status' => 'succeeded',
                'provider_refund_id' => $providerRefundId,
                'refund_key' => $request->refundKey,
                'order_id' => $request->merchantOrderId,
                'refund_amount' => $request->amount,
            ]),
        );
    }

    public function fetchRefundStatus(
        string $merchantOrderId,
        string $refundKey,
        ?string $providerRefundId,
        string $credentialProfileKey,
    ): RefundResult {
        $this->requireProfile($credentialProfileKey);

        if ($providerRefundId === null || $providerRefundId === '') {
            return new RefundResult(
                status: RefundResult::STATUS_NOT_FOUND,
                sanitizedRawResponse: [
                    'provider' => self::PROVIDER,
                    'refund_status' => RefundResult::STATUS_NOT_FOUND,
                    'refund_key' => $refundKey,
                    'order_id' => $merchantOrderId,
                ],
            );
        }

        return new RefundResult(
            status: RefundResult::STATUS_SUCCEEDED,
            providerRefundId: $providerRefundId,
            sanitizedRawResponse: $this->sanitizeArray([
                'provider' => self::PROVIDER,
                'refund_status' => 'succeeded',
                'provider_refund_id' => $providerRefundId,
                'refund_key' => $refundKey,
                'order_id' => $merchantOrderId,
            ]),
        );
    }

    public function verifyAndParseWebhook(Request $request, string $credentialProfileKey): WebhookVerificationResult
    {
        $profile = $this->findProfile($credentialProfileKey);

        if ($profile === null) {
            throw PaymentWebhookException::invalidSignature();
        }

        $secret = $profile['webhook_secret'] ?? null;

        if (! is_string($secret) || $secret === '') {
            throw PaymentWebhookException::invalidSignature();
        }

        $rawBody = $request->getContent();
        $signature = strtolower(trim((string) $request->header(self::SIGNATURE_HEADER, '')));

        if ($signature === '') {
            throw PaymentWebhookException::invalidSignature();
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);

        if (! hash_equals($expected, $signature)) {
            throw PaymentWebhookException::invalidSignature();
        }

        $decoded = json_decode($rawBody, true, self::MAX_JSON_DEPTH);

        if (json_last_error() !== JSON_ERROR_NONE
            || ! is_array($decoded)
            || (array_is_list($decoded) && $decoded !== [])) {
            throw PaymentWebhookException::invalidPayload();
        }

        $eventType = $this->stringValue($decoded, 'event_type');

        if ($eventType === null || ! in_array($eventType, PaymentEvent::EVENT_TYPES, true)) {
            $eventType = PaymentEvent::TYPE_UNKNOWN;
        }

        $eventId = $this->stringValue($decoded, 'event_id');

        if ($eventId !== null) {
            if (strlen($eventId) > 128) {
                throw PaymentWebhookException::invalidPayload();
            }

            $providerEventId = self::PROVIDER.':'.$eventId;
        } else {
            // Deterministic fallback for replays of the exact same payload.
            $providerEventId = self::PROVIDER.':'.hash('sha256', $rawBody);
        }

        return new WebhookVerificationResult(
            providerEventId: $providerEventId,
            eventType: $eventType,
            merchantOrderId: $this->stringValue($decoded, 'order_id') ?? $this->stringValue($decoded, 'merchant_order_id'),
            externalPaymentId: $this->stringValue($decoded, 'transaction_id') ?? $this->stringValue($decoded, 'external_payment_id'),
            refundKey: $this->stringValue($decoded, 'refund_key'),
            providerRefundId: $this->stringValue($decoded, 'provider_refund_id'),
            grossAmount: $this->moneyValue($decoded, 'gross_amount'),
            sanitizedPayload: $this->sanitizeArray($decoded),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findProfile(string $credentialProfileKey): ?array
    {
        $profiles = config('payments.profiles');

        if (! is_array($profiles)) {
            return null;
        }

        $profile = $profiles[$credentialProfileKey] ?? null;

        if (! is_array($profile) || ($profile['provider'] ?? null) !== self::PROVIDER) {
            return null;
        }

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireProfile(string $credentialProfileKey): array
    {
        return $this->findProfile($credentialProfileKey)
            ?? throw new InvalidArgumentException('Unknown or unsupported sandbox credential profile.');
    }

    /**
     * @param  array<string|int, mixed>  $payload
     */
    private function stringValue(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string|int, mixed>  $payload
     */
    private function moneyValue(array $payload, string $key): ?string
    {
        if (! array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
            return null;
        }

        $value = $payload[$key];

        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            throw PaymentWebhookException::invalidPayload();
        }

        $raw = is_string($value) ? trim($value) : (string) $value;

        if ($raw === '' || ! is_numeric($raw)) {
            throw PaymentWebhookException::invalidPayload();
        }

        $normalized = BcMath::round($raw, BcMath::MONEY_SCALE);

        if (bccomp($normalized, '0', BcMath::MONEY_SCALE) <= 0) {
            throw PaymentWebhookException::invalidPayload();
        }

        return $normalized;
    }

    /**
     * Strip secrets, signatures, tokens, QR strings, and cardholder data
     * before persisting any provider payload.
     *
     * @param  array<string|int, mixed>  $payload
     * @return array<string|int, mixed>
     */
    private function sanitizeArray(array $payload, int $depth = 0): array
    {
        if ($depth > self::MAX_JSON_DEPTH) {
            return [];
        }

        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                continue;
            }

            $clean[$key] = is_array($value)
                ? $this->sanitizeArray($value, $depth + 1)
                : $value;
        }

        return $clean;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = str_replace('-', '_', strtolower($key));

        return in_array($normalized, [
            'signature',
            'signature_key',
            'x_sandbox_signature',
            'token',
            'access_token',
            'qr_string',
            'server_key',
            'client_key',
            'webhook_secret',
            'secret',
            'pan',
            'cvv',
            'cvc',
            'card_number',
            'expiry',
            'expiry_month',
            'expiry_year',
        ], true)
            || str_contains($normalized, 'signature')
            || str_contains($normalized, 'secret');
    }
}
