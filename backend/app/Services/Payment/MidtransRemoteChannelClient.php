<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\RemoteChannelGatewayInterface;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\DTOs\Payment\RemoteChargeRequest;
use App\DTOs\Payment\RemoteChargeResult;
use App\Models\PaymentIntent;
use App\Support\BcMath;
use App\Support\PaymentPayloadSanitizer;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Midtrans hybrid remote-channel adapter (PRD-SR-PAY-003 v1.1):
 * Core API for VA & E-Wallet, Snap redirect for online card 3DS.
 */
final class MidtransRemoteChannelClient implements RemoteChannelGatewayInterface
{
    private const PROVIDER = 'midtrans';

    private const TIMEOUT_SECONDS = 15;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private readonly MidtransCoreApiClient $core;

    public function __construct(?MidtransCoreApiClient $core = null)
    {
        $this->core = $core ?? new MidtransCoreApiClient;
    }

    public function createVaCharge(RemoteChargeRequest $request): RemoteChargeResult
    {
        if ($request->paymentMethod !== PaymentIntent::METHOD_VA) {
            throw new InvalidArgumentException('createVaCharge requires payment_method=va.');
        }

        $provider = strtolower(trim((string) $request->provider));

        if (! in_array($provider, ['bca', 'bni', 'bri', 'permata', 'mandiri'], true)) {
            throw new InvalidArgumentException('Unsupported Midtrans VA bank.');
        }

        $payload = [
            'transaction_details' => [
                'order_id' => $request->merchantOrderId,
                'gross_amount' => $this->integerAmount($request->amount),
            ],
            'custom_expiry' => [
                'expiry_duration' => max(1, $request->expirySeconds),
                'unit' => 'second',
            ],
        ];

        if ($provider === 'mandiri') {
            $payload['payment_type'] = 'echannel';
            $payload['echannel'] = [
                'bill_info1' => 'Selesaikan Pembayaran',
                'bill_info2' => 'Tagihan Remote SelaRasa',
            ];
        } else {
            $payload['payment_type'] = 'bank_transfer';
            $payload['bank_transfer'] = ['bank' => $provider];
        }

        $data = $this->charge($request->credentialProfileKey, '/v2/charge', $payload);

        if ($provider === 'mandiri') {
            $billKey = $this->value($data, 'bill_key');
            $billerCode = $this->value($data, 'biller_code');
            if ($billKey === null || $billerCode === null) {
                throw new RuntimeException('Midtrans Mandiri charge response is missing bill_key or biller_code.');
            }
            $instruction = [
                'bank' => 'mandiri',
                'biller_code' => $billerCode,
                'bill_key' => $billKey,
            ];
        } else {
            $vaNumber = null;
            if (is_array($data['va_numbers'] ?? null) && isset($data['va_numbers'][0]) && is_array($data['va_numbers'][0])) {
                $vaNumber = $this->value($data['va_numbers'][0], 'va_number');
            }
            $vaNumber ??= $this->value($data, 'permata_va_number');
            if ($vaNumber === null) {
                throw new RuntimeException('Midtrans VA charge response is missing va_number.');
            }
            $instruction = [
                'bank' => $provider,
                'va_number' => $vaNumber,
            ];
        }

        return new RemoteChargeResult(
            externalPaymentId: $this->value($data, 'transaction_id'),
            instructionPayload: $instruction,
            providerExpiresAt: $this->expiry($data),
            sanitizedRawResponse: PaymentPayloadSanitizer::sanitize($data),
        );
    }

