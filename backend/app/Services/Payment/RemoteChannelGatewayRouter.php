<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\RemoteChannelGatewayInterface;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\DTOs\Payment\RemoteChargeRequest;
use App\DTOs\Payment\RemoteChargeResult;
use InvalidArgumentException;

final class RemoteChannelGatewayRouter implements RemoteChannelGatewayInterface
{
    /**
     * @param  array<string, RemoteChannelGatewayInterface>  $clients
     */
    public function __construct(private readonly array $clients) {}

    public function createVaCharge(RemoteChargeRequest $request): RemoteChargeResult
    {
        return $this->clientForProfile($request->credentialProfileKey)->createVaCharge($request);
    }

    public function createEwalletCharge(RemoteChargeRequest $request): RemoteChargeResult
    {
        return $this->clientForProfile($request->credentialProfileKey)->createEwalletCharge($request);
    }

    public function createSnapCardTransaction(RemoteChargeRequest $request): RemoteChargeResult
    {
        return $this->clientForProfile($request->credentialProfileKey)->createSnapCardTransaction($request);
    }

    public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        return $this->clientForProfile($credentialProfileKey)->fetchStatus($merchantOrderId, $credentialProfileKey);
    }

    public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
    {
        return $this->clientForProfile($credentialProfileKey)->cancelCharge($merchantOrderId, $credentialProfileKey);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return $this->clientForProfile($request->credentialProfileKey)->refund($request);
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

    private function clientForProfile(string $credentialProfileKey): RemoteChannelGatewayInterface
    {
        $profiles = config('payments.profiles');
        $profile = is_array($profiles) ? ($profiles[$credentialProfileKey] ?? null) : null;
        $provider = is_array($profile) ? ($profile['provider'] ?? null) : null;

        if (! is_string($provider) || ! isset($this->clients[$provider])) {
            throw new InvalidArgumentException('Unknown or unavailable payment provider for this credential profile.');
        }

        return $this->clients[$provider];
    }
}
