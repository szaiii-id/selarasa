<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\DTOs\Payment\ChargeResult;
use App\DTOs\Payment\CreateChargeRequest;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\DTOs\Payment\WebhookVerificationResult;
use Illuminate\Http\Request;

/**
 * Gateway-agnostic payment rail (PRD-SR-PAY-003 §5.1).
 *
 * Every HTTP call to a provider must happen outside a database transaction.
 */
interface GatewayClientInterface
{
    /**
     * Whether retrying a refund with the same refund_key is idempotent at
     * the provider. Adapters default to false until the contract is verified.
     */
    public function supportsIdempotentRefundRetry(string $credentialProfileKey): bool;

    /**
     * Whether the acquirer supports partial refunds through the API. Adapters
     * default to false until verified per acquirer.
     */
    public function supportsPartialRefundApi(string $credentialProfileKey, ?string $acquirer = null): bool;

    public function createQrisCharge(CreateChargeRequest $request): ChargeResult;

    public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult;

    public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult;

    public function refund(RefundRequest $request): RefundResult;

    public function fetchRefundStatus(
        string $merchantOrderId,
        string $refundKey,
        ?string $providerRefundId,
        string $credentialProfileKey,
    ): RefundResult;

    /**
     * Verify the webhook signature over the raw body for the given credential
     * profile and return a canonical, sanitized result.
     */
    public function verifyAndParseWebhook(Request $request, string $credentialProfileKey): WebhookVerificationResult;
}