    public function createEwalletCharge(RemoteChargeRequest $request): RemoteChargeResult
    {
        if ($request->paymentMethod !== PaymentIntent::METHOD_EWALLET) {
            throw new InvalidArgumentException('createEwalletCharge requires payment_method=ewallet.');
        }

        $provider = strtolower(trim((string) $request->provider));

        if (! in_array($provider, ['gopay', 'shopeepay'], true)) {
            throw new InvalidArgumentException('Unsupported Midtrans e-wallet provider.');
        }

        $payload = [
            'payment_type' => $provider,
            'transaction_details' => [
                'order_id' => $request->merchantOrderId,
                'gross_amount' => $this->integerAmount($request->amount),
            ],
            'custom_expiry' => [
                'expiry_duration' => max(1, $request->expirySeconds),
                'unit' => 'second',
            ],
        ];

        if ($request->returnUrl !== null && $request->returnUrl !== '') {
            $payload[$provider] = [
                'enable_callback' => true,
                'callback_url' => $request->returnUrl,
            ];
        }

        $data = $this->charge($request->credentialProfileKey, '/v2/charge', $payload);

        $deeplink = $this->value($data, 'deeplink_url');
        $qr = $this->value($data, 'qr_url');
        $actions = is_array($data['actions'] ?? null) ? $data['actions'] : [];

        foreach ($actions as $action) {
            if (! is_array($action)) {
                continue;
            }
            $name = strtolower($this->value($action, 'name') ?? '');
            $url = $this->value($action, 'url');
            if ($url === null) {
                continue;
            }
            if ($deeplink === null && (str_contains($name, 'deeplink') || str_contains($name, 'deep-link') || str_contains($name, 'mobile'))) {
                $deeplink = $url;
            }
            if ($qr === null && str_contains($name, 'qr')) {
                $qr = $url;
            }
        }

        $instruction = ['provider' => $provider];
        if ($deeplink !== null) {
            $instruction['deeplink_url'] = $deeplink;
        }
        if ($qr !== null) {
            $instruction['qr_url'] = $qr;
        }

        if ($deeplink === null && $qr === null) {
            throw new RuntimeException('Midtrans e-wallet response is missing deeplink_url and qr_url.');
        }

        return new RemoteChargeResult(
            externalPaymentId: $this->value($data, 'transaction_id'),
            instructionPayload: $instruction,
            providerExpiresAt: $this->expiry($data),
            sanitizedRawResponse: PaymentPayloadSanitizer::sanitize($data),
        );
    }

