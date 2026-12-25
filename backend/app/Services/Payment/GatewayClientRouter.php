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
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Routes gateway calls to the adapter selected by the credential profile's
 * configured provider (PRD-SR-PAY-003 §5.1 / DL-PAY3-06).
 */
final class GatewayClientRouter implements GatewayClientInterface
{
    /**
     * @param  array<string, GatewayClientInterface>  $clients
     */
    public function __construct(
        private readonly array $clients,
    ) {}

    public function supportsIdempotentRefundRetry(string $credentialProfileKey): bool
    {
        return $this->clientForProfile($credentialProfileKey)
            ->supportsIdempotentRefundRetry($credentialProfileKey);
    }

    public function supportsPartialRefundApi(string $credentialProfileKey, ?string $acquirer = null): bool
    {
        return $this->clientForProfile($credentialProfileKey)
            ->supportsPartialRefundApi($credentialProfileKey, $acquirer);
    }

    public function createQrisCharge(CreateChargeRequest $request): ChargeResult
    {
        return $this->clientForProfile($request->credentialProfileKey)
            ->createQrisCharge($request);
    }

    public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        return $this->clientForProfile($credentialProfileKey)
            ->fetchStatus($merchantOrderId, $credentialProfileKey);
    }

    public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        return $this->clientForProfile($credentialProfileKey)
            ->cancelCharge($merchantOrderId, $credentialProfileKey);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return $this->clientForProfile($request->credentialProfileKey)
            ->refund($request);
    }

    public function fetchRefundStatus(
        string $merchantOrderId,
        string $refundKey,
        ?string $providerRefundId,
        string $credentialProfileKey,
    ): RefundResult {
        return $this->clientForProfile($credentialProfileKey)
            ->fetchRefundStatus($merchantOrderId, $refundKey, $providerRefundId, $credentialProfileKey);
    }

    public function verifyAndParseWebhook(Request $request, string $credentialProfileKey): WebhookVerificationResult
    {
        $provider = $this->providerForProfile($credentialProfileKey);
        $client = $provider !== null ? ($this->clients[$provider] ?? null) : null;

        if (! $client instanceof GatewayClientInterface) {
            throw PaymentWebhookException::invalidSignature();
        }

        return $client->verifyAndParseWebhook($request, $credentialProfileKey);
    }

    private function clientForProfile(string $credentialProfileKey): GatewayClientInterface
    {
        $provider = $this->providerForProfile($credentialProfileKey);

        if ($provider === null || ! isset($this->clients[$provider])) {
            throw new InvalidArgumentException('Unknown or unavailable payment provider for this credential profile.');
        }

        return $this->clients[$provider];
    }

    private function providerForProfile(string $credentialProfileKey): ?string
    {
        $profiles = config('payments.profiles');
        $profile = is_array($profiles) ? ($profiles[$credentialProfileKey] ?? null) : null;

        if (! is_array($profile) || ! is_string($profile['provider'] ?? null)) {
            return null;
        }

        return $profile['provider'];
    }
}
