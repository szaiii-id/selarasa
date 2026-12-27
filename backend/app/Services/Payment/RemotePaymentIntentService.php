<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\Payments\RemoteChannelGatewayInterface;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RemoteChargeRequest;
use App\DTOs\Payment\RemoteChargeResult;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PaymentChannelException;
use App\Exceptions\PaymentGatewayValidationException;
use App\Exceptions\PaymentIntentConflictException;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use App\Support\IdempotencyKey;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Public remote payment-channel intent lifecycle (PRD-SR-PAY-003 v1.1):
 * VA / E-Wallet deeplink / online card 3DS linked to an active payment link.
 */
final class RemotePaymentIntentService
{
    public function __construct(
        private readonly RemoteChannelGatewayInterface $gateway,
        private readonly PaymentIntentCaptureService $captures,
        private readonly PaymentIntentSettlementService $settlement,
        private readonly PaymentLinkService $links,
    ) {}

    /**
     * @return array{intent: PaymentIntent, replayed: bool}
     */
    public function initiate(
        PaymentLink $link,
        string $channel,
        ?string $provider,
        string $idempotencyKey,
        ?string $returnUrl = null,
    ): array {
        $key = IdempotencyKey::normalize($idempotencyKey);
        $channel = strtolower(trim($channel));
        $channel = match ($channel) {
            'card' => PaymentIntent::METHOD_CARD_3DS,
            'e_wallet' => PaymentIntent::METHOD_EWALLET,
            default => $channel,
        };
        $provider = $provider !== null && trim($provider) !== '' ? strtolower(trim($provider)) : null;
        $fingerprint = RequestFingerprint::make([
            'payment_link_id' => (int) $link->id,
            'channel' => $channel,
            'provider' => $provider,
            'return_url' => $returnUrl,
        ]);
        $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

        if ($existing instanceof PaymentIntent) {
            return $this->replay($existing, $fingerprint);
        }

        $resolvedProvider = $this->links->assertChannelAvailable($link, $channel, $provider);

        try {
            $intent = DB::transaction(function () use ($link, $channel, $resolvedProvider, $key, $fingerprint): PaymentIntent {
                $outlet = Outlet::query()->whereKey($link->outlet_id)->lockForUpdate()->first();

                if (! $outlet instanceof Outlet || ! $outlet->is_active) {
                    throw PaymentChannelException::linkNotActive();
                }

                $lockedLink = PaymentLink::query()->whereKey($link->id)->lockForUpdate()->first();

                if (! $lockedLink instanceof PaymentLink) {
                    throw PaymentChannelException::linkNotFound();
                }

                if ($lockedLink->status !== PaymentLink::STATUS_ACTIVE || $lockedLink->expires_at->lessThanOrEqualTo(now())) {
                    throw PaymentChannelException::linkNotActive();
                }

                $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

                if ($existing instanceof PaymentIntent) {
                    return $this->replay($existing, $fingerprint)['intent'];
                }

                $order = Order::query()
                    ->where('outlet_id', $outlet->id)
                    ->whereKey((int) $lockedLink->order_id)
                    ->lockForUpdate()
                    ->first();

                if (! $order instanceof Order
                    || $order->status !== Order::STATUS_AWAITING_REMOTE_PAYMENT
                    || ! $order->is_remote_order) {
                    throw PaymentChannelException::orderNotRemote();
                }

                $active = PaymentIntent::query()
                    ->where(function ($query) use ($lockedLink, $order): void {
                        $query->where('payment_link_id', $lockedLink->id)
                            ->orWhere('order_id', $order->id);
                    })
                    ->whereIn('status', [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW])
                    ->lockForUpdate()
                    ->first();

                if ($active instanceof PaymentIntent) {
                    throw PaymentChannelException::activeIntentExists();
                }

                [$gatewayProvider, $profileKey] = $this->gatewayProfile((int) $outlet->id);
                $expirySeconds = $this->expirySeconds($channel, $lockedLink);
                $uuid = (string) Str::uuid();
                $merchantOrderId = $this->merchantOrderId($outlet, $uuid);

                $intent = PaymentIntent::query()->create([
                    'uuid' => $uuid,
                    'outlet_id' => $outlet->id,
                    'cashier_shift_id' => null,
                    'created_by_user_id' => $lockedLink->created_by,
                    'source_type' => PaymentIntent::SOURCE_PAYMENT_LINK,
                    'order_id' => $order->id,
                    'payment_link_id' => $lockedLink->id,
                    'is_shift_bound' => false,
                    'channel_provider' => $channel === PaymentIntent::METHOD_CARD_3DS ? null : $resolvedProvider,
                    'fraud_status' => null,
                    'dispute_status' => 'none',
                    'instruction_payload' => null,
                    'open_bill_id' => null,
                    'open_bill_version' => null,
                    'settled_order_id' => null,
                    'provider' => $gatewayProvider,
                    'credential_profile_key' => $profileKey,
                    'payment_method' => $channel,
                    'merchant_order_id' => $merchantOrderId,
                    'external_payment_id' => null,
                    'qr_string' => null,
                    'qr_image_url' => null,
                    'amount' => (string) $lockedLink->amount,
                    'captured_amount' => null,
                    'snapshot_version' => 1,
                    'pricing_snapshot' => [
                        'snapshot_version' => 1,
                        'order_id' => (int) $order->id,
                        'payment_link_id' => (int) $lockedLink->id,
                        'amount' => (string) $lockedLink->amount,
                        'channel' => $channel,
                        'channel_provider' => $resolvedProvider,
                    ],
                    'cart_snapshot' => null,
                    'open_bill_fingerprint' => null,
                    'idempotency_key' => $key,
                    'request_fingerprint' => $fingerprint,
                    'status' => PaymentIntent::STATUS_PENDING,
                    'settled_after_shift_close' => false,
                    'version' => 0,
                    'expires_at' => now()->addSeconds($expirySeconds),
                ]);

                PaymentChannelEvent::query()->create([
                    'outlet_id' => $outlet->id,
                    'payment_intent_id' => $intent->id,
                    'payment_link_id' => $lockedLink->id,
                    'order_id' => $order->id,
                    'event_type' => PaymentChannelEvent::TYPE_CHANNEL_SELECTED,
                    'actor_id' => null,
                    'payload' => [
                        'payment_method' => $channel,
                        'channel_provider' => $resolvedProvider,
                        'payment_intent_uuid' => $intent->uuid,
                    ],
                ]);

                return $intent;
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existing = PaymentIntent::query()->where('idempotency_key', $key)->first();

                if ($existing instanceof PaymentIntent) {
                    return $this->replay($existing, $fingerprint);
                }

                throw PaymentChannelException::activeIntentExists();
            }

            throw $exception;
        }

        return $this->createProviderCharge($intent, $returnUrl);
    }

    public function show(PaymentLink $link, string $uuid): PaymentIntent
    {
        $intent = $this->scopedIntent($link, $uuid);
        $intent = $this->expireIfDue($intent);

        return $intent;
    }

    public function refresh(PaymentLink $link, string $uuid): PaymentIntent
    {
        $intent = $this->scopedIntent($link, $uuid);

        if (! in_array($intent->status, [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW], true)) {
            return $intent;
        }

        try {
            $result = $this->gateway->fetchStatus($intent->merchant_order_id, $intent->credential_profile_key);
        } catch (Throwable) {
            return $this->expireIfDue($intent);
        }

        $updated = $this->applyGatewayStatus((int) $intent->id, $result);

        return $this->expireIfDue($updated);
    }

    public function cancel(PaymentLink $link, string $uuid): PaymentIntent
    {
        $intent = $this->scopedIntent($link, $uuid);

        if ($intent->status === PaymentIntent::STATUS_CANCELLED) {
            return $intent;
        }

        if (! in_array($intent->status, [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW], true)) {
            throw PaymentIntentConflictException::invalidIntentState();
        }

        try {
            $result = $this->gateway->cancelCharge($intent->merchant_order_id, $intent->credential_profile_key);
        } catch (Throwable) {
            throw PaymentIntentConflictException::invalidIntentState();
        }

        if (in_array($result->status, [
            GatewayStatusResult::STATUS_CAPTURED,
            GatewayStatusResult::STATUS_PENDING_REVIEW,
        ], true)) {
            return $this->applyGatewayStatus((int) $intent->id, $result);
        }

        if (! in_array($result->status, [
            GatewayStatusResult::STATUS_CANCELLED,
            GatewayStatusResult::STATUS_EXPIRED,
            GatewayStatusResult::STATUS_FAILED,
        ], true)) {
            throw PaymentIntentConflictException::invalidIntentState();
        }

        return DB::transaction(function () use ($intent): PaymentIntent {
            $locked = PaymentIntent::query()->whereKey($intent->id)->lockForUpdate()->firstOrFail();
            $this->captures->applyProviderTerminal($locked, PaymentIntent::STATUS_CANCELLED, null, null);
            $locked->last_polled_at = now();
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * Scheduler crash recovery: expire due links, poll pending remote intents
     * and expire locally timed-out intents.
     */
    public function reconcileRemote(): array
    {
        $linksExpired = $this->links->expireDueLinks();
        $cutoff = now()->subSeconds(30);
        $ids = PaymentIntent::query()
            ->where('is_shift_bound', false)
            ->whereIn('status', [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW])
            ->where(function ($query) use ($cutoff): void {
                $query->where('expires_at', '<=', now())
                    ->orWhereNull('last_polled_at')
                    ->orWhere('last_polled_at', '<=', $cutoff);
            })
            ->orderBy('id')
            ->limit(200)
            ->pluck('id')
            ->all();
        $polled = 0;
        $expired = 0;
        $captured = 0;

        foreach ($ids as $id) {
            $intent = PaymentIntent::query()->find((int) $id);

            if (! $intent instanceof PaymentIntent
                || ! in_array($intent->status, [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW], true)) {
                continue;
            }

            $status = null;

            try {
                $status = $this->gateway->fetchStatus($intent->merchant_order_id, $intent->credential_profile_key);
                $polled++;
            } catch (Throwable) {
                $status = null;
            }

            try {
                if ($status !== null) {
                    $updated = $this->applyGatewayStatus((int) $intent->id, $status);

                    if ($updated->status === PaymentIntent::STATUS_CAPTURED || $updated->status === PaymentIntent::STATUS_SETTLED) {
                        $captured++;
                    }

                    $intent = $updated;
                }

                $fresh = $this->expireIfDue($intent);

                if (in_array($intent->status, [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW], true)
                    && in_array($fresh->status, [PaymentIntent::STATUS_EXPIRED, PaymentIntent::STATUS_FAILED], true)) {
                    $expired++;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return [
            'links_expired' => $linksExpired,
            'polled' => $polled,
            'captured' => $captured,
            'expired' => $expired,
        ];
    }

    private function createProviderCharge(PaymentIntent $intent, ?string $returnUrl): array
    {
        $expirySeconds = max(1, (int) $intent->expires_at->getTimestamp() - now()->getTimestamp());
        $request = new RemoteChargeRequest(
            merchantOrderId: $intent->merchant_order_id,
            amount: (string) $intent->amount,
            credentialProfileKey: $intent->credential_profile_key,
            paymentMethod: $intent->payment_method,
            provider: $intent->channel_provider,
            expirySeconds: $expirySeconds,
            returnUrl: $returnUrl,
        );

        try {
            $result = match ($intent->payment_method) {
                PaymentIntent::METHOD_VA => $this->gateway->createVaCharge($request),
                PaymentIntent::METHOD_EWALLET => $this->gateway->createEwalletCharge($request),
                PaymentIntent::METHOD_CARD_3DS => $this->gateway->createSnapCardTransaction($request),
                default => throw new InvalidArgumentException('Unsupported remote payment method.'),
            };

            $this->assertInstructionPayloadSafe($intent->payment_method, $result->instructionPayload);
        } catch (PaymentChannelException $exception) {
            $this->markCreateFailed($intent, 'invalid_gateway_url');

            throw $exception;
        } catch (Throwable $exception) {
            $failureReason = str_contains(strtolower($exception->getMessage()), 'timed out')
                || str_contains(strtolower($exception->getMessage()), 'timeout')
                ? 'provider_create_timeout'
                : 'provider_create_failed';
            $this->markCreateFailed($intent, $failureReason);

            return ['intent' => $intent->fresh(), 'replayed' => false];
        }

        $updated = $this->completeCharge((int) $intent->id, $result);

        return ['intent' => $updated, 'replayed' => false];
    }

    private function completeCharge(int $intentId, RemoteChargeResult $result): PaymentIntent
    {
        return DB::transaction(function () use ($intentId, $result): PaymentIntent {
            $locked = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->firstOrFail();
            $changed = false;

            if ($locked->external_payment_id === null
                && $result->externalPaymentId !== null
                && trim($result->externalPaymentId) !== '') {
                $locked->external_payment_id = trim($result->externalPaymentId);
                $changed = true;
            }

            if ($locked->provider_expires_at === null && $result->providerExpiresAt !== null) {
                $locked->provider_expires_at = Carbon::instance($result->providerExpiresAt)->utc();
                $changed = true;
            }

            if ($locked->instruction_payload === null) {
                $locked->instruction_payload = $result->instructionPayload;
                $changed = true;
            }

            if ($changed) {
                $locked->version = (int) $locked->version + 1;
                $locked->save();
            }

            return $locked;
        });
    }

    private function markCreateFailed(PaymentIntent $intent, string $reason): void
    {
        DB::transaction(function () use ($intent, $reason): void {
            $locked = PaymentIntent::query()->whereKey($intent->id)->lockForUpdate()->first();

            if (! $locked instanceof PaymentIntent || $locked->status !== PaymentIntent::STATUS_PENDING) {
                return;
            }

            $locked->status = PaymentIntent::STATUS_FAILED;
            $locked->failure_reason = $reason;
            $locked->version = (int) $locked->version + 1;
            $locked->save();
        });
    }

    private function applyGatewayStatus(int $intentId, GatewayStatusResult $result): PaymentIntent
    {
        $needsSettlement = false;

        $intent = DB::transaction(function () use ($intentId, $result, &$needsSettlement): ?PaymentIntent {
            $locked = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

            if (! $locked instanceof PaymentIntent) {
                return null;
            }

            $previousStatus = $locked->status;

            if ($result->status === GatewayStatusResult::STATUS_CAPTURED) {
                $outcome = $this->captures->applyCapture(
                    $locked,
                    $result->capturedAmount ?? (string) $locked->amount,
                    $result->externalPaymentId,
                    $result->fraudStatus,
                    $result->maskedCard,
                    $result->cardType,
                    $result->cardBank,
                    $result->approvalCode,
                );

                if ($result->fraudStatus === 'accept') {
                    $this->recordEvent($locked, PaymentChannelEvent::TYPE_FDS_ACCEPTED, [
                        'payment_method' => $locked->payment_method,
                        'fraud_status' => 'accept',
                    ]);
                }

                if ($outcome['action'] === PaymentIntentCaptureService::ACTION_CAPTURE) {
                    $needsSettlement = true;
                }
            } elseif ($result->status === GatewayStatusResult::STATUS_PENDING_REVIEW) {
                $review = $this->captures->applyCaptureReview(
                    $locked,
                    $result->externalPaymentId,
                    $result->maskedCard,
                    $result->cardType,
                    $result->cardBank,
                    $result->approvalCode,
                );

                if ($review['action'] === PaymentIntentCaptureService::ACTION_REVIEW) {
                    $this->recordEvent($locked, PaymentChannelEvent::TYPE_FDS_CHALLENGE, [
                        'payment_method' => $locked->payment_method,
                        'fraud_status' => 'challenge',
                    ]);
                }
            } elseif (in_array($result->status, [
                GatewayStatusResult::STATUS_EXPIRED,
                GatewayStatusResult::STATUS_FAILED,
                GatewayStatusResult::STATUS_CANCELLED,
            ], true)) {
                $target = match ($result->status) {
                    GatewayStatusResult::STATUS_EXPIRED => PaymentIntent::STATUS_EXPIRED,
                    GatewayStatusResult::STATUS_CANCELLED => PaymentIntent::STATUS_CANCELLED,
                    default => PaymentIntent::STATUS_FAILED,
                };
                $this->captures->applyProviderTerminal(
                    $locked,
                    $target,
                    $result->failureReason,
                    null,
                    $result->fraudStatus,
                );

                if ($previousStatus === PaymentIntent::STATUS_PENDING_REVIEW && $result->fraudStatus === 'deny') {
                    $this->recordEvent($locked, PaymentChannelEvent::TYPE_FDS_DENIED, [
                        'payment_method' => $locked->payment_method,
                        'fraud_status' => 'deny',
                    ]);
                }
            }

            $locked->last_polled_at = now();
            $locked->save();

            return $locked->fresh();
        });

        if (! $intent instanceof PaymentIntent) {
            return PaymentIntent::query()->findOrFail($intentId);
        }

        if ($needsSettlement) {
            $this->settlement->settleCapturedIntent((int) $intent->id);
        }

        return PaymentIntent::query()->findOrFail($intentId);
    }

    private function expireIfDue(PaymentIntent $intent): PaymentIntent
    {
        if (! in_array($intent->status, [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW], true)) {
            return $intent;
        }

        $effective = $intent->provider_expires_at !== null && $intent->provider_expires_at->lessThan($intent->expires_at)
            ? $intent->provider_expires_at
            : $intent->expires_at;

        if ($intent->status === PaymentIntent::STATUS_PENDING && $intent->provider_expires_at === null) {
            $effective = $intent->expires_at;
        }

        if ($effective->isFuture()) {
            return $intent;
        }

        return DB::transaction(function () use ($intent): PaymentIntent {
            $locked = PaymentIntent::query()->whereKey($intent->id)->lockForUpdate()->first();

            if (! $locked instanceof PaymentIntent
                || ! in_array($locked->status, [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW], true)) {
                return $locked ?? $intent;
            }

            $this->captures->applyProviderTerminal($locked, PaymentIntent::STATUS_EXPIRED, 'remote_expired');
            $locked->last_polled_at = now();
            $locked->save();

            return $locked->fresh();
        });
    }

    private function scopedIntent(PaymentLink $link, string $uuid): PaymentIntent
    {
        $intent = PaymentIntent::query()
            ->where('outlet_id', $link->outlet_id)
            ->where('payment_link_id', $link->id)
            ->where('uuid', $uuid)
            ->first();

        if (! $intent instanceof PaymentIntent) {
            throw (new ModelNotFoundException)->setModel(PaymentIntent::class, [$uuid]);
        }

        return $intent;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function gatewayProfile(int $outletId): array
    {
        $settings = OutletPaymentSetting::query()->where('outlet_id', $outletId)->first();

        if (! $settings instanceof OutletPaymentSetting || ! $settings->gateway_enabled) {
            throw PaymentChannelException::channelDisabled('gateway');
        }

        $provider = (string) ($settings->gateway_provider ?? '');
        $profileKey = (string) ($settings->credential_profile_key ?? '');
        $profiles = config('payments.profiles');
        $profile = is_array($profiles) ? ($profiles[$profileKey] ?? null) : null;

        if ($provider === ''
            || $profileKey === ''
            || ! is_array($profile)
            || ($profile['provider'] ?? null) !== $provider) {
            throw PaymentChannelException::channelDisabled('gateway');
        }

        if ($provider === 'sandbox' && app()->isProduction()) {
            throw PaymentGatewayValidationException::sandboxForbiddenInProduction();
        }

        return [$provider, $profileKey];
    }

    private function expirySeconds(string $channel, PaymentLink $link): int
    {
        $minutes = match ($channel) {
            PaymentIntent::METHOD_VA => (int) config('payments.channels.va_expiry_minutes', 1440),
            PaymentIntent::METHOD_EWALLET => (int) config('payments.channels.ewallet_expiry_minutes', 15),
            PaymentIntent::METHOD_CARD_3DS => (int) config('payments.channels.card_expiry_minutes', 60),
            default => 15,
        };
        $channelExpiry = now()->addMinutes(max(1, $minutes));
        $linkExpiry = $link->expires_at;

        return max(1, (int) min($channelExpiry->getTimestamp(), $linkExpiry->getTimestamp()) - now()->getTimestamp());
    }

    private function merchantOrderId(Outlet $outlet, string $uuid): string
    {
        $short = strtoupper(substr(str_replace('-', '', $uuid), 0, 12));
        $code = preg_replace('/[^A-Za-z0-9._~-]/', '-', strtoupper((string) $outlet->code)) ?? '';
        $prefix = 'SR-'.$code.'-R';
        $maxPrefixLength = max(1, 50 - strlen($short));

        return substr($prefix, 0, $maxPrefixLength).$short;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertInstructionPayloadSafe(string $method, array $payload): void
    {
        $allowedHosts = array_map('strtolower', (array) config('payments.channels.allowed_redirect_hosts', []));
        $allowedSchemes = array_map('strtolower', (array) config('payments.channels.allowed_deeplink_schemes', []));

        foreach (['pan', 'card_number', 'cvv', 'cvc', 'expiry', 'expiry_month', 'expiry_year'] as $forbidden) {
            if (array_key_exists($forbidden, $payload)) {
                throw PaymentChannelException::invalidGatewayUrl();
            }
        }

        foreach (['deeplink_url', 'qr_url', 'redirect_url'] as $key) {
            if (! array_key_exists($key, $payload) || $payload[$key] === null) {
                continue;
            }

            if (! is_string($payload[$key]) || trim($payload[$key]) === '') {
                throw PaymentChannelException::invalidGatewayUrl();
            }

            $parts = parse_url(trim($payload[$key]));

            if (! is_array($parts) || ! isset($parts['scheme'])) {
                throw PaymentChannelException::invalidGatewayUrl();
            }

            $scheme = strtolower((string) $parts['scheme']);

            if (! in_array($scheme, $allowedSchemes, true)) {
                throw PaymentChannelException::invalidGatewayUrl();
            }

            if (in_array($scheme, ['http', 'https'], true)) {
                $host = strtolower((string) ($parts['host'] ?? ''));

                if ($host === '' || ! in_array($host, $allowedHosts, true)) {
                    throw PaymentChannelException::invalidGatewayUrl();
                }

                if ($scheme === 'http' && app()->isProduction()) {
                    throw PaymentChannelException::invalidGatewayUrl();
                }
            } elseif ($method !== PaymentIntent::METHOD_EWALLET || $key !== 'deeplink_url') {
                throw PaymentChannelException::invalidGatewayUrl();
            }
        }
    }

    /**
     * @return array{intent: PaymentIntent, replayed: bool}
     */
    private function replay(PaymentIntent $existing, string $fingerprint): array
    {
        if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        return ['intent' => $existing, 'replayed' => true];
    }

    private function recordEvent(PaymentIntent $intent, string $eventType, array $payload): void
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
}
