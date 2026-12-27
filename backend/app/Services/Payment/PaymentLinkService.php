<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Order\CheckoutOrderItemData;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PaymentChannelException;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use App\Models\User;
use App\Services\Order\OrderCheckoutService;
use App\Support\IdempotencyKey;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Off-shift remote payment links (PRD-SR-PAY-003 v1.1).
 *
 * Only the SHA-256 hash of the public token is stored; the plaintext token
 * is returned once at creation/reissue and can never be recovered later.
 */
final class PaymentLinkService
{
    private const CHANNELS = [
        PaymentLink::CHANNEL_VA,
        PaymentLink::CHANNEL_EWALLET,
        PaymentLink::CHANNEL_CARD_3DS,
    ];

    public function __construct(
        private readonly OrderCheckoutService $checkout,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{link: PaymentLink, token: ?string, public_url: ?string, replayed: bool}
     */
    public function create(int $outletId, array $data, User $actor): array
    {
        $key = IdempotencyKey::normalize((string) ($data['idempotency_key'] ?? ''));
        $fingerprint = $this->fingerprint($outletId, $data, (string) $actor->getAuthIdentifier());

        $existingOrder = Order::query()->where('idempotency_key', $key)->first();

        if ($existingOrder instanceof Order) {
            return $this->replay($existingOrder, $fingerprint);
        }

        try {
            $result = DB::transaction(function () use ($outletId, $data, $actor, $key, $fingerprint): array {
                $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->first();

                if (! $outlet instanceof Outlet) {
                    throw (new ModelNotFoundException)->setModel(Outlet::class, [$outletId]);
                }

                if (! $outlet->is_active) {
                    abort(409, 'outlet_inactive');
                }

                $existingOrder = Order::query()->where('idempotency_key', $key)->first();

                if ($existingOrder instanceof Order) {
                    return $this->replay($existingOrder, $fingerprint);
                }

                $itemDtos = array_map(
                    static fn (array $item): CheckoutOrderItemData => CheckoutOrderItemData::fromArray($item),
                    array_values(is_array($data['items'] ?? null) ? $data['items'] : []),
                );
                $allowedChannels = $this->normalizeChannels($data['allowed_channels'] ?? null);
                $fulfillmentMode = (string) ($data['fulfillment_mode'] ?? PaymentLink::FULFILLMENT_PREORDER);
                $suppressKds = array_key_exists('suppress_kds', $data)
                    ? (bool) $data['suppress_kds']
                    : $fulfillmentMode === PaymentLink::FULFILLMENT_PREORDER;
                $ttlMinutes = (int) ($data['ttl_minutes'] ?? $data['expires_in_minutes'] ?? config('payments.channels.link_default_ttl_minutes', 1440));
                $ttlMinutes = max(1, min(10080, $ttlMinutes));

                $created = $this->checkout->createRemoteAwaitingOrder(
                    $outlet,
                    (int) $data['sales_channel_id'],
                    $itemDtos,
                    isset($data['expected_grand_total']) ? (string) $data['expected_grand_total'] : null,
                    isset($data['customer_note']) && trim((string) $data['customer_note']) !== ''
                        ? trim((string) $data['customer_note'])
                        : null,
                    $key,
                    $fingerprint,
                    $actor,
                    $suppressKds,
                );

                $order = $created['order'];
                $token = bin2hex(random_bytes(32));

                $link = PaymentLink::query()->create([
                    'outlet_id' => $outlet->id,
                    'order_id' => $order->id,
                    'token_hash' => hash('sha256', $token),
                    'status' => PaymentLink::STATUS_ACTIVE,
                    'amount' => (string) $order->grand_total,
                    'allowed_channels' => $allowedChannels,
                    'customer_label' => isset($data['customer_label']) && trim((string) $data['customer_label']) !== ''
                        ? mb_substr(trim((string) $data['customer_label']), 0, 120)
                        : null,
                    'fulfillment_mode' => $fulfillmentMode,
                    'expires_at' => now()->addMinutes($ttlMinutes),
                    'created_by' => (string) $actor->getAuthIdentifier(),
                ]);

                $this->recordEvent($link, 'link_created', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'allowed_channels' => $allowedChannels,
                    'fulfillment_mode' => $fulfillmentMode,
                    'suppress_kds' => $suppressKds,
                    'expires_at' => $link->expires_at->toIso8601String(),
                ], (string) $actor->getAuthIdentifier());

                return [
                    'link' => $link->load(['order.items', 'outlet']),
                    'token' => $token,
                    'public_url' => $this->publicUrl($token),
                    'replayed' => false,
                ];
            });
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existingOrder = Order::query()->where('idempotency_key', $key)->first();

                if ($existingOrder instanceof Order) {
                    return $this->replay($existingOrder, $fingerprint);
                }
            }

            throw $exception;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{link: PaymentLink, token: string, public_url: string}
     */
    public function reissue(int $outletId, int $linkId, array $data, User $actor): array
    {
        return DB::transaction(function () use ($outletId, $linkId, $data, $actor): array {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();

            $existing = PaymentLink::query()
                ->where('outlet_id', $outletId)
                ->whereKey($linkId)
                ->lockForUpdate()
                ->first();

            if (! $existing instanceof PaymentLink) {
                throw PaymentChannelException::linkNotFound();
            }

            if ($this->findPendingReviewIntent($existing) !== null) {
                throw PaymentChannelException::linkHasPendingReviewIntent();
            }

            if ($this->findCapturedSettlementIntent($existing) !== null) {
                throw PaymentChannelException::linkHasCapturedIntent();
            }

            if ($existing->status === PaymentLink::STATUS_ACTIVE) {
                if ($existing->expires_at->isFuture()) {
                    throw PaymentChannelException::activeLinkExists();
                }

                $existing->status = PaymentLink::STATUS_EXPIRED;
                $existing->save();

                PaymentIntent::query()
                    ->where('payment_link_id', $existing->id)
                    ->where('status', PaymentIntent::STATUS_PENDING)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->each(function (PaymentIntent $intent): void {
                        $intent->status = PaymentIntent::STATUS_EXPIRED;
                        $intent->failure_reason = 'link_expired';
                        $intent->version = (int) $intent->version + 1;
                        $intent->save();
                    });

                $this->recordEvent($existing, 'link_expired', [
                    'expired_at' => $existing->expires_at->toIso8601String(),
                ]);
            }

            if ($existing->status === PaymentLink::STATUS_PAID) {
                throw PaymentChannelException::linkAlreadyPaid();
            }

            if ($existing->status !== PaymentLink::STATUS_EXPIRED) {
                throw PaymentChannelException::linkNotReissuable();
            }

            $order = Order::query()
                ->where('outlet_id', $outletId)
                ->whereKey((int) $existing->order_id)
                ->lockForUpdate()
                ->first();

            if (! $order instanceof Order || $order->status !== Order::STATUS_AWAITING_REMOTE_PAYMENT) {
                throw PaymentChannelException::orderNotRemote();
            }

            $allowedChannels = array_key_exists('allowed_channels', $data)
                ? $this->normalizeChannels($data['allowed_channels'])
                : $this->normalizeStoredChannels($existing->allowed_channels);
            $ttlMinutes = (int) ($data['ttl_minutes'] ?? $data['expires_in_minutes'] ?? config('payments.channels.link_default_ttl_minutes', 1440));
            $ttlMinutes = max(1, min(10080, $ttlMinutes));
            $token = bin2hex(random_bytes(32));

            $link = PaymentLink::query()->create([
                'outlet_id' => $outletId,
                'order_id' => $order->id,
                'token_hash' => hash('sha256', $token),
                'status' => PaymentLink::STATUS_ACTIVE,
                'amount' => (string) $order->grand_total,
                'allowed_channels' => $allowedChannels,
                'customer_label' => array_key_exists('customer_label', $data)
                    ? (trim((string) $data['customer_label']) !== '' ? mb_substr(trim((string) $data['customer_label']), 0, 120) : null)
                    : $existing->customer_label,
                'fulfillment_mode' => $existing->fulfillment_mode,
                'expires_at' => now()->addMinutes($ttlMinutes),
                'created_by' => (string) $actor->getAuthIdentifier(),
            ]);

            $this->recordEvent($link, 'link_reissued', [
                'previous_link_id' => $existing->id,
                'allowed_channels' => $allowedChannels,
                'expires_at' => $link->expires_at->toIso8601String(),
            ], (string) $actor->getAuthIdentifier());

            return [
                'link' => $link->load(['order.items', 'outlet']),
                'token' => $token,
                'public_url' => $this->publicUrl($token),
            ];
        });
    }

    public function cancel(int $outletId, int $linkId, ?string $reason, User $actor): PaymentLink
    {
        $reason = trim((string) $reason);
        $reason = $reason !== '' ? mb_substr($reason, 0, 255) : 'Dibatalkan oleh staf';

        return DB::transaction(function () use ($outletId, $linkId, $reason, $actor): PaymentLink {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();

            $link = PaymentLink::query()
                ->where('outlet_id', $outletId)
                ->whereKey($linkId)
                ->lockForUpdate()
                ->first();

            if (! $link instanceof PaymentLink) {
                throw PaymentChannelException::linkNotFound();
            }

            if ($this->findPendingReviewIntent($link) !== null) {
                throw PaymentChannelException::linkHasPendingReviewIntent();
            }

            if ($link->status === PaymentLink::STATUS_CANCELLED) {
                return $link;
            }

            if ($link->status === PaymentLink::STATUS_PAID) {
                throw PaymentChannelException::linkAlreadyPaid();
            }

            if ($link->status === PaymentLink::STATUS_ACTIVE && $link->expires_at->isPast()) {
                $link->status = PaymentLink::STATUS_EXPIRED;
                $link->save();

                PaymentIntent::query()
                    ->where('payment_link_id', $link->id)
                    ->where('status', PaymentIntent::STATUS_PENDING)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->each(function (PaymentIntent $intent): void {
                        $intent->status = PaymentIntent::STATUS_EXPIRED;
                        $intent->failure_reason = 'link_expired';
                        $intent->version = (int) $intent->version + 1;
                        $intent->save();
                    });

                $this->recordEvent($link, 'link_expired', [
                    'expired_at' => $link->expires_at->toIso8601String(),
                ]);
            }

            if ($link->status === PaymentLink::STATUS_EXPIRED) {
                throw PaymentChannelException::linkExpiredCannotCancel();
            }

            $order = Order::query()
                ->where('outlet_id', $outletId)
                ->whereKey((int) $link->order_id)
                ->lockForUpdate()
                ->first();

            $now = now();

            PaymentIntent::query()
                ->where('payment_link_id', $link->id)
                ->where('status', PaymentIntent::STATUS_PENDING)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(function (PaymentIntent $intent) use ($actor, $now): void {
                    $intent->status = PaymentIntent::STATUS_CANCELLED;
                    $intent->failure_reason = 'link_cancelled';
                    $intent->cancelled_at = $now;
                    $intent->cancelled_by_user_id = (string) $actor->getAuthIdentifier();
                    $intent->version = (int) $intent->version + 1;
                    $intent->save();
                });

            $link->status = PaymentLink::STATUS_CANCELLED;
            $link->cancelled_at = $now;
            $link->cancel_reason = $reason;
            $link->cancelled_by = (string) $actor->getAuthIdentifier();
            $link->save();

            if ($order instanceof Order && $order->status === Order::STATUS_AWAITING_REMOTE_PAYMENT) {
                $order->update([
                    'status' => Order::STATUS_CANCELLED,
                    'cancelled_at' => $now,
                    'cancel_reason' => $reason,
                    'version' => (int) $order->version + 1,
                ]);
            }

            $this->recordEvent($link, 'link_cancelled', [
                'reason' => $reason,
            ], (string) $actor->getAuthIdentifier());

            return $link->fresh()->load(['order.items', 'outlet']);
        });
    }

    /**
     * Lazily expire a single link; returns the current (possibly expired) link.
     */
    public function lazyExpire(PaymentLink $link): PaymentLink
    {
        if ($link->status !== PaymentLink::STATUS_ACTIVE || $link->expires_at->isFuture()) {
            return $link;
        }

        return DB::transaction(function () use ($link): PaymentLink {
            $locked = PaymentLink::query()->whereKey($link->id)->lockForUpdate()->first();

            if (! $locked instanceof PaymentLink
                || $locked->status !== PaymentLink::STATUS_ACTIVE
                || $locked->expires_at->isFuture()) {
                return $locked ?? $link;
            }

            $activeIntents = PaymentIntent::query()
                ->where(function ($query) use ($locked): void {
                    $query->where('payment_link_id', $locked->id)
                        ->orWhere('order_id', $locked->order_id);
                })
                ->whereIn('status', [PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($activeIntents->contains(
                static fn (PaymentIntent $intent): bool => $intent->status === PaymentIntent::STATUS_PENDING_REVIEW,
            )) {
                return $locked;
            }

            $locked->status = PaymentLink::STATUS_EXPIRED;
            $locked->save();

            foreach ($activeIntents as $intent) {
                $intent->status = PaymentIntent::STATUS_EXPIRED;
                $intent->failure_reason = 'link_expired';
                $intent->version = (int) $intent->version + 1;
                $intent->save();
            }

            $this->recordEvent($locked, 'link_expired', [
                'expired_at' => $locked->expires_at->toIso8601String(),
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Scheduler sweep for active links past their expiry.
     */
    public function expireDueLinks(): int
    {
        $ids = PaymentLink::query()
            ->where('status', PaymentLink::STATUS_ACTIVE)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->pluck('id')
            ->all();
        $count = 0;

        foreach ($ids as $id) {
            $link = PaymentLink::query()->find((int) $id);

            if (! $link instanceof PaymentLink) {
                continue;
            }

            $result = $this->lazyExpire($link);

            if ($result->status === PaymentLink::STATUS_EXPIRED) {
                $count++;
            }
        }

        return $count;
    }

    public function findByToken(string $token): PaymentLink
    {
        $hash = hash('sha256', trim($token));
        $link = PaymentLink::query()->where('token_hash', $hash)->first();

        if (! $link instanceof PaymentLink) {
            throw PaymentChannelException::linkNotFound();
        }

        return $link;
    }

    /**
     * @return array{va: array{enabled: bool, providers: list<array{code: string, label: string}>}, ewallet: array{enabled: bool, providers: list<array{code: string, label: string}>}, card_3ds: array{enabled: bool}}
     */
    public function channelCatalog(): array
    {
        $channels = config('payments.channels');

        return [
            PaymentLink::CHANNEL_VA => [
                'enabled' => (bool) ($channels['va_enabled'] ?? false),
                'providers' => array_map(
                    static fn (string $bank): array => ['code' => $bank, 'label' => strtoupper($bank)],
                    (array) ($channels['va_banks'] ?? []),
                ),
            ],
            PaymentLink::CHANNEL_EWALLET => [
                'enabled' => (bool) ($channels['ewallet_enabled'] ?? false),
                'providers' => array_map(
                    static fn (string $provider): array => ['code' => $provider, 'label' => strtoupper($provider)],
                    (array) ($channels['ewallet_providers'] ?? []),
                ),
            ],
            PaymentLink::CHANNEL_CARD_3DS => [
                'enabled' => (bool) ($channels['card_3ds_enabled'] ?? false),
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function availableChannelsForLink(PaymentLink $link): array
    {
        $catalog = $this->channelCatalog();
        $available = [];

        foreach ($this->normalizeStoredChannels($link->allowed_channels, false) as $channel) {
            $entry = $catalog[$channel] ?? null;

            if (! is_array($entry) || ! $entry['enabled']) {
                continue;
            }

            if ($channel === PaymentLink::CHANNEL_CARD_3DS) {
                $available[] = ['method' => $channel, 'providers' => []];

                continue;
            }

            $available[] = [
                'method' => $channel,
                'providers' => $entry['providers'] ?? [],
            ];
        }

        return $available;
    }

    /**
     * Channel codes currently allowed for a link and enabled by feature flags.
     *
     * @return list<string>
     */
    public function visibleAllowedChannels(PaymentLink $link): array
    {
        $catalog = $this->channelCatalog();
        $visible = [];

        foreach ($this->normalizeStoredChannels($link->allowed_channels, false) as $channel) {
            $entry = $catalog[$channel] ?? null;

            if (is_array($entry) && (bool) $entry['enabled']) {
                $visible[] = $channel;
            }
        }

        return $visible;
    }

    public function assertChannelAvailable(PaymentLink $link, string $channel, ?string $provider): ?string
    {
        $channel = strtolower(trim($channel));
        $catalog = $this->channelCatalog();

        if (! in_array($channel, self::CHANNELS, true)) {
            throw PaymentChannelException::invalidChannel();
        }

        if (! in_array($channel, $this->normalizeStoredChannels($link->allowed_channels, false), true)) {
            throw PaymentChannelException::invalidChannel('This channel is not allowed for the payment link.');
        }

        if (! (bool) $catalog[$channel]['enabled']) {
            throw PaymentChannelException::channelDisabled($channel);
        }

        $provider = $provider !== null ? strtolower(trim($provider)) : null;

        if ($channel === PaymentLink::CHANNEL_CARD_3DS) {
            return null;
        }

        $providers = $channel === PaymentLink::CHANNEL_VA
            ? (array) config('payments.channels.va_banks', [])
            : (array) config('payments.channels.ewallet_providers', []);

        if ($provider === null || $provider === '') {
            $provider = (string) ($providers[0] ?? '');
        }

        if (! in_array($provider, $providers, true)) {
            throw PaymentChannelException::invalidChannel('The selected provider is not available for this channel.');
        }

        return $provider;
    }

    public function publicUrl(string $token): string
    {
        $base = (string) config('payments.channels.link_public_base_url', '');

        if (trim($base) === '') {
            $base = (string) config('app.frontend_pos_url', config('app.url', 'http://localhost'));
        }

        return rtrim(trim($base), '/').'/pay/'.rawurlencode($token);
    }

    public function recordEvent(
        PaymentLink $link,
        string $eventType,
        array $payload = [],
        ?string $actorId = null,
        ?PaymentIntent $intent = null,
    ): PaymentChannelEvent {
        return PaymentChannelEvent::query()->create([
            'outlet_id' => $link->outlet_id,
            'payment_intent_id' => $intent?->id,
            'payment_link_id' => $link->id,
            'order_id' => $link->order_id,
            'event_type' => $eventType,
            'actor_id' => $actorId,
            'payload' => $payload,
        ]);
    }

    private function findPendingReviewIntent(PaymentLink $link): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->where(function ($query) use ($link): void {
                $query->where('payment_link_id', $link->id)
                    ->orWhere('order_id', $link->order_id);
            })
            ->where('status', PaymentIntent::STATUS_PENDING_REVIEW)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    private function findCapturedSettlementIntent(PaymentLink $link): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->where(function ($query) use ($link): void {
                $query->where('payment_link_id', $link->id)
                    ->orWhere('order_id', $link->order_id);
            })
            ->whereIn('status', [PaymentIntent::STATUS_CAPTURED, PaymentIntent::STATUS_CAPTURED_UNSETTLED])
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    private function replay(Order $existingOrder, string $fingerprint): array
    {
        if (! hash_equals((string) $existingOrder->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        $link = PaymentLink::query()
            ->where('order_id', $existingOrder->id)
            ->orderByDesc('id')
            ->first();

        if (! $link instanceof PaymentLink) {
            throw PaymentChannelException::linkNotFound();
        }

        return [
            'link' => $link->load(['order.items', 'outlet']),
            'token' => null,
            'public_url' => null,
            'replayed' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fingerprint(int $outletId, array $data, string $actorId): string
    {
        $items = [];

        foreach ((array) ($data['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = [
                'variant_id' => (int) ($item['variant_id'] ?? 0),
                'quantity' => (int) ($item['quantity'] ?? 0),
                'selected_option_ids' => array_map('intval', (array) ($item['selected_option_ids'] ?? [])),
                'notes' => isset($item['notes']) ? trim((string) $item['notes']) : null,
            ];
        }

        $channels = array_key_exists('allowed_channels', $data)
            ? array_values(array_map('strval', (array) $data['allowed_channels']))
            : null;

        return RequestFingerprint::make([
            'outlet_id' => $outletId,
            'actor_user_id' => $actorId,
            'sales_channel_id' => (int) ($data['sales_channel_id'] ?? 0),
            'expected_grand_total' => isset($data['expected_grand_total'])
                ? (string) $data['expected_grand_total']
                : null,
            'customer_note' => isset($data['customer_note']) ? trim((string) $data['customer_note']) : null,
            'customer_label' => isset($data['customer_label']) ? trim((string) $data['customer_label']) : null,
            'fulfillment_mode' => (string) ($data['fulfillment_mode'] ?? PaymentLink::FULFILLMENT_PREORDER),
            'suppress_kds' => array_key_exists('suppress_kds', $data) ? (bool) $data['suppress_kds'] : null,
            'ttl_minutes' => (int) ($data['ttl_minutes'] ?? $data['expires_in_minutes'] ?? 0),
            'allowed_channels' => $channels,
            'items' => $items,
        ]);
    }

    /**
     * @return list<string>
     */
    private function normalizeChannels(mixed $raw): array
    {
        $channels = $raw === null || $raw === []
            ? $this->enabledChannels()
            : $this->normalizeStoredChannels($raw);

        if ($channels === []) {
            throw PaymentChannelException::channelDisabled('remote');
        }

        foreach ($channels as $channel) {
            if (! (bool) config('payments.channels.'.($channel === PaymentLink::CHANNEL_CARD_3DS ? 'card_3ds' : $channel).'_enabled', false)) {
                throw PaymentChannelException::channelDisabled($channel);
            }
        }

        return $channels;
    }

    /**
     * @return list<string>
     */
    private function enabledChannels(): array
    {
        $channels = [];

        if ((bool) config('payments.channels.va_enabled', false)) {
            $channels[] = PaymentLink::CHANNEL_VA;
        }

        if ((bool) config('payments.channels.ewallet_enabled', false)) {
            $channels[] = PaymentLink::CHANNEL_EWALLET;
        }

        if ((bool) config('payments.channels.card_3ds_enabled', false)) {
            $channels[] = PaymentLink::CHANNEL_CARD_3DS;
        }

        return $channels;
    }

    /**
     * @return list<string>
     */
    private function normalizeStoredChannels(mixed $raw, bool $strict = true): array
    {
        $channels = [];
        $values = is_array($raw) ? $raw : [$raw];

        foreach ($values as $value) {
            if (! is_string($value)) {
                if ($strict) {
                    throw ValidationException::withMessages([
                        'allowed_channels' => ['Each allowed channel must be va, ewallet, or card_3ds.'],
                    ]);
                }

                continue;
            }

            $normalized = strtolower(trim($value));

            if ($normalized === 'card') {
                $normalized = PaymentLink::CHANNEL_CARD_3DS;
            } elseif ($normalized === 'ewallet' || $normalized === 'e_wallet') {
                $normalized = PaymentLink::CHANNEL_EWALLET;
            }

            if (! in_array($normalized, self::CHANNELS, true)) {
                if ($strict) {
                    throw ValidationException::withMessages([
                        'allowed_channels' => ['Each allowed channel must be va, ewallet, or card_3ds.'],
                    ]);
                }

                continue;
            }

            if (! in_array($normalized, $channels, true)) {
                $channels[] = $normalized;
            }
        }

        return $channels;
    }
}
