<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\DTOs\Payment\RemoteChargeRequest;
use App\DTOs\Payment\RemoteChargeResult;

interface RemoteChannelGatewayInterface
{
    public function createVaCharge(RemoteChargeRequest $request): RemoteChargeResult;

    public function createEwalletCharge(RemoteChargeRequest $request): RemoteChargeResult;

    public function createSnapCardTransaction(RemoteChargeRequest $request): RemoteChargeResult;

    public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult;

    public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult;

    public function refund(RefundRequest $request): RefundResult;

    public function fetchRefundStatus(
        string $merchantOrderId,
        string $refundKey,
        ?string $providerRefundId,
        string $credentialProfileKey,
    ): RefundResult;
}
