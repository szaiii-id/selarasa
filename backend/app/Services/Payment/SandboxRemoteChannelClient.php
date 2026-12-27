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
use App\Support\PaymentPayloadSanitizer;
use InvalidArgumentException;
use RuntimeException;

final class SandboxRemoteChannelClient implements RemoteChannelGatewayInterface
{
    public function __construct()
    {
        if (! app()->environment(['local', 'testing', 'staging'])) {
            throw new RuntimeException('SandboxRemoteChannelClient is only available in local, testing, and staging environments.');
        }
    }

    public function createVaCharge(RemoteChargeRequest $request): RemoteChargeResult
    {
        $this->assertMethod($request, PaymentIntent::METHOD_VA);
        $provider = strtolower(trim((string) $request->provider));

        if (! in_array($provider, ['bca', 'bni', 'bri', 'permata', 'mandiri'], true)) {
            throw new InvalidArgumentException('Unsupported sandbox VA bank.');
        }

        $external = $this->externalId('VA', $request);
        $instruction = $provider === 'mandiri'
            ? ['bank' => 'mandiri', 'biller_code' => '70012', 'bill_key' => (string) (900000000 + (crc32($request->merchantOrderId) % 99999999))]
            : ['bank' => $provider, 'va_number' => (string) (8000000000000000 + (crc32($request->merchantOrderId) % 999999999))];

        return new RemoteChargeResult(
            externalPaymentId: $external,
            instructionPayload: $instruction,
            providerExpiresAt: now()->addSeconds(max(1, $request->expirySeconds))->toDateTimeImmutable(),
            sanitizedRawResponse: PaymentPayloadSanitizer::sanitize([
                'provider' => 'sandbox',
                'transaction_id' => $external,
                'transaction_status' => 'pending',
                'payment_type' => $provider === 'mandiri' ? 'echannel' : 'bank_transfer',
                'instruction' => $instruction,
            ]),
        );
    }

    public function createEwalletCharge(RemoteChargeRequest $request): RemoteChargeResult
    {
        $this->assertMethod($request, PaymentIntent::METHOD_EWALLET);
        $provider = strtolower(trim((string) $request->provider));

        if (! in_array($provider, ['gopay', 'shopeepay'], true)) {
            throw new InvalidArgumentException('Unsupported sandbox e-wallet provider.');
        }

        $external = $this->externalId('EW', $request);
        $token = hash('sha256', 'sandbox-ewallet|'.$request->merchantOrderId);

        return new RemoteChargeResult(
            externalPaymentId: $external,
            instructionPayload: [
                'provider' => $provider,
                'deeplink_url' => 'https://simulator.sandbox.midtrans.com/'.$provider.'/deeplink/'.substr($token, 0, 24),
                'qr_url' => 'https://simulator.sandbox.midtrans.com/'.$provider.'/qr/'.substr($token, 0, 24),
            ],
            providerExpiresAt: now()->addSeconds(max(1, $request->expirySeconds))->toDateTimeImmutable(),
            sanitizedRawResponse: ['provider' => 'sandbox', 'transaction_id' => $external, 'transaction_status' => 'pending'],
        );
    }

    public function createSnapCardTransaction(RemoteChargeRequest $request): RemoteChargeResult
    {
        $this->assertMethod($request, PaymentIntent::METHOD_CARD_3DS);
        $token = 'SBXSNAP-'.strtoupper(substr(hash('sha256', 'sandbox-snap|'.$request->merchantOrderId), 0, 24));

        return new RemoteChargeResult(
            externalPaymentId: null,
            instructionPayload: [
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/'.$token,
            ],
            providerExpiresAt: now()->addSeconds(max(1, $request->expirySeconds))->toDateTimeImmutable(),
            sanitizedRawResponse: ['provider' => 'sandbox', 'snap_token' => $token],
        );
    }

    public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        $this->requireProfile($credentialProfileKey);

        return new GatewayStatusResult(
            status: GatewayStatusResult::STATUS_PENDING,
            sanitizedRawResponse: ['provider' => 'sandbox', 'order_id' => $merchantOrderId, 'transaction_status' => 'pending'],
        );
    }

    public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        $this->requireProfile($credentialProfileKey);

        return new GatewayStatusResult(
            status: GatewayStatusResult::STATUS_CANCELLED,
            sanitizedRawResponse: ['provider' => 'sandbox', 'order_id' => $merchantOrderId, 'transaction_status' => 'cancel'],
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $this->requireProfile($request->credentialProfileKey);

        return new RefundResult(
            status: RefundResult::STATUS_SUCCEEDED,
            providerRefundId: 'SBXRF-'.strtoupper(substr(hash('sha256', $request->refundKey), 0, 20)),
            sanitizedRawResponse: ['provider' => 'sandbox', 'refund_status' => 'succeeded', 'refund_key' => $request->refundKey],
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
            return new RefundResult(status: RefundResult::STATUS_NOT_FOUND);
        }

        return new RefundResult(status: RefundResult::STATUS_SUCCEEDED, providerRefundId: $providerRefundId);
    }

    private function assertMethod(RemoteChargeRequest $request, string $method): void
    {
        if ($request->paymentMethod !== $method) {
            throw new InvalidArgumentException("SandboxRemoteChannelClient expected {$method}.");
        }
    }

    private function externalId(string $prefix, RemoteChargeRequest $request): string
    {
        return 'SBX'.$prefix.'-'.strtoupper(substr(hash('sha256', $prefix.'|'.$request->merchantOrderId.'|'.$request->provider), 0, 24));
    }

    private function requireProfile(string $credentialProfileKey): void
    {
        $profiles = config('payments.profiles');
        $profile = is_array($profiles) ? ($profiles[$credentialProfileKey] ?? null) : null;

        if (! is_array($profile) || ($profile['provider'] ?? null) !== 'sandbox') {
            throw new InvalidArgumentException('Unknown or unsupported sandbox credential profile.');
        }
    }
}
