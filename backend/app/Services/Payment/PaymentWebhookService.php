<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\GatewayClientInterface;
use App\Contracts\Repositories\PaymentIntentRepositoryInterface;
use App\Contracts\Repositories\PaymentRefundRepositoryInterface;
use App\DTOs\Payment\WebhookVerificationResult;
use App\Exceptions\PaymentWebhookException;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Support\BcMath;
use Illuminate\Http\Request;
use JsonException;

/**
 * Public payment webhook intake (PRD-SR-PAY-003 §6).
 *
 * Slice 1 resolves the credential profile safely and verifies the signature
 * before anything is persisted. The two-phase event ledger/settlement path
 * plugs into process() in Slice 2a.
 */
final class PaymentWebhookService
{
    private const JSON_DEPTH = 8;

    public function __construct(
        private readonly GatewayClientInterface $gateway,
        private readonly PaymentIntentRepositoryInterface $intents,
        private readonly PaymentRefundRepositoryInterface $refunds,
    ) {}

    public function process(Request $request, string $provider, ?string $urlProfile): void
    {
        $providers = $this->providers();

        if (! array_key_exists($provider, $providers)) {
            throw PaymentWebhookException::invalidSignature();
        }

        $rawBody = $request->getContent();
        $payload = $this->decodeMinimalPayload($rawBody);

        $merchantOrderId = $this->stringValue($payload, 'order_id')
            ?? $this->stringValue($payload, 'merchant_order_id');
        $refundKey = $this->stringValue($payload, 'refund_key');
        $providerRefundId = $this->stringValue($payload, 'provider_refund_id');

        $explicitProfile = $urlProfile !== null;

        $profileKey = $explicitProfile
            ? $this->configuredProfile($provider, $urlProfile)
            : $this->resolveImplicitProfile($provider, $providers[$provider], $merchantOrderId, $refundKey, $providerRefundId);

        // Signature over raw body happens before any lookup result is trusted.
        $result = $this->gateway->verifyAndParseWebhook($request, $profileKey);

        $referencedIntent = $this->findReferencedIntent(
            $provider,
            $result,
            $merchantOrderId,
            $refundKey,
            $providerRefundId,
        );

        if ($referencedIntent !== null && $referencedIntent->credential_profile_key !== $profileKey) {
            throw $explicitProfile
                ? PaymentWebhookException::profileMismatch()
                : PaymentWebhookException::invalidSignature();
        }

        if ($result->eventType === PaymentEvent::TYPE_PAYMENT_CAPTURED
            && ($result->grossAmount === null
                || bccomp($result->grossAmount, '0', BcMath::MONEY_SCALE) <= 0)) {
            throw PaymentWebhookException::invalidPayload();
        }

        // TX 1 (event ledger + capture transition) and TX 2 (settlement) are
        // implemented in Slice 2a. Slice 1 deliberately persists nothing.
    }

    /**
     * @return array<string, mixed>
     */
    private function providers(): array
    {
        $providers = config('payments.providers');

        return is_array($providers) ? $providers : [];
    }

    /**
     * Parse only the untrusted JSON needed to choose the signature profile.
     * Never trusts types or values from this preliminary decode.
     *
     * @return array<string|int, mixed>
     */
    private function decodeMinimalPayload(string $rawBody): array
    {
        try {
            $decoded = json_decode($rawBody, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw PaymentWebhookException::invalidPayload();
        }

        if (! is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            throw PaymentWebhookException::invalidPayload();
        }

        return $decoded;
    }

    private function configuredProfile(string $provider, string $profileKey): string
    {
        $profiles = config('payments.profiles');

        if (! is_array($profiles)) {
            throw PaymentWebhookException::invalidSignature();
        }

        $profile = $profiles[$profileKey] ?? null;

        if (! is_array($profile) || ($profile['provider'] ?? null) !== $provider) {
            throw PaymentWebhookException::invalidSignature();
        }

        return $profileKey;
    }

    private function resolveImplicitProfile(
        string $provider,
        mixed $providerConfig,
        ?string $merchantOrderId,
        ?string $refundKey,
        ?string $providerRefundId,
    ): string {
        if ($merchantOrderId !== null) {
            $intent = $this->intents->findByProviderAndMerchantOrderId($provider, $merchantOrderId);

            if ($intent !== null) {
                return $this->configuredProfile($provider, $intent->credential_profile_key);
            }
        }

        $refund = $this->findRefund($provider, $refundKey, $providerRefundId);

        if ($refund !== null) {
            $intent = $refund->paymentIntent;

            if ($intent instanceof PaymentIntent) {
                return $this->configuredProfile($provider, $intent->credential_profile_key);
            }
        }

        $defaultProfile = is_array($providerConfig)
            ? ($providerConfig['default_webhook_profile'] ?? null)
            : null;

        if (! is_string($defaultProfile) || trim($defaultProfile) === '') {
            throw PaymentWebhookException::invalidSignature();
        }

        return $this->configuredProfile($provider, trim($defaultProfile));
    }

    private function findReferencedIntent(
        string $provider,
        WebhookVerificationResult $result,
        ?string $fallbackMerchantOrderId,
        ?string $fallbackRefundKey,
        ?string $fallbackProviderRefundId,
    ): ?PaymentIntent {
        $merchantOrderId = $result->merchantOrderId ?? $fallbackMerchantOrderId;

        if ($merchantOrderId !== null) {
            $intent = $this->intents->findByProviderAndMerchantOrderId($provider, $merchantOrderId);

            if ($intent !== null) {
                return $intent;
            }
        }

        $refund = $this->findRefund(
            $provider,
            $result->refundKey ?? $fallbackRefundKey,
            $result->providerRefundId ?? $fallbackProviderRefundId,
        );

        $intent = $refund?->paymentIntent;

        return $intent instanceof PaymentIntent ? $intent : null;
    }

    private function findRefund(string $provider, ?string $refundKey, ?string $providerRefundId): ?PaymentRefund
    {
        if ($refundKey !== null) {
            $refund = $this->refunds->findByProviderAndRefundKey($provider, $refundKey);

            if ($refund !== null) {
                return $refund;
            }
        }

        if ($providerRefundId !== null) {
            return $this->refunds->findByProviderAndProviderRefundId($provider, $providerRefundId);
        }

        return null;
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
}
