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
use App\Support\PaymentPayloadSanitizer;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Midtrans Core API adapter — dynamic QRIS only (PRD-SR-PAY-003 §5 & §15).
 *
 * Contract verified against Midtrans Sandbox live (2026-12-25) and derived
 * from docs.midtrans.com:
 * - POST /v2/charge payment_type=qris, Basic auth (server key, empty password),
 *   custom_expiry unit can be second/minute/hour/day, order_id max 50 chars
 *   with only alnum ( . _ ~ - ) and gross_amount integer IDR. Charge responses
 *   carry `expiry_time` (Asia/Jakarta) plus `actions[]` v1/v2.
 * - GET /v2/{order_id|transaction_id}/status and POST .../cancel.
 * - POST /v2/{order_id}/refund; live evidence shows partial QRIS refunds work
 *   for GoPay and a duplicate `refund_key` returns 406 Duplicate refund ID.
 *   Retry and partial-refund capability flags remain false until approved.
 * - Webhook signature = SHA512(order_id + status_code + gross_amount +
 *   SignatureSecretKey) constant-time compared to signature_key. Payment
 *   notifications use transaction_status capture/settlement/pending/expire/
 *   cancel/deny; refund notifications use refund/partial_refund with refunds[].
 *
 * No Midtrans SDK; every HTTP call happens outside database transactions.
 */
final class MidtransCoreApiClient implements GatewayClientInterface
{
    private const PROVIDER = 'midtrans';

    private const JSON_DEPTH = 8;

    private const TIMEOUT_SECONDS = 15;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    public function __construct() {}

    public function supportsIdempotentRefundRetry(string $credentialProfileKey): bool
    {
        $this->profile($credentialProfileKey);

        // Conservative default per PRD §5.1: stay false until the live Sandbox
        // smoke test verifies refund_key retry behaviour (§15.4).
        return false;
    }

    public function supportsPartialRefundApi(string $credentialProfileKey, ?string $acquirer = null): bool
    {
        $this->profile($credentialProfileKey);

        // Conservative default per PRD §5.1: stay false until live Sandbox
        // verification of full vs partial QRIS refunds per acquirer (§15.4).
        return false;
    }

    public function createQrisCharge(CreateChargeRequest $request): ChargeResult
    {
        $profile = $this->profile($request->credentialProfileKey);

        if ($request->paymentMethod !== OrderPayment::METHOD_QRIS) {
            throw new InvalidArgumentException('MidtransCoreApiClient only supports QRIS charges.');
        }

        $merchantOrderId = $request->merchantOrderId;

        // Live Sandbox evidence: 50 chars accepted, 51 chars rejected HTTP 400.
        if ($merchantOrderId === ''
            || strlen($merchantOrderId) > 50
            || preg_match('/^[A-Za-z0-9._~-]+$/', $merchantOrderId) !== 1) {
            throw new InvalidArgumentException(
                'Midtrans merchant order_id must be 1-50 characters using only letters, digits, and - _ ~ .',
            );
        }

        $payload = [
            'payment_type' => 'qris',
            'transaction_details' => [
                'order_id' => $merchantOrderId,
                'gross_amount' => $this->integerAmount($request->amount),
            ],
        ];

        if ($request->expirySeconds !== null) {
            $payload['custom_expiry'] = [
                'expiry_duration' => $request->expirySeconds,
                'unit' => 'second',
            ];
        }

        $acquirer = $this->profileAcquirer($profile);

        if ($acquirer !== null) {
            $payload['qris'] = ['acquirer' => $acquirer];
        }

        $response = $this->post($request->credentialProfileKey, '/v2/charge', $payload);
        $data = $this->decodeResponse($response);
        $statusCode = $this->value($data, 'status_code') ?? (string) $response->status();

        if (! $response->successful()
            || ! in_array($statusCode, ['200', '201'], true)
            || $this->value($data, 'transaction_status') !== 'pending') {
            throw new RuntimeException("Midtrans QRIS charge failed (status {$statusCode}).");
        }

        $externalPaymentId = $this->value($data, 'transaction_id');
        $qrString = $this->value($data, 'qr_string');

        if ($externalPaymentId === null || $qrString === null) {
            throw new RuntimeException('Midtrans QRIS charge response is missing transaction_id or qr_string.');
        }

        $providerExpiresAt = null;
        $expireTime = $this->value($data, 'expiry_time') ?? $this->value($data, 'expire_time');

        if ($expireTime !== null) {
            $parsed = DateTimeImmutable::createFromFormat(
                'Y-m-d H:i:s',
                $expireTime,
                new DateTimeZone('Asia/Jakarta'),
            );

            if ($parsed instanceof DateTimeImmutable) {
                // Normalize to UTC so DB timestampTz stores the real instant
                // instead of dropping the Asia/Jakarta offset.
                $providerExpiresAt = $parsed->setTimezone(new DateTimeZone('UTC'));
            }
        }

        return new ChargeResult(
            externalPaymentId: $externalPaymentId,
            qrString: $qrString,
            qrImageUrl: null,
            providerExpiresAt: $providerExpiresAt,
            sanitizedRawResponse: PaymentPayloadSanitizer::sanitize($data),
        );
    }

