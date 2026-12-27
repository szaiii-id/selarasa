<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\GatewayClientInterface;
use App\Contracts\Repositories\PaymentIntentRepositoryInterface;
use App\Contracts\Repositories\PaymentRefundRepositoryInterface;
use App\DTOs\Payment\WebhookVerificationResult;
use App\Exceptions\PaymentWebhookException;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentEvent;
use App\Models\PaymentEventDispatch;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Support\BcMath;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * Public payment webhook intake (PRD-SR-PAY-003 §6).
 *
 * TX 1 (short): persist event, capture/transition intent, persist dispatch
 * and COMMIT. TX 2 (settlement) runs separately outside that transaction so a
 * provider never sees a 500 for a settle conflict and no DB lock is held
 * across provider/downstream work.
 */
final class PaymentWebhookService
{
    private const JSON_DEPTH = 8;

    public function __construct(
        private readonly GatewayClientInterface $gateway,
        private readonly PaymentIntentRepositoryInterface $intents,
        private readonly PaymentRefundRepositoryInterface $refunds,
        private readonly PaymentIntentCaptureService $captures,
        private readonly PaymentIntentSettlementService $settlement,
        private readonly RefundRestockService $restocks,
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

        $this->handleWebhook($provider, $rawBody, $result);
    }

    private function handleWebhook(string $provider, string $rawBody, WebhookVerificationResult $result): void
    {
        try {
            $outcome = DB::transaction(function () use ($provider, $rawBody, $result): array {
                $intent = null;

                if ($result->merchantOrderId !== null) {
                    $intent = PaymentIntent::query()
                        ->where('provider', $provider)
                        ->where('merchant_order_id', $result->merchantOrderId)
                        ->lockForUpdate()
                        ->first();
                }

                $refund = null;

                if ($this->isRefundEvent($result->eventType)
                    || $result->refundKey !== null
                    || $result->providerRefundId !== null) {
                    $refundPreview = $this->findRefundRow($provider, $result->refundKey, $result->providerRefundId);

                    if ($refundPreview instanceof PaymentRefund) {
                        if (! $intent instanceof PaymentIntent) {
                            $intent = PaymentIntent::query()
                                ->whereKey($refundPreview->payment_intent_id)
                                ->lockForUpdate()
                                ->first();
                        }

                        $refund = PaymentRefund::query()
                            ->whereKey($refundPreview->id)
                            ->lockForUpdate()
                            ->first();
                    }
                }

                $event = PaymentEvent::query()->create([
                    'provider' => $provider,
                    'provider_event_id' => $result->providerEventId,
                    'event_type' => $result->eventType,
                    'payment_intent_id' => $intent instanceof PaymentIntent ? (int) $intent->id : null,
                    'payment_refund_id' => $refund instanceof PaymentRefund ? (int) $refund->id : null,
                    'merchant_order_id' => $result->merchantOrderId,
                    'external_payment_id' => $result->externalPaymentId,
                    'gross_amount' => $result->grossAmount,
                    'payload_sha256' => hash('sha256', $rawBody),
                    'sanitized_payload' => $result->sanitizedPayload,
                    'received_at' => now(),
                ]);

                $dispatchStatus = PaymentEventDispatch::STATUS_IGNORED;
                $dispatchCode = null;
                $dispatchMessage = null;
                $needsSettlement = false;
                $fraudStatus = $this->metadataString($result->sanitizedPayload, 'fraud_status');
                $maskedCard = $this->metadataString($result->sanitizedPayload, 'masked_card');
                $cardType = $this->metadataString($result->sanitizedPayload, 'card_type');
                $cardBank = $this->metadataString($result->sanitizedPayload, 'card_bank')
                    ?? $this->metadataString($result->sanitizedPayload, 'bank');
                $approvalCode = $this->metadataString($result->sanitizedPayload, 'approval_code');

                switch ($result->eventType) {
                    case PaymentEvent::TYPE_PAYMENT_CAPTURED:
                        if (! $intent instanceof PaymentIntent) {
                            $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                            $dispatchCode = 'intent_not_found';
                        } else {
                            $capture = $this->captures->applyCapture(
                                $intent,
                                (string) $result->grossAmount,
                                $result->externalPaymentId,
                                $fraudStatus,
                                $maskedCard,
                                $cardType,
                                $cardBank,
                                $approvalCode,
                            );

                            if ($fraudStatus === 'accept') {
                                $this->recordChannelEvent($intent, PaymentChannelEvent::TYPE_FDS_ACCEPTED, [
                                    'recovery' => 'capture_accept',
                                    'payment_method' => $intent->payment_method,
                                ]);
                            }

                            if ($capture['action'] === PaymentIntentCaptureService::ACTION_CAPTURE) {
                                $dispatchStatus = PaymentEventDispatch::STATUS_PENDING;
                                $needsSettlement = true;
                            } elseif ($capture['action'] === PaymentIntentCaptureService::ACTION_UNSETTLED) {
                                $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                                $dispatchCode = $capture['reason'];
                            } elseif ($capture['action'] === PaymentIntentCaptureService::ACTION_ANOMALY) {
                                $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                                $dispatchCode = $capture['reason'];
                                $dispatchMessage = 'A duplicate capture reported a different amount.';
                            } else {
                                $dispatchStatus = PaymentEventDispatch::STATUS_IGNORED;
                                $dispatchCode = $capture['reason'];
                            }
                        }
                        break;

                    case PaymentEvent::TYPE_PAYMENT_PENDING:
                        if (! $intent instanceof PaymentIntent) {
                            $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                            $dispatchCode = 'intent_not_found';
                        }
                        break;

                    case PaymentEvent::TYPE_PAYMENT_CAPTURE_REVIEW:
                        if (! $intent instanceof PaymentIntent) {
                            $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                            $dispatchCode = 'intent_not_found';
                        } else {
                            $review = $this->captures->applyCaptureReview(
                                $intent,
                                $result->externalPaymentId,
                                $maskedCard,
                                $cardType,
                                $cardBank,
                                $approvalCode,
                            );

                            if ($review['action'] === PaymentIntentCaptureService::ACTION_REVIEW) {
                                $this->recordChannelEvent($intent, PaymentChannelEvent::TYPE_FDS_CHALLENGE, [
                                    'payment_method' => $intent->payment_method,
                                    'fraud_status' => 'challenge',
                                ]);
                                $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                                $dispatchCode = 'fds_challenge';
                                $dispatchMessage = 'Card payment is under FDS review; fulfillment is held until accept or deny.';
                            } else {
                                $dispatchStatus = PaymentEventDispatch::STATUS_IGNORED;
                                $dispatchCode = $review['reason'] ?? 'review_ignored';
                            }
                        }
                        break;

                    case PaymentEvent::TYPE_PAYMENT_EXPIRED:
                    case PaymentEvent::TYPE_PAYMENT_FAILED:
                    case PaymentEvent::TYPE_PAYMENT_CANCELLED:
                        if (! $intent instanceof PaymentIntent) {
                            $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                            $dispatchCode = 'intent_not_found';
                        } else {
                            $target = match ($result->eventType) {
                                PaymentEvent::TYPE_PAYMENT_EXPIRED => PaymentIntent::STATUS_EXPIRED,
                                PaymentEvent::TYPE_PAYMENT_FAILED => PaymentIntent::STATUS_FAILED,
                                default => PaymentIntent::STATUS_CANCELLED,
                            };
                            $failureReason = match ($result->eventType) {
                                PaymentEvent::TYPE_PAYMENT_EXPIRED => 'provider_expired',
                                PaymentEvent::TYPE_PAYMENT_FAILED => 'provider_failed',
                                default => null,
                            };
                            $wasPendingReview = $intent->status === PaymentIntent::STATUS_PENDING_REVIEW;
                            $changed = $this->captures->applyProviderTerminal(
                                $intent,
                                $target,
                                $failureReason,
                                null,
                                $fraudStatus,
                            );

                            if ($wasPendingReview && $fraudStatus === 'deny') {
                                $this->recordChannelEvent($intent, PaymentChannelEvent::TYPE_FDS_DENIED, [
                                    'payment_method' => $intent->payment_method,
                                    'fraud_status' => 'deny',
                                ]);
                            }

                            if ($changed) {
                                $dispatchStatus = PaymentEventDispatch::STATUS_PROCESSED;
                            } else {
                                $dispatchCode = 'intent_already_terminal';
                            }
                        }
                        break;

                    case PaymentEvent::TYPE_REFUND_SUCCEEDED:
                    case PaymentEvent::TYPE_REFUND_FAILED:
                        if (! $refund instanceof PaymentRefund) {
                            $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                            $dispatchCode = 'refund_not_found';
                        } else {
                            $changed = $this->applyRefundEvent($refund, $result);

                            if ($changed) {
                                $dispatchStatus = PaymentEventDispatch::STATUS_PROCESSED;
                            } elseif ($refund->status === PaymentRefund::STATUS_MANUAL_REFUND_REQUIRED) {
                                $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                                $dispatchCode = 'manual_refund_required_conflict';
                                $dispatchMessage = 'A provider refund webhook arrived for a manual_refund_required refund; verify it in the provider dashboard.';
                            } elseif ($refund->status === PaymentRefund::STATUS_SUCCEEDED
                                && $refund->resolution_mode === PaymentRefund::RESOLUTION_MANUAL) {
                                $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                                $dispatchCode = 'manual_refund_conflict';
                                $dispatchMessage = 'A provider refund webhook arrived for a manually resolved refund; verify it in the provider dashboard.';
                            } else {
                                $dispatchCode = 'refund_already_terminal';
                            }
                        }
                        break;

                    case PaymentEvent::TYPE_PAYMENT_CHARGEBACK:
                        if ($intent instanceof PaymentIntent) {
                            if (in_array($intent->status, [
                                PaymentIntent::STATUS_CAPTURED,
                                PaymentIntent::STATUS_SETTLED,
                                PaymentIntent::STATUS_CAPTURED_UNSETTLED,
                            ], true) && $intent->dispute_status === 'none') {
                                $intent->dispute_status = 'open';
                                $intent->version = (int) $intent->version + 1;
                                $intent->save();
                            }

                            $this->recordChannelEvent($intent, PaymentChannelEvent::TYPE_CHARGEBACK_RECEIVED, [
                                'transaction_status' => is_string($result->sanitizedPayload['transaction_status'] ?? null)
                                    ? $result->sanitizedPayload['transaction_status']
                                    : 'chargeback',
                                'gross_amount' => $result->grossAmount,
                            ]);
                        }
                        $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                        $dispatchCode = 'chargeback';
                        $dispatchMessage = 'A chargeback notification requires manual review.';
                        break;

                    default:
                        $dispatchStatus = PaymentEventDispatch::STATUS_NEEDS_ATTENTION;
                        $dispatchCode = 'unknown_event';
                        break;
                }

                $dispatch = PaymentEventDispatch::query()->create([
                    'payment_event_id' => $event->id,
                    'payment_intent_id' => $intent instanceof PaymentIntent ? (int) $intent->id : null,
                    'payment_refund_id' => $refund instanceof PaymentRefund ? (int) $refund->id : null,
                    'status' => $dispatchStatus,
                    'attempts' => 0,
                    'last_error_code' => $dispatchCode,
                    'last_error_message' => $dispatchMessage,
                    'next_retry_at' => null,
                    'processed_at' => in_array($dispatchStatus, [
                        PaymentEventDispatch::STATUS_PROCESSED,
                        PaymentEventDispatch::STATUS_IGNORED,
                    ], true) ? now() : null,
                ]);

                return [
                    'dispatch_id' => (int) $dispatch->id,
                    'intent_id' => $needsSettlement && $intent instanceof PaymentIntent ? (int) $intent->id : null,
                    'needs_settlement' => $needsSettlement,
                ];
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                // Duplicate (provider, provider_event_id): idempotent 200.
                return;
            }

            throw $exception;
        }

        if ($outcome['needs_settlement'] && $outcome['intent_id'] !== null) {
            try {
                $this->settlement->settleCapturedIntent((int) $outcome['intent_id'], (int) $outcome['dispatch_id']);
            } catch (Throwable $exception) {
                $this->scheduleDispatchRetry((int) $outcome['dispatch_id'], $exception);
            }
        }
    }

    private function applyRefundEvent(PaymentRefund $refund, WebhookVerificationResult $result): bool
    {
        // Only API-driven requested/processing refunds may transition via
        // webhook; manual_refund_required is resolved by an admin with manual
        // evidence, and succeeded/failed are terminal.
        if (! in_array($refund->status, [PaymentRefund::STATUS_REQUESTED, PaymentRefund::STATUS_PROCESSING], true)) {
            return false;
        }

        if ($result->eventType === PaymentEvent::TYPE_REFUND_SUCCEEDED) {
            $refund->status = PaymentRefund::STATUS_SUCCEEDED;
            $refund->resolution_mode = PaymentRefund::RESOLUTION_API;
            $refund->succeeded_at = now();
            if ($refund->provider_refund_id === null
                && $result->providerRefundId !== null
                && $result->providerRefundId !== '') {
                $refund->provider_refund_id = $result->providerRefundId;
            }
            $refund->last_synced_at = now();
            $refund->save();
            $this->restocks->postPendingForRefund((int) $refund->id);

            return true;
        }

        $refund->status = PaymentRefund::STATUS_FAILED;
        $refund->resolution_mode = null;
        $refund->failure_code = 'provider_refund_failed';
        $refund->failure_message = 'The provider reported that the refund failed.';
        $refund->last_synced_at = now();
        $refund->save();
        $this->restocks->cancelForFailedRefund((int) $refund->id);

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function metadataString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordChannelEvent(PaymentIntent $intent, string $eventType, array $payload): void
    {
        PaymentChannelEvent::query()->create([
            'outlet_id' => $intent->outlet_id,
            'payment_intent_id' => $intent->id,
            'payment_link_id' => $intent->payment_link_id,
            'order_id' => $intent->order_id,
            'event_type' => $eventType,
            'actor_id' => null,
            'payload' => $payload,
        ]);
    }

    private function scheduleDispatchRetry(int $dispatchId, Throwable $exception): void
    {
        try {
            PaymentEventDispatch::query()->whereKey($dispatchId)->update([
                'status' => PaymentEventDispatch::STATUS_RETRY_SCHEDULED,
                'attempts' => DB::raw('attempts + 1'),
                'last_error_code' => 'settlement_retry',
                'last_error_message' => mb_substr($exception->getMessage(), 0, 2000),
                'next_retry_at' => now()->addSeconds(60),
                'updated_at' => now(),
            ]);
        } catch (Throwable) {
            // The safety-net retry-settlement scan still finds the captured
            // intent without a settled order.
        }
    }

    private function findRefundRow(string $provider, ?string $refundKey, ?string $providerRefundId): ?PaymentRefund
    {
        if ($refundKey !== null) {
            $refund = $this->refunds->findByProviderAndRefundKey($provider, $refundKey);

            if ($refund instanceof PaymentRefund) {
                return $refund;
            }
        }

        if ($providerRefundId !== null) {
            return $this->refunds->findByProviderAndProviderRefundId($provider, $providerRefundId);
        }

        return null;
    }

    private function isRefundEvent(string $eventType): bool
    {
        return in_array($eventType, [
            PaymentEvent::TYPE_REFUND_SUCCEEDED,
            PaymentEvent::TYPE_REFUND_FAILED,
        ], true);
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

        $refund = $this->findRefundRow($provider, $refundKey, $providerRefundId);

        if ($refund instanceof PaymentRefund) {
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

        $refund = $this->findRefundRow(
            $provider,
            $result->refundKey ?? $fallbackRefundKey,
            $result->providerRefundId ?? $fallbackProviderRefundId,
        );

        $intent = $refund?->paymentIntent;

        return $intent instanceof PaymentIntent ? $intent : null;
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