    public function createSnapCardTransaction(RemoteChargeRequest $request): RemoteChargeResult
    {
        if ($request->paymentMethod !== PaymentIntent::METHOD_CARD_3DS) {
            throw new InvalidArgumentException('createSnapCardTransaction requires payment_method=card_3ds.');
        }

        $payload = [
            'transaction_details' => [
                'order_id' => $request->merchantOrderId,
                'gross_amount' => $this->integerAmount($request->amount),
            ],
            'enabled_payments' => ['credit_card'],
            'credit_card' => ['secure' => true],
            'expiry' => [
                'unit' => 'minute',
                'duration' => max(1, (int) ceil($request->expirySeconds / 60)),
            ],
        ];

        if ($request->returnUrl !== null && $request->returnUrl !== '') {
            $payload['callbacks'] = ['finish' => $request->returnUrl];
        }

        $profile = $this->profile($request->credentialProfileKey);
        $serverKey = trim((string) $profile['server_key']);

        $response = Http::withBasicAuth($serverKey, '')
            ->acceptJson()
            ->asJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->post($this->snapBaseUrl().'/snap/v1/transactions', $payload);

        $data = $this->decodeResponse($response);

        if (! $response->successful()) {
            throw new RuntimeException('Midtrans Snap transaction creation failed (HTTP '.$response->status().').');
        }

        $redirectUrl = $this->value($data, 'redirect_url');

        if ($redirectUrl === null) {
            throw new RuntimeException('Midtrans Snap response is missing redirect_url.');
        }

        return new RemoteChargeResult(
            externalPaymentId: null,
            instructionPayload: ['redirect_url' => $redirectUrl],
            providerExpiresAt: null,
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
        return $this->core->cancelCharge($merchantOrderId, $credentialProfileKey);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return $this->core->refund($request);
    }

    public function fetchRefundStatus(
        string $merchantOrderId,
        string $refundKey,
        ?string $providerRefundId,
        string $credentialProfileKey,
    ): RefundResult {
        return $this->core->fetchRefundStatus($merchantOrderId, $refundKey, $providerRefundId, $credentialProfileKey);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function charge(string $credentialProfileKey, string $path, array $payload): array
    {
        try {
            $response = $this->post($credentialProfileKey, $path, $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('Midtrans charge request timed out.');
        }

        $data = $this->decodeResponse($response);
        $statusCode = $this->value($data, 'status_code') ?? (string) $response->status();

        if (! $response->successful()
            || ! in_array($statusCode, ['200', '201'], true)
            || $this->value($data, 'transaction_status') !== 'pending') {
            throw new RuntimeException("Midtrans remote charge failed (status {$statusCode}).");
        }

        return $data;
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

    private function decodeResponse(Response $response): array
    {
        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException('Midtrans returned a non-JSON response.');
        }

        return $data;
    }

    private function expiry(array $data): ?DateTimeImmutable
    {
        $expireTime = $this->value($data, 'expiry_time') ?? $this->value($data, 'expire_time');

        if ($expireTime === null) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $expireTime, new DateTimeZone('Asia/Jakarta'));

        return $parsed instanceof DateTimeImmutable ? $parsed->setTimezone(new DateTimeZone('UTC')) : null;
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
     * @param  array<string, mixed>  $data
     */
    private function statusFromPayload(array $data): GatewayStatusResult
    {
        $transactionStatus = strtolower($this->value($data, 'transaction_status') ?? '');
        $fraudStatus = strtolower($this->value($data, 'fraud_status') ?? '');

        $status = match ($transactionStatus) {
            'pending', 'authorize' => GatewayStatusResult::STATUS_PENDING,
            'capture' => match ($fraudStatus) {
                'challenge' => GatewayStatusResult::STATUS_PENDING_REVIEW,
                'deny' => GatewayStatusResult::STATUS_FAILED,
                default => GatewayStatusResult::STATUS_CAPTURED,
            },
            'settlement' => GatewayStatusResult::STATUS_CAPTURED,
            'expire' => GatewayStatusResult::STATUS_EXPIRED,
            'cancel' => GatewayStatusResult::STATUS_CANCELLED,
            'deny', 'failure' => GatewayStatusResult::STATUS_FAILED,
            'refund', 'partial_refund' => GatewayStatusResult::STATUS_CAPTURED,
            default => GatewayStatusResult::STATUS_UNKNOWN,
        };

        $capturedAmount = $status === GatewayStatusResult::STATUS_CAPTURED
            ? $this->moneyValue($data, 'gross_amount')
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
            fraudStatus: $fraudStatus !== '' ? $fraudStatus : null,
            maskedCard: $this->value($data, 'masked_card'),
            cardType: $this->value($data, 'card_type'),
            cardBank: $this->value($data, 'bank'),
            approvalCode: $this->value($data, 'approval_code'),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function moneyValue(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '' || ! is_numeric($raw)) {
            return null;
        }

        return BcMath::round($raw, BcMath::MONEY_SCALE);
    }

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

    private function baseUrl(): string
    {
        $providers = config('payments.providers');
        $config = is_array($providers) ? ($providers[self::PROVIDER] ?? null) : null;
        $url = is_array($config) ? ($config['base_url'] ?? null) : null;

        return is_string($url) && trim($url) !== '' ? rtrim(trim($url), '/') : 'https://api.sandbox.midtrans.com';
    }

    private function snapBaseUrl(): string
    {
        $providers = config('payments.providers');
        $config = is_array($providers) ? ($providers[self::PROVIDER] ?? null) : null;
        $url = is_array($config) ? ($config['snap_base_url'] ?? null) : null;

        return is_string($url) && trim($url) !== '' ? rtrim(trim($url), '/') : 'https://app.sandbox.midtrans.com';
    }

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

    private function integerAmount(string $amount): int
    {
        $normalized = BcMath::round($amount, BcMath::MONEY_SCALE);

        if (! str_ends_with($normalized, '.00')) {
            throw new InvalidArgumentException('Midtrans requires an integer IDR gross_amount (no decimals).');
        }

        return (int) substr($normalized, 0, -3);
    }
}