    public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        try {
            $response = $this->get($credentialProfileKey, '/v2/'.rawurlencode($merchantOrderId).'/status');
        } catch (ConnectionException) {
            return new GatewayStatusResult(
                status: GatewayStatusResult::STATUS_UNKNOWN,
                sanitizedRawResponse: ['provider' => self::PROVIDER, 'error' => 'provider_timeout'],
                failureReason: 'provider_timeout',
            );
        }

        $data = is_array($response->json()) ? $response->json() : [];
        $statusCode = $this->value($data, 'status_code') ?? (string) $response->status();

        if (! $response->successful() || $statusCode !== '200') {
            return new GatewayStatusResult(
                status: GatewayStatusResult::STATUS_UNKNOWN,
                sanitizedRawResponse: PaymentPayloadSanitizer::sanitize($data),
                failureReason: $statusCode === '404' || $response->status() === 404
                    ? 'transaction_not_found'
                    : 'provider_status_error',
            );
        }

        return $this->statusFromPayload($data);
    }

    public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        try {
            $response = $this->postEmpty(
                $credentialProfileKey,
                '/v2/'.rawurlencode($merchantOrderId).'/cancel',
            );
        } catch (ConnectionException) {
            return new GatewayStatusResult(
                status: GatewayStatusResult::STATUS_UNKNOWN,
                sanitizedRawResponse: ['provider' => self::PROVIDER, 'error' => 'provider_timeout'],
                failureReason: 'provider_timeout',
            );
        }

        $data = is_array($response->json()) ? $response->json() : [];
        $statusCode = $this->value($data, 'status_code') ?? (string) $response->status();

        if ($response->successful() && $statusCode === '200') {
            return $this->statusFromPayload($data);
        }

        // 412: cannot modify — usually already captured/settled/expired.
        // Fetch the authoritative status instead of forcing a local cancel.
        if ($statusCode === '412') {
            return $this->fetchStatus($merchantOrderId, $credentialProfileKey);
        }

        if ($statusCode === '404' || $response->status() === 404) {
            return new GatewayStatusResult(
                status: GatewayStatusResult::STATUS_FAILED,
                sanitizedRawResponse: PaymentPayloadSanitizer::sanitize($data),
                failureReason: 'transaction_not_found',
            );
        }

        return new GatewayStatusResult(
            status: GatewayStatusResult::STATUS_UNKNOWN,
            sanitizedRawResponse: PaymentPayloadSanitizer::sanitize($data),
            failureReason: 'cancel_failed_'.$statusCode,
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $this->profile($request->credentialProfileKey);

        try {
            $response = $this->post(
                $request->credentialProfileKey,
                '/v2/'.rawurlencode($request->merchantOrderId).'/refund',
                [
                    'refund_key' => $request->refundKey,
                    'amount' => $this->integerAmount($request->amount),
                    'reason' => $request->reason,
                ],
            );
        } catch (ConnectionException) {
            return new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                failureCode: 'provider_timeout',
                failureMessage: 'Midtrans refund request timed out; status must be checked before any retry.',
                sanitizedRawResponse: ['provider' => self::PROVIDER, 'error' => 'provider_timeout'],
            );
        }

        $data = $response->json();

        if (! is_array($data)) {
            return new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                failureCode: 'invalid_response',
                failureMessage: 'Midtrans returned a non-JSON refund response.',
            );
        }

        $httpStatus = $response->status();
        $statusCode = $this->value($data, 'status_code') ?? (string) $httpStatus;
        $sanitized = PaymentPayloadSanitizer::sanitize($data);

        if ($httpStatus >= 500 || $httpStatus === 429) {
            return new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                failureCode: 'http_'.$httpStatus,
                failureMessage: 'Midtrans refund endpoint is temporarily unavailable.',
                sanitizedRawResponse: $sanitized,
            );
        }

        if ($response->successful()
            && $statusCode === '200'
            && in_array($this->value($data, 'transaction_status'), ['refund', 'partial_refund'], true)) {
            return new RefundResult(
                status: RefundResult::STATUS_SUCCEEDED,
                providerRefundId: $this->refundProviderId($data),
                sanitizedRawResponse: $sanitized,
            );
        }

        if ($statusCode === '406') {
            // Duplicate refund_key: the refund may already exist at Midtrans;
            // keep it in processing so fetchRefundStatus() resolves it safely.
            return new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                failureCode: 'midtrans_406',
                failureMessage: 'Midtrans reported a duplicate refund key; verify refund status first.',
                sanitizedRawResponse: $sanitized,
            );
        }

        if (in_array($statusCode, ['412', '414'], true) || $httpStatus >= 400) {
            return new RefundResult(
                status: RefundResult::STATUS_FAILED,
                failureCode: 'midtrans_'.$statusCode,
                failureMessage: $this->value($data, 'status_message') ?? 'Midtrans rejected the refund request.',
                sanitizedRawResponse: $sanitized,
            );
        }

        return new RefundResult(
            status: RefundResult::STATUS_PROCESSING,
            failureCode: 'unknown_refund_outcome',
            failureMessage: 'Midtrans returned an unknown refund outcome.',
            sanitizedRawResponse: $sanitized,
        );
    }

    public function fetchRefundStatus(
        string $merchantOrderId,
        string $refundKey,
        ?string $providerRefundId,
        string $credentialProfileKey,
    ): RefundResult {
        $this->profile($credentialProfileKey);

        try {
            $response = $this->get(
                $credentialProfileKey,
                '/v2/'.rawurlencode($merchantOrderId).'/status',
            );
        } catch (ConnectionException) {
            return new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                providerRefundId: $providerRefundId,
                failureCode: 'provider_timeout',
                failureMessage: 'Midtrans status lookup timed out.',
            );
        }

        $data = $response->json();
        $sanitized = is_array($data) ? PaymentPayloadSanitizer::sanitize($data) : [];
        $httpStatus = $response->status();
        $statusCode = is_array($data) ? ($this->value($data, 'status_code') ?? (string) $httpStatus) : (string) $httpStatus;

        if ($httpStatus === 404 || $statusCode === '404') {
            return new RefundResult(
                status: RefundResult::STATUS_NOT_FOUND,
                providerRefundId: $providerRefundId,
                sanitizedRawResponse: $sanitized,
            );
        }

        if (! is_array($data) || ! $response->successful() || $statusCode !== '200') {
            return new RefundResult(
                status: RefundResult::STATUS_PROCESSING,
                providerRefundId: $providerRefundId,
                failureCode: $httpStatus >= 500 || $httpStatus === 429 ? 'http_'.$httpStatus : 'status_lookup_failed',
                failureMessage: 'Midtrans refund status is not yet available.',
                sanitizedRawResponse: $sanitized,
            );
        }

        $refunds = is_array($data['refunds'] ?? null) ? $data['refunds'] : [];
        $matched = null;

        foreach ($refunds as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $entryKey = $this->value($entry, 'refund_key');
            $entryUuid = $this->value($entry, 'refund_chargeback_uuid');
            $entryId = $this->value($entry, 'refund_chargeback_id');

            $keyMatches = $refundKey !== '' && $entryKey === $refundKey;
            $idMatches = $providerRefundId !== null
                && $providerRefundId !== ''
                && in_array($providerRefundId, [(string) $entryUuid, (string) $entryId], true);

            if ($keyMatches || $idMatches) {
                $matched = $entry;
                break;
            }
        }

        if ($matched === null) {
            return new RefundResult(
                status: RefundResult::STATUS_NOT_FOUND,
                providerRefundId: $providerRefundId,
                sanitizedRawResponse: $sanitized,
            );
        }

        $resolvedId = $this->value($matched, 'refund_chargeback_uuid')
            ?? $this->value($matched, 'refund_chargeback_id')
            ?? $providerRefundId;

        $bankConfirmedAt = $this->value($matched, 'bank_confirmed_at');

        if ($bankConfirmedAt !== null) {
            return new RefundResult(
                status: RefundResult::STATUS_SUCCEEDED,
                providerRefundId: $resolvedId,
                sanitizedRawResponse: $sanitized,
            );
        }

        return new RefundResult(
            status: RefundResult::STATUS_PROCESSING,
            providerRefundId: $resolvedId,
            failureCode: 'awaiting_bank_confirmation',
            failureMessage: 'Midtrans recorded the refund but bank confirmation is still pending.',
            sanitizedRawResponse: $sanitized,
        );
    }

    public function verifyAndParseWebhook(Request $request, string $credentialProfileKey): WebhookVerificationResult
    {
        try {
            $profile = $this->profile($credentialProfileKey);
        } catch (InvalidArgumentException) {
            throw PaymentWebhookException::invalidSignature();
        }

        $verification = $this->signatureVerificationCandidates($profile);
        $rawBody = $request->getContent();

        try {
            $payload = json_decode($rawBody, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw PaymentWebhookException::invalidPayload();
        }

        if (! is_array($payload) || (array_is_list($payload) && $payload !== [])) {
            throw PaymentWebhookException::invalidPayload();
        }

        $signature = $this->value($payload, 'signature_key');

        if ($signature === null) {
            throw PaymentWebhookException::invalidSignature();
        }

        $orderId = $this->value($payload, 'order_id') ?? '';
        $statusCode = $this->value($payload, 'status_code') ?? '';
        $grossRaw = $this->value($payload, 'gross_amount') ?? '';
        $providedSignature = strtolower($signature);
        $matchedCandidate = null;

        foreach ($verification as $candidate) {
            $expected = hash('sha512', $orderId.$statusCode.$grossRaw.$candidate['key']);

            if (hash_equals($expected, $providedSignature)) {
                $matchedCandidate = $candidate;
                break;
            }
        }

        if ($matchedCandidate === null) {
            throw PaymentWebhookException::invalidSignature();
        }

        if ($matchedCandidate['fallback']) {
            Log::warning('Midtrans webhook verified via server_key fallback.', [
                'credential_profile_key' => $credentialProfileKey,
                'reason' => $matchedCandidate['reason'],
            ]);
        }

        $transactionStatus = strtolower($this->value($payload, 'transaction_status') ?? '');
        $fraudStatus = strtolower($this->value($payload, 'fraud_status') ?? '');
        $refunds = is_array($payload['refunds'] ?? null) ? $payload['refunds'] : [];
        $refundEntry = $refunds !== [] ? $this->pickRefundEntry($payload, $refunds) : null;
        $isRefundContext = $refundEntry !== null
            || $this->value($payload, 'refund_key') !== null
            || $this->value($payload, 'refund_amount') !== null;

        $eventType = match ($transactionStatus) {
            'pending', 'authorize' => PaymentEvent::TYPE_PAYMENT_PENDING,
            'capture' => match ($fraudStatus) {
                'deny' => $isRefundContext ? PaymentEvent::TYPE_REFUND_FAILED : PaymentEvent::TYPE_PAYMENT_FAILED,
                'challenge' => PaymentEvent::TYPE_PAYMENT_CAPTURE_REVIEW,
                default => PaymentEvent::TYPE_PAYMENT_CAPTURED,
            },
            'settlement' => PaymentEvent::TYPE_PAYMENT_CAPTURED,
            'expire' => PaymentEvent::TYPE_PAYMENT_EXPIRED,
            'cancel' => PaymentEvent::TYPE_PAYMENT_CANCELLED,
            'deny', 'failure' => $isRefundContext ? PaymentEvent::TYPE_REFUND_FAILED : PaymentEvent::TYPE_PAYMENT_FAILED,
            'refund', 'partial_refund' => PaymentEvent::TYPE_REFUND_SUCCEEDED,
            'chargeback', 'partial_chargeback' => PaymentEvent::TYPE_PAYMENT_CHARGEBACK,
            default => PaymentEvent::TYPE_UNKNOWN,
        };

        $externalPaymentId = $this->value($payload, 'transaction_id');
        $grossAmount = $this->moneyValue($payload, 'gross_amount');
        $refundKey = $this->value($payload, 'refund_key')
            ?? ($refundEntry !== null ? $this->value($refundEntry, 'refund_key') : null);
        $providerRefundId = $refundEntry !== null
            ? ($this->value($refundEntry, 'refund_chargeback_uuid') ?? $this->value($refundEntry, 'refund_chargeback_id'))
            : ($this->value($payload, 'refund_chargeback_uuid') ?? $this->value($payload, 'refund_chargeback_id'));
        $bankConfirmedAt = $refundEntry !== null ? $this->value($refundEntry, 'bank_confirmed_at') : null;
        $providerEventId = in_array($eventType, [PaymentEvent::TYPE_REFUND_SUCCEEDED, PaymentEvent::TYPE_REFUND_FAILED], true)
            ? $this->refundEventId(
                $payload,
                $refundEntry,
                $externalPaymentId,
                $refundKey,
                $providerRefundId,
                $bankConfirmedAt,
                $transactionStatus,
            )
            : $this->paymentEventId(
                $payload,
                $orderId,
                $statusCode,
                $externalPaymentId,
                $grossAmount,
                $transactionStatus,
                $fraudStatus,
            );

        return new WebhookVerificationResult(
            providerEventId: $providerEventId,
            eventType: $eventType,
            merchantOrderId: $orderId !== '' ? $orderId : null,
            externalPaymentId: $externalPaymentId,
            refundKey: $refundKey,
            providerRefundId: $providerRefundId,
            grossAmount: $grossAmount,
            sanitizedPayload: PaymentPayloadSanitizer::sanitize($payload),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function pickRefundEntry(array $payload, array $refunds): ?array
    {
        $topLevelKey = $this->value($payload, 'refund_key');

        if ($topLevelKey !== null) {
            foreach ($refunds as $entry) {
                if (is_array($entry) && $this->value($entry, 'refund_key') === $topLevelKey) {
                    return $entry;
                }
            }
        }

        $confirmed = [];

        foreach ($refunds as $entry) {
            if (is_array($entry) && $this->value($entry, 'bank_confirmed_at') !== null) {
                $confirmed[] = $entry;
            }
        }

        if ($confirmed !== []) {
            return $confirmed[array_key_last($confirmed)];
        }

        $last = $refunds[array_key_last($refunds)] ?? null;

        return is_array($last) ? $last : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $refundEntry
     */
    private function refundEventId(
        array $payload,
        ?array $refundEntry,
        ?string $transactionId,
        ?string $refundKey,
        ?string $providerRefundId,
        ?string $bankConfirmedAt,
        string $transactionStatus,
    ): string {
        $bankOrNone = $bankConfirmedAt ?? 'none';

        if ($providerRefundId !== null && $providerRefundId !== '') {
            return "midtrans:refund:{$providerRefundId}:{$transactionStatus}:{$bankOrNone}";
        }

        if ($refundKey !== null && $refundKey !== '') {
            return "midtrans:refund:key:{$refundKey}:{$transactionStatus}:{$bankOrNone}";
        }

        $refundAmountRaw = $this->value($payload, 'refund_amount')
            ?? ($refundEntry !== null ? $this->value($refundEntry, 'refund_amount') : null);
        $refundAmount = $refundAmountRaw !== null
            ? BcMath::round($refundAmountRaw, BcMath::MONEY_SCALE)
            : '0.00';
        $refundTime = $this->value($payload, 'refund_time')
            ?? ($refundEntry !== null ? $this->value($refundEntry, 'created_at') : null)
            ?? $bankConfirmedAt
            ?? 'none';

        return 'midtrans:refund:tx:'.($transactionId ?? '').":{$refundAmount}:{$refundTime}:{$transactionStatus}";
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function paymentEventId(
        array $payload,
        string $orderId,
        string $statusCode,
        ?string $transactionId,
        ?string $grossAmount,
        string $transactionStatus,
        string $fraudStatus,
    ): string {
        if ($transactionId !== null && $transactionId !== '') {
            return "midtrans:{$transactionId}:{$transactionStatus}:".($fraudStatus !== '' ? $fraudStatus : 'none');
        }

        return 'midtrans:order:'.$orderId.":{$statusCode}:{$transactionStatus}:".($grossAmount ?? '0.00');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function statusFromPayload(array $data): GatewayStatusResult
    {
        $transactionStatus = strtolower($this->value($data, 'transaction_status') ?? '');
        $fraudStatus = strtolower($this->value($data, 'fraud_status') ?? '');

        $status = match ($transactionStatus) {
            'pending', 'authorize' => GatewayStatusResult::STATUS_PENDING,
            'capture', 'settlement' => $fraudStatus === 'deny'
                ? GatewayStatusResult::STATUS_FAILED
                : GatewayStatusResult::STATUS_CAPTURED,
            'expire' => GatewayStatusResult::STATUS_EXPIRED,
            'cancel' => GatewayStatusResult::STATUS_CANCELLED,
            'deny', 'failure' => GatewayStatusResult::STATUS_FAILED,
            // Already captured/settled; refund state is tracked separately.
            'refund', 'partial_refund' => GatewayStatusResult::STATUS_CAPTURED,
            default => GatewayStatusResult::STATUS_UNKNOWN,
        };

        $capturedAmount = $status === GatewayStatusResult::STATUS_CAPTURED
            ? $this->moneyValueOrNull($data, 'gross_amount')
            : null;

        $failureReason = $status === GatewayStatusResult::STATUS_FAILED
            ? ($fraudStatus === 'deny' ? 'midtrans_fraud_denied' : 'midtrans_'.$transactionStatus)
            : null;

        return new GatewayStatusResult(
            status: $status,
            capturedAmount: $capturedAmount,
            externalPaymentId: $this->value($data, 'transaction_id'),
            sanitizedRawResponse: PaymentPayloadSanitizer::sanitize($data),
            failureReason: $failureReason,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(string $credentialProfileKey): array
    {
        $profiles = config('payments.profiles');
        $profile = is_array($profiles) ? ($profiles[$credentialProfileKey] ?? null) : null;

        if (! is_array($profile) || ($profile['provider'] ?? null) !== self::PROVIDER) {
            throw new InvalidArgumentException('Unknown or unsupported midtrans credential profile.');
        }

        $serverKey = $profile['server_key'] ?? null;

        if (! is_string($serverKey) || trim($serverKey) === '') {
            throw new InvalidArgumentException('Midtrans server_key is not configured for this credential profile.');
        }

        return $profile;
    }

    /**
     * Midtrans signs HTTP notifications with Signature Secret Key (separate
     * from the API Server Key since 28 Oct 2026). Server Key fallback is only
     * allowed when no Signature Secret Key is configured (legacy) or when the
     * explicit rotation flag allow_server_key_signature_fallback is enabled.
     *
     * @param  array<string, mixed>  $profile
     * @return list<array{key: string, fallback: bool, reason: ?string}>
     */
    private function signatureVerificationCandidates(array $profile): array
    {
        $signatureSecret = $profile['signature_secret_key'] ?? null;
        $serverKey = $profile['server_key'] ?? null;
        $signatureSecret = is_string($signatureSecret) ? trim($signatureSecret) : '';
        $serverKey = is_string($serverKey) ? trim($serverKey) : '';
        $allowServerFallback = (bool) ($profile['allow_server_key_signature_fallback'] ?? false);
        $candidates = [];

        if ($signatureSecret !== '') {
            $candidates[] = ['key' => $signatureSecret, 'fallback' => false, 'reason' => null];

            if ($allowServerFallback && $serverKey !== '' && $serverKey !== $signatureSecret) {
                $candidates[] = [
                    'key' => $serverKey,
                    'fallback' => true,
                    'reason' => 'rotation_fallback_enabled',
                ];
            }
        } elseif ($serverKey !== '') {
            $candidates[] = [
                'key' => $serverKey,
                'fallback' => true,
                'reason' => 'signature_secret_key_missing',
            ];
        }

        if ($candidates === []) {
            throw new InvalidArgumentException('Midtrans server_key is not configured for this credential profile.');
        }

        return $candidates;
    }

    private function profileAcquirer(array $profile): ?string
    {
        $acquirer = $profile['acquirer'] ?? null;

        if (! is_string($acquirer) || trim($acquirer) === '') {
            return null;
        }

        $acquirer = strtolower(trim($acquirer));

        if (! in_array($acquirer, ['gopay', 'airpay shopee'], true)) {
            throw new InvalidArgumentException('Unsupported Midtrans QRIS acquirer in credential profile.');
        }

        return $acquirer;
    }

    private function baseUrl(): string
    {
        $providers = config('payments.providers');
        $config = is_array($providers) ? ($providers[self::PROVIDER] ?? null) : null;
        $url = is_array($config) ? ($config['base_url'] ?? null) : null;

        if (! is_string($url) || trim($url) === '') {
            return 'https://api.sandbox.midtrans.com';
        }

        return rtrim(trim($url), '/');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function post(string $credentialProfileKey, string $path, array $payload): Response
    {
        $profile = $this->profile($credentialProfileKey);
        $serverKey = trim((string) $profile['server_key']);

        return Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->asJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->post($this->baseUrl().$path, $payload);
    }

    /**
     * Cancel has no request body in the official Core API contract.
     */
    private function postEmpty(string $credentialProfileKey, string $path): Response
    {
        $profile = $this->profile($credentialProfileKey);
        $serverKey = trim((string) $profile['server_key']);

        return Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->withBody('{}', 'application/json')
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->send('POST', $this->baseUrl().$path);
    }

    private function get(string $credentialProfileKey, string $path): Response
    {
        $profile = $this->profile($credentialProfileKey);
        $serverKey = trim((string) $profile['server_key']);

        return Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->get($this->baseUrl().$path);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeResponse(Response $response): array
    {
        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException('Midtrans returned a non-JSON response.');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function value(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? null : $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function moneyValue(array $payload, string $key): ?string
    {
        $value = $this->moneyValueOrNull($payload, $key);

        if ($value !== null && bccomp($value, '0', BcMath::MONEY_SCALE) <= 0) {
            throw PaymentWebhookException::invalidPayload();
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function moneyValueOrNull(array $payload, string $key): ?string
    {
        if (! array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
            return null;
        }

        $value = $payload[$key];

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw PaymentWebhookException::invalidPayload();
        }

        $raw = trim((string) $value);

        if ($raw === '' || ! is_numeric($raw)) {
            throw PaymentWebhookException::invalidPayload();
        }

        return BcMath::round($raw, BcMath::MONEY_SCALE);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function refundProviderId(array $data): ?string
    {
        return $this->value($data, 'refund_chargeback_uuid')
            ?? $this->value($data, 'refund_chargeback_id');
    }

    private function integerAmount(string $amount): int
    {
        $normalized = BcMath::round($amount, BcMath::MONEY_SCALE);

        if (! str_ends_with($normalized, '.00')) {
            throw new InvalidArgumentException('Midtrans requires an integer IDR gross_amount (no decimals).');
        }

        return (int) substr($normalized, 0, -3);
    }
}
