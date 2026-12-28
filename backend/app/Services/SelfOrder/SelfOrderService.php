<?php

declare(strict_types=1);

namespace App\Services\SelfOrder;

use App\DTOs\Order\OrderPricingResult;
use App\Exceptions\SelfOrderException;
use App\Models\CashierShift;
use App\Models\DiningTable;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\OpenBill;
use App\Models\Order;
use App\Models\OutletDiningSetting;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletSelfOrderSetting;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentIntent;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\SelfOrderEvent;
use App\Models\SelfOrderRequest;
use App\Models\TableQrToken;
use App\Services\Dining\DiningReservationService;
use App\Services\Dining\OpenBillInsufficientStockException;
use App\Services\Order\OrderPricingService;
use App\Support\BcMath;
use App\Support\RequestFingerprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class SelfOrderService
{
    public function __construct(
        private readonly OrderPricingService $pricing,
        private readonly DiningReservationService $reservations,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function menu(TableQrToken $qr): array
    {
        $this->assertFeatureEnabled($qr);
        $outlet = $qr->outlet;
        $table = $qr->diningTable;
        if ($outlet === null || $table === null) {
            throw SelfOrderException::tableNotFound();
        }
        $setting = $this->setting((int) $qr->outlet_id);
        $acceptance = $this->acceptance((int) $qr->dining_table_id, (int) $qr->outlet_id, $setting);
        $channelId = $setting->self_order_sales_channel_id;

        return [
            'outlet' => ['display_name' => (string) $outlet->name],
            'table_label' => (string) ($table->name ?: $table->code),
            'is_accepting_orders' => (bool) $acceptance['ok'],
            'unavailable_reason' => $acceptance['reason'],
            'categories' => $this->categories($channelId),
            'products' => $this->products((int) $qr->outlet_id, $channelId),
            'pricing' => $this->pricingConfig((int) $qr->outlet_id, $channelId),
        ];
    }

    /**
     * Public page bootstrap without the full menu.
     *
     * @return array<string, mixed>
     */
    public function info(TableQrToken $qr): array
    {
        $this->assertFeatureEnabled($qr);
        $outlet = $qr->outlet;
        $table = $qr->diningTable;
        if ($outlet === null || $table === null) {
            throw SelfOrderException::tableNotFound();
        }
        $setting = $this->setting((int) $qr->outlet_id);
        $acceptance = $this->acceptance((int) $qr->dining_table_id, (int) $qr->outlet_id, $setting);

        return [
            'outlet' => ['display_name' => (string) $outlet->name],
            'table_label' => (string) ($table->name ?: $table->code),
            'is_accepting_orders' => (bool) $acceptance['ok'],
            'unavailable_reason' => $acceptance['reason'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function quote(TableQrToken $qr, array $data): array
    {
        $this->assertFeatureEnabled($qr);
        $setting = $this->setting((int) $qr->outlet_id);
        $channel = $this->resolveChannel($setting);

        $resolved = $this->resolveItems((int) $qr->outlet_id, (int) $channel->sales_channel_id, $setting, $data);

        return [
            'pricing' => $this->pricingPayload($resolved['pricing']),
            'items' => $resolved['public_items'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{request: SelfOrderRequest, tracking_token: ?string, replayed: bool}
     */
    public function submit(TableQrToken $qr, array $data, string $idempotencyKey): array
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 64) {
            throw SelfOrderException::unprocessable('idempotency_key_invalid', 'Idempotency-Key wajib diisi (maksimal 64 karakter).');
        }

        $payloadHash = RequestFingerprint::make($data);
        $existing = SelfOrderRequest::query()
            ->where('table_qr_token_id', $qr->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $this->replay($existing, $payloadHash);
        }

        $this->assertFeatureEnabled($qr);
        $setting = $this->setting((int) $qr->outlet_id);
        $acceptance = $this->acceptance((int) $qr->dining_table_id, (int) $qr->outlet_id, $setting, true);
        if (! $acceptance['ok']) {
            throw SelfOrderException::conflict((string) $acceptance['code'], (string) $acceptance['reason']);
        }

        $channel = $this->resolveChannel($setting);
        $resolved = $this->resolveItems((int) $qr->outlet_id, (int) $channel->sales_channel_id, $setting, $data);
        $expectedTotal = BcMath::round((string) ($data['expected_total'] ?? '0'), BcMath::MONEY_SCALE);
        if (bccomp($expectedTotal, $resolved['pricing']->grandTotal, BcMath::MONEY_SCALE) !== 0) {
            $this->recordEvent((int) $qr->outlet_id, (int) $qr->dining_table_id, (int) $qr->id, null, 'price_changed_rejected');
            throw SelfOrderException::conflict('price_changed', 'Harga menu telah berubah. Silakan konfirmasi harga terbaru.', [
                'pricing' => $this->pricingPayload($resolved['pricing']),
                'items' => $resolved['public_items'],
            ]);
        }

        $this->assertStock((int) $qr->outlet_id, $resolved['stock_required']);

        try {
            $result = DB::transaction(function () use ($qr, $data, $idempotencyKey, $payloadHash, $resolved, $setting, $channel): array {
                $table = DiningTable::query()
                    ->where('outlet_id', $qr->outlet_id)
                    ->whereKey($qr->dining_table_id)
                    ->lockForUpdate()
                    ->first();

                if ($table === null || ! $table->is_active) {
                    throw SelfOrderException::tableNotFound();
                }

                $duplicate = SelfOrderRequest::query()
                    ->where('table_qr_token_id', $qr->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($duplicate !== null) {
                    if (! hash_equals((string) $duplicate->request_payload_hash, $payloadHash)) {
                        throw SelfOrderException::unprocessable('idempotency_key_payload_mismatch', 'Idempotency-Key sudah dipakai untuk isi pesanan yang berbeda.');
                    }
                    $derived = $this->trackingToken((int) $duplicate->table_qr_token_id, (string) $duplicate->request_code, (string) $duplicate->idempotency_key);

                    return [
                        'request' => $duplicate->load('items', 'table'),
                        'tracking_token' => $derived,
                        'replayed' => true,
                    ];
                }

                $acceptance = $this->acceptance((int) $qr->dining_table_id, (int) $qr->outlet_id, $setting, true);
                if (! $acceptance['ok']) {
                    throw SelfOrderException::conflict((string) $acceptance['code'], (string) $acceptance['reason']);
                }

                $outlet = $qr->outlet;
                if ($outlet === null) {
                    throw SelfOrderException::disabled();
                }
                $seq = (int) (DB::selectOne("SELECT nextval('self_order_request_code_seq') AS val")->val ?? 0);
                $requestCode = 'SO-'.now($outlet->timezone)->format('Ymd').'-'.str_pad((string) $seq, 6, '0', STR_PAD_LEFT);
                $tracking = $this->trackingToken((int) $qr->id, $requestCode, $idempotencyKey);

                $request = SelfOrderRequest::query()->create([
                    'outlet_id' => $qr->outlet_id,
                    'dining_table_id' => $qr->dining_table_id,
                    'table_qr_token_id' => $qr->id,
                    'request_code' => $requestCode,
                    'tracking_token_hash' => hash('sha256', $tracking),
                    'idempotency_key' => $idempotencyKey,
                    'request_payload_hash' => $payloadHash,
                    'status' => SelfOrderRequest::STATUS_PENDING,
                    'guest_name' => isset($data['guest_name']) ? Str::limit(trim((string) $data['guest_name']), 60, '') : null,
                    'order_note' => isset($data['order_note']) ? Str::limit(trim((string) $data['order_note']), 250, '') : null,
                    'sales_channel_id' => $channel->sales_channel_id,
                    'subtotal' => $resolved['pricing']->subtotalAmount,
                    'discount_amount' => '0.00',
                    'service_charge_amount' => $resolved['pricing']->serviceChargeAmount,
                    'tax_amount' => $resolved['pricing']->taxAmount,
                    'estimated_total' => $resolved['pricing']->grandTotal,
                    'expires_at' => now()->addMinutes((int) $setting->request_ttl_minutes),
                ]);

                foreach ($resolved['items'] as $item) {
                    $request->items()->create($item);
                }

                $this->recordEvent((int) $request->outlet_id, (int) $request->dining_table_id, (int) $request->table_qr_token_id, (int) $request->id, 'request_submitted');

                return [
                    'request' => $request->load('items', 'table'),
                    'tracking_token' => $tracking,
                    'replayed' => false,
                ];
            });
        } catch (Throwable $e) {
            if ($this->isUniqueViolation($e)) {
                $existing = SelfOrderRequest::query()
                    ->where('table_qr_token_id', $qr->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing !== null) {
                    return $this->replay($existing, $payloadHash);
                }
            }
            throw $e;
        }

        return [
            'request' => $result['request'],
            'tracking_token' => $result['tracking_token'],
            'replayed' => (bool) $result['replayed'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $trackingToken, ?int $qrTokenId = null): array
    {
        $request = $this->findByTrackingToken($trackingToken, $qrTokenId);
        $request = $this->lazyExpire($request);

        return $this->serialize($request->load('items', 'table'));
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(string $trackingToken, ?int $qrTokenId = null): array
    {
        $request = $this->findByTrackingToken($trackingToken, $qrTokenId);

        $updated = DB::transaction(function () use ($request): SelfOrderRequest {
            $locked = SelfOrderRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === SelfOrderRequest::STATUS_PENDING && $locked->expires_at->isPast()) {
                $locked->update(['status' => SelfOrderRequest::STATUS_EXPIRED]);
                $this->recordEvent((int) $locked->outlet_id, (int) $locked->dining_table_id, (int) $locked->table_qr_token_id, (int) $locked->id, 'request_expired');
            }

            if ($locked->status !== SelfOrderRequest::STATUS_PENDING) {
                throw SelfOrderException::conflict('self_order_invalid_state', 'Pesanan sudah tidak dapat dibatalkan.');
            }

            $locked->update(['status' => SelfOrderRequest::STATUS_CANCELLED]);
            $this->recordEvent((int) $locked->outlet_id, (int) $locked->dining_table_id, (int) $locked->table_qr_token_id, (int) $locked->id, 'request_cancelled_by_guest');

            return $locked;
        });

        return $this->serialize($updated->load('items', 'table'));
    }

    public function trackingToken(int $qrId, string $requestCode, string $idempotencyKey): string
    {
        $secret = (string) (config('self_order.tracking_hmac_key') ?: config('app.key'));

        return hash_hmac('sha256', "so-track:v1|{$qrId}|{$requestCode}|{$idempotencyKey}", $secret);
    }

    public function setting(int $outletId): OutletSelfOrderSetting
    {
        return OutletSelfOrderSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            [
                'self_order_enabled' => false,
                'self_order_require_confirmation' => true,
                'max_pending_per_table' => (int) config('self_order.max_pending_per_table', 3),
                'max_items_per_request' => (int) config('self_order.max_items_per_request', 30),
                'request_ttl_minutes' => (int) config('self_order.request_ttl_minutes', 30),
                'version' => 0,
            ],
        );
    }

    public function assertFeatureEnabled(TableQrToken $qr): void
    {
        if ($qr->outlet === null || ! $qr->outlet->is_active) {
            throw SelfOrderException::disabled();
        }

        $outletSetting = OutletSelfOrderSetting::query()->where('outlet_id', $qr->outlet_id)->first();
        if (! (bool) config('self_order.enabled', false) || $outletSetting === null || ! $outletSetting->self_order_enabled) {
            throw SelfOrderException::disabled();
        }

        if ((bool) $outletSetting->self_order_require_confirmation === false) {
            throw SelfOrderException::disabled('Konfigurasi Self Order belum valid.');
        }
    }

    /**
     * @return array{ok: bool, code: ?string, reason: ?string}
     */
    public function acceptance(int $tableId, int $outletId, OutletSelfOrderSetting $setting, bool $checkQuota = false): array
    {
        if (! (bool) config('self_order.enabled', false) || ! $setting->self_order_enabled) {
            return ['ok' => false, 'code' => 'self_order_disabled', 'reason' => 'Self Order sedang tidak tersedia.'];
        }

        $table = DiningTable::query()
            ->where('outlet_id', $outletId)
            ->whereKey($tableId)
            ->first();
        if ($table === null || ! $table->is_active) {
            return ['ok' => false, 'code' => 'table_qr_not_found', 'reason' => 'QR meja tidak ditemukan atau sudah tidak berlaku.'];
        }

        $channelId = $setting->self_order_sales_channel_id;
        $salesChannel = $channelId !== null ? SalesChannel::query()->whereKey($channelId)->first() : null;
        if ($salesChannel === null || ! $salesChannel->is_active || $salesChannel->channel_type === SalesChannel::TYPE_AGGREGATOR) {
            return ['ok' => false, 'code' => 'self_order_channel_invalid', 'reason' => 'Channel Self Order belum diatur dengan benar.'];
        }
        $config = OutletSalesChannel::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $channelId)
            ->first();
        if ($config === null || ! $config->is_active) {
            return ['ok' => false, 'code' => 'self_order_channel_invalid', 'reason' => 'Channel Self Order tidak aktif di outlet ini.'];
        }

        if (! CashierShift::query()->where('outlet_id', $outletId)->where('status', CashierShift::STATUS_OPEN)->exists()) {
            return ['ok' => false, 'code' => 'outlet_not_accepting_orders', 'reason' => 'Restoran sedang tutup / belum buka kasir.'];
        }

        if (OpenBill::query()
            ->where('outlet_id', $outletId)
            ->where('dining_table_id', $tableId)
            ->where('status', OpenBill::STATUS_SPLIT)
            ->exists()) {
            return ['ok' => false, 'code' => 'open_bill_locked_by_split', 'reason' => 'Tagihan meja sedang dipisah — silakan hubungi kasir.'];
        }

        $openBills = OpenBill::query()
            ->where('outlet_id', $outletId)
            ->where('dining_table_id', $tableId)
            ->where('status', OpenBill::STATUS_OPEN)
            ->orderBy('id')
            ->get();

        if ($openBills->count() > 1) {
            return ['ok' => false, 'code' => 'open_bill_locked_by_split', 'reason' => 'Tagihan meja sedang dipisah — silakan hubungi kasir.'];
        }

        if ($openBills->isNotEmpty()) {
            $bill = $openBills->first();

            if ($bill->equal_split_parent_bill_id !== null) {
                return ['ok' => false, 'code' => 'open_bill_locked_by_split', 'reason' => 'Tagihan meja sedang dipisah — silakan hubungi kasir.'];
            }

            if (OpenBill::query()->where('split_group_id', $bill->split_group_id)->count() > 1) {
                return ['ok' => false, 'code' => 'open_bill_locked_by_split', 'reason' => 'Tagihan meja sedang dipisah — silakan hubungi kasir.'];
            }

            if ((int) $bill->sales_channel_id !== (int) $channelId) {
                return ['ok' => false, 'code' => 'open_bill_channel_mismatch', 'reason' => 'Tagihan meja menggunakan channel berbeda — silakan hubungi kasir.'];
            }

            $billIds = [(int) $bill->id];
            $hasPayment = PaymentIntent::query()
                ->whereIn('open_bill_id', $billIds)
                ->where(function ($query): void {
                    $query->whereIn('status', [
                        PaymentIntent::STATUS_PENDING,
                        PaymentIntent::STATUS_PENDING_REVIEW,
                        PaymentIntent::STATUS_CAPTURED,
                    ])->orWhere(fn ($q) => $q->where('status', PaymentIntent::STATUS_CAPTURED_UNSETTLED)->whereNull('unsettled_resolved_at'));
                })
                ->exists();
            if ($hasPayment
                || Order::query()->whereIn('open_bill_id', $billIds)->where('status', Order::STATUS_PARTIALLY_PAID)->exists()) {
                return ['ok' => false, 'code' => 'open_bill_has_pending_payment', 'reason' => 'Tagihan meja sedang dalam proses pembayaran.'];
            }
        }

        if ($checkQuota) {
            $pending = SelfOrderRequest::query()
                ->where('dining_table_id', $tableId)
                ->where('status', SelfOrderRequest::STATUS_PENDING)
                ->where('expires_at', '>', now())
                ->count();
            if ($pending >= (int) $setting->max_pending_per_table) {
                return ['ok' => false, 'code' => 'table_pending_limit_reached', 'reason' => 'Batas pesanan menunggu konfirmasi untuk meja ini sudah tercapai.'];
            }
        }

        return ['ok' => true, 'code' => null, 'reason' => null];
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(SelfOrderRequest $request): array
    {
        $request->loadMissing(['items', 'table']);

        return [
            'request_code' => $request->request_code,
            'status' => $request->status,
            'table_label' => $request->table !== null ? $request->table->name : null,
            'guest_name' => $request->guest_name,
            'order_note' => $request->order_note,
            'subtotal' => (string) $request->subtotal,
            'service_charge_amount' => (string) $request->service_charge_amount,
            'tax_amount' => (string) $request->tax_amount,
            'estimated_total' => (string) $request->estimated_total,
            'expires_at' => $request->expires_at->toIso8601String(),
            'open_bill_round_no' => $request->open_bill_round_no,
            'reject_reason' => $request->reject_reason,
            'items' => $request->items->map(fn ($item): array => [
                'name' => $item->item_name_snapshot,
                'variant_name' => $item->variant_name_snapshot,
                'qty' => (int) $item->qty,
                'unit_price' => (string) $item->unit_price_snapshot,
                'modifiers' => collect($item->modifiers_snapshot ?? [])->map(fn ($m): array => [
                    'modifier_ref' => $m['modifier_ref'] ?? null,
                    'name' => $m['name'] ?? '',
                    'price_delta' => $m['price_delta'] ?? '0.00',
                ])->all(),
                'modifiers_total' => (string) $item->modifiers_total_snapshot,
                'line_total' => (string) $item->line_total,
                'item_note' => $item->item_note,
            ])->all(),
        ];
    }

    public function lazyExpire(SelfOrderRequest $request): SelfOrderRequest
    {
        if ($request->status !== SelfOrderRequest::STATUS_PENDING || ! $request->expires_at->isPast()) {
            return $request;
        }

        $this->expirePendingRequest((int) $request->id);

        $fresh = $request->fresh();

        return $fresh instanceof SelfOrderRequest ? $fresh : $request;
    }

    /**
     * Atomically expire one overdue pending request. Safe under parallel workers.
     */
    public function expirePendingRequest(int $requestId): bool
    {
        return DB::transaction(function () use ($requestId): bool {
            $locked = SelfOrderRequest::query()->whereKey($requestId)->lockForUpdate()->first();

            if (! $locked instanceof SelfOrderRequest
                || $locked->status !== SelfOrderRequest::STATUS_PENDING
                || ! $locked->expires_at->isPast()) {
                return false;
            }

            $locked->update(['status' => SelfOrderRequest::STATUS_EXPIRED]);
            $this->recordEvent(
                (int) $locked->outlet_id,
                (int) $locked->dining_table_id,
                (int) $locked->table_qr_token_id,
                (int) $locked->id,
                'request_expired',
            );

            return true;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordEvent(int $outletId, int $tableId, ?int $tokenId, ?int $requestId, string $type, array $payload = [], ?string $actorId = null): void
    {
        SelfOrderEvent::query()->create([
            'outlet_id' => $outletId,
            'dining_table_id' => $tableId,
            'table_qr_token_id' => $tokenId,
            'self_order_request_id' => $requestId,
            'event_type' => $type,
            'actor_id' => $actorId,
            'payload' => $payload === [] ? null : $payload,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array{request: SelfOrderRequest, tracking_token: ?string, replayed: bool}
     */
    private function replay(SelfOrderRequest $existing, string $payloadHash): array
    {
        if (! hash_equals((string) $existing->request_payload_hash, $payloadHash)) {
            throw SelfOrderException::unprocessable('idempotency_key_payload_mismatch', 'Idempotency-Key sudah dipakai untuk isi pesanan yang berbeda.');
        }

        $existing = $this->lazyExpire($existing);

        $derived = $this->trackingToken((int) $existing->table_qr_token_id, (string) $existing->request_code, (string) $existing->idempotency_key);
        $tracking = hash_equals((string) $existing->tracking_token_hash, hash('sha256', $derived)) ? $derived : null;

        return [
            'request' => $existing->load('items', 'table'),
            'tracking_token' => $tracking,
            'replayed' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{items: list<array<string, mixed>>, pricing: OrderPricingResult, stock_required: array<int, string>, public_items: list<array<string, mixed>>}
     */
    private function resolveItems(int $outletId, int $channelId, OutletSelfOrderSetting $setting, array $data): array
    {
        $itemsInput = $data['items'] ?? [];
        if (! is_array($itemsInput) || count($itemsInput) === 0) {
            throw SelfOrderException::unprocessable('items_required', 'Pesanan wajib memuat minimal satu item.');
        }
        if (count($itemsInput) > (int) $setting->max_items_per_request) {
            throw SelfOrderException::unprocessable('items_limit_exceeded', 'Jumlah item melebihi batas pesanan.');
        }

        $channelConfig = OutletSalesChannel::query()
            ->where('outlet_id', $outletId)
            ->where('sales_channel_id', $channelId)
            ->first();
        if ($channelConfig === null || ! $channelConfig->is_active) {
            throw SelfOrderException::unprocessable('self_order_channel_invalid', 'Channel Self Order tidak aktif.');
        }

        $items = [];
        $lines = [];
        $publicItems = [];
        $stockRequired = [];

        foreach ($itemsInput as $index => $input) {
            if (! is_array($input)) {
                throw SelfOrderException::unprocessable('item_unavailable', 'Data item tidak valid.', ['index' => $index]);
            }
            $variantRef = (string) ($input['variant_ref'] ?? '');
            $productRef = (string) ($input['product_ref'] ?? '');
            $qty = (int) ($input['qty'] ?? 0);
            if ($qty < 1 || $qty > 99) {
                throw SelfOrderException::unprocessable('item_unavailable', 'Jumlah item tidak valid.', ['index' => $index]);
            }

            $product = Product::query()->where('public_id', $productRef)->where('is_active', true)->first();
            $variant = ProductVariant::query()->where('public_id', $variantRef)->where('is_active', true)->first();
            if ($product === null || $variant === null || (int) $variant->product_id !== (int) $product->id) {
                throw SelfOrderException::unprocessable('item_unavailable', 'Ada item yang tidak tersedia.', ['index' => $index]);
            }

            $outletVariant = OutletProductVariant::query()
                ->where('outlet_id', $outletId)
                ->where('product_variant_id', $variant->id)
                ->first();
            $channelPrice = OutletVariantChannelPrice::query()
                ->where('outlet_id', $outletId)
                ->where('sales_channel_id', $channelId)
                ->where('product_variant_id', $variant->id)
                ->where('is_available_on_channel', true)
                ->first();
            if ($outletVariant === null || ! $outletVariant->is_available || $channelPrice === null) {
                throw SelfOrderException::unprocessable('item_unavailable', 'Ada item yang sedang habis atau tidak tersedia.', ['index' => $index]);
            }

            $pivots = DB::table('product_modifier_groups')
                ->where('product_id', $product->id)
                ->get()
                ->keyBy('modifier_group_id');
            $groups = ModifierGroup::query()
                ->whereIn('id', $pivots->keys()->all())
                ->where('is_active', true)
                ->get()
                ->mapWithKeys(function (ModifierGroup $group) use ($pivots): array {
                    $pivot = $pivots->get($group->id);

                    return [$group->id => [
                        'min' => (int) ($pivot->min_select_override ?? $group->min_select),
                        'max' => (int) ($pivot->max_select_override ?? $group->max_select),
                    ]];
                });

            $selectedRefs = collect($input['modifiers'] ?? [])->map(function ($modifier): string {
                return is_array($modifier) ? (string) ($modifier['modifier_ref'] ?? '') : (string) $modifier;
            })->filter()->unique()->values();

            $options = $selectedRefs->isEmpty()
                ? collect()
                : ModifierOption::query()
                    ->with('modifierGroup')
                    ->whereIn('public_id', $selectedRefs->all())
                    ->where('is_active', true)
                    ->get();
            if ($options->count() !== $selectedRefs->count()) {
                throw SelfOrderException::unprocessable('item_unavailable', 'Ada modifier yang tidak tersedia.', ['index' => $index]);
            }

            $selectedByGroup = $options->groupBy('modifier_group_id');
            foreach ($groups as $groupId => $limits) {
                $count = (int) $selectedByGroup->get($groupId, collect())->count();
                if ($count < $limits['min'] || $count > $limits['max']) {
                    throw SelfOrderException::unprocessable('item_unavailable', 'Pilihan modifier tidak sesuai aturan.', ['index' => $index]);
                }
            }

            $modifiersTotal = '0';
            $modifierSnapshots = [];
            foreach ($options as $option) {
                if (! $groups->has($option->modifier_group_id) || $option->modifierGroup === null) {
                    throw SelfOrderException::unprocessable('item_unavailable', 'Modifier tidak terpasang pada produk.', ['index' => $index]);
                }
                $outletOption = OutletModifierOption::query()
                    ->where('outlet_id', $outletId)
                    ->where('modifier_option_id', $option->id)
                    ->first();
                $channelOption = OutletModifierChannelPrice::query()
                    ->where('outlet_id', $outletId)
                    ->where('sales_channel_id', $channelId)
                    ->where('modifier_option_id', $option->id)
                    ->where('is_available_on_channel', true)
                    ->first();
                if ($outletOption === null || ! $outletOption->is_available || $channelOption === null) {
                    throw SelfOrderException::unprocessable('item_unavailable', 'Ada modifier yang sedang habis.', ['index' => $index]);
                }
                $delta = BcMath::round((string) $channelOption->price_delta, BcMath::MONEY_SCALE);
                $modifiersTotal = bcadd($modifiersTotal, $delta, BcMath::SCALE);
                $modifierSnapshots[] = [
                    'option_id' => (int) $option->id,
                    'modifier_ref' => $option->public_id,
                    'group_name' => (string) $option->modifierGroup->name,
                    'name' => $option->name,
                    'price_delta' => $delta,
                    'qty' => 1,
                ];
            }
            $modifiersTotal = BcMath::round($modifiersTotal, BcMath::MONEY_SCALE);
            $unitPrice = BcMath::round((string) $channelPrice->price, BcMath::MONEY_SCALE);
            $unitCombined = bcadd($unitPrice, $modifiersTotal, BcMath::SCALE);
            $lineTotal = BcMath::round(bcmul($unitCombined, (string) $qty, BcMath::SCALE), BcMath::MONEY_SCALE);

            $items[] = [
                'product_id' => $product->id,
                'product_variant_id' => $variant->id,
                'item_name_snapshot' => $product->name,
                'variant_name_snapshot' => $variant->name,
                'unit_price_snapshot' => $unitPrice,
                'qty' => $qty,
                'modifiers_snapshot' => $modifierSnapshots,
                'modifiers_total_snapshot' => $modifiersTotal,
                'line_total' => $lineTotal,
                'item_note' => isset($input['item_note']) && trim((string) $input['item_note']) !== ''
                    ? Str::limit(trim((string) $input['item_note']), 180, '')
                    : null,
            ];

            $lines[] = [
                'unit_price' => $unitCombined,
                'quantity' => $qty,
                'is_taxable' => (bool) $product->is_taxable,
                'is_service_chargeable' => (bool) $product->is_service_chargeable,
                'unit_hpp' => null,
                'hpp_status' => OrderPricingResult::HPP_NOT_APPLICABLE,
            ];

            $publicItems[] = [
                'product_ref' => $product->public_id,
                'variant_ref' => $variant->public_id,
                'name' => $product->name,
                'variant_name' => $variant->name,
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'modifiers_total' => $modifiersTotal,
                'line_total' => $lineTotal,
            ];

            $optionModels = $options->all();
            foreach ($this->reservations->resolveMaterials($variant, $optionModels) as $materialId => $materialQty) {
                $stockRequired[$materialId] = bcadd($stockRequired[$materialId] ?? '0', bcmul($materialQty, (string) $qty, BcMath::SCALE), BcMath::SCALE);
            }
        }

        $pricing = $this->pricing->price($lines, $channelConfig);

        return [
            'items' => $items,
            'pricing' => $pricing,
            'stock_required' => $stockRequired,
            'public_items' => $publicItems,
        ];
    }

    /**
     * @param  array<int, string>  $required
     */
    private function assertStock(int $outletId, array $required): void
    {
        $diningSetting = OutletDiningSetting::query()->where('outlet_id', $outletId)->first();
        $enforce = $diningSetting instanceof OutletDiningSetting ? $diningSetting->enforce_stock_soft_check : true;
        if (! $enforce || $required === []) {
            return;
        }
        ksort($required, SORT_NUMERIC);
        $rounded = [];
        foreach ($required as $id => $qty) {
            $rounded[(int) $id] = BcMath::round($qty, 4);
        }
        try {
            $this->reservations->assertAvailable($outletId, $rounded);
        } catch (OpenBillInsufficientStockException) {
            throw SelfOrderException::unprocessable('item_unavailable', 'Ada item yang stoknya tidak mencukupi.');
        }
    }

    private function resolveChannel(OutletSelfOrderSetting $setting): OutletSalesChannel
    {
        if ($setting->self_order_sales_channel_id === null) {
            throw SelfOrderException::unprocessable('self_order_channel_invalid', 'Channel Self Order belum diatur.');
        }
        $channel = SalesChannel::query()->whereKey($setting->self_order_sales_channel_id)->where('is_active', true)->first();
        if ($channel === null || $channel->channel_type === SalesChannel::TYPE_AGGREGATOR) {
            throw SelfOrderException::unprocessable('self_order_channel_invalid', 'Channel Self Order tidak valid.');
        }
        $config = OutletSalesChannel::query()
            ->where('outlet_id', $setting->outlet_id)
            ->where('sales_channel_id', $channel->id)
            ->where('is_active', true)
            ->first();
        if ($config === null) {
            throw SelfOrderException::unprocessable('self_order_channel_invalid', 'Channel Self Order tidak aktif di outlet.');
        }

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function pricingConfig(int $outletId, ?int $channelId): array
    {
        $config = $channelId !== null
            ? OutletSalesChannel::query()->where('outlet_id', $outletId)->where('sales_channel_id', $channelId)->first()
            : null;

        return [
            'tax_percent' => $config !== null ? (string) $config->tax_rate_percent : '0.00',
            'service_charge_percent' => $config !== null ? (string) $config->service_charge_rate_percent : '0.00',
            'tax_inclusive' => $config !== null ? (bool) $config->tax_inclusive : false,
            'service_charge_taxable' => $config !== null ? (bool) $config->service_charge_taxable : false,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function categories(?int $channelId): array
    {
        if ($channelId === null) {
            return [];
        }

        return ProductCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['slug', 'name'])
            ->map(fn (ProductCategory $category): array => [
                'slug' => $category->slug,
                'name' => $category->name,
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function products(int $outletId, ?int $channelId): array
    {
        if ($channelId === null) {
            return [];
        }
        $products = Product::query()
            ->where('is_active', true)
            ->with(['category', 'modifierGroups'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $result = [];
        foreach ($products as $product) {
            if ($product->category === null || ! $product->category->is_active) {
                continue;
            }
            $variants = ProductVariant::query()
                ->where('product_id', $product->id)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
            $variantRows = [];
            foreach ($variants as $variant) {
                $outletRow = OutletProductVariant::query()
                    ->where('outlet_id', $outletId)
                    ->where('product_variant_id', $variant->id)
                    ->first();
                $channelRow = OutletVariantChannelPrice::query()
                    ->where('outlet_id', $outletId)
                    ->where('sales_channel_id', $channelId)
                    ->where('product_variant_id', $variant->id)
                    ->where('is_available_on_channel', true)
                    ->first();
                if ($outletRow === null || $channelRow === null) {
                    continue;
                }

                $groupPayloads = [];
                $blocked = false;
                foreach ($product->modifierGroups->where('is_active', true)->sortBy(['sort_order', 'id']) as $group) {
                    $options = ModifierOption::query()
                        ->where('modifier_group_id', $group->id)
                        ->where('is_active', true)
                        ->orderBy('sort_order')
                        ->orderBy('id')
                        ->get();
                    $optionPayloads = [];
                    foreach ($options as $option) {
                        $channelOption = OutletModifierChannelPrice::query()
                            ->where('outlet_id', $outletId)
                            ->where('sales_channel_id', $channelId)
                            ->where('modifier_option_id', $option->id)
                            ->where('is_available_on_channel', true)
                            ->first();
                        if ($channelOption === null) {
                            continue;
                        }
                        $outletOption = OutletModifierOption::query()
                            ->where('outlet_id', $outletId)
                            ->where('modifier_option_id', $option->id)
                            ->first();
                        $optionPayloads[] = [
                            'modifier_ref' => $option->public_id,
                            'name' => $option->name,
                            'price_delta' => (string) $channelOption->price_delta,
                            'is_available' => $outletOption !== null ? (bool) $outletOption->is_available : false,
                        ];
                    }
                    $min = (int) ($group->pivot->min_select_override ?? $group->min_select);
                    $availableOptions = collect($optionPayloads)->where('is_available', true)->count();
                    if ($min > 0 && $availableOptions < $min) {
                        $blocked = true;
                    }
                    $groupPayloads[] = [
                        'modifier_group_ref' => $group->public_id,
                        'name' => $group->name,
                        'selection_type' => $group->selection_type,
                        'min_select' => $min,
                        'max_select' => (int) ($group->pivot->max_select_override ?? $group->max_select),
                        'options' => $optionPayloads,
                    ];
                }

                $variantRows[] = [
                    'variant_ref' => $variant->public_id,
                    'name' => $variant->name,
                    'price' => (string) $channelRow->price,
                    'is_available' => (bool) $outletRow->is_available && ! $blocked,
                    'modifier_groups' => $groupPayloads,
                ];
            }
            if ($variantRows === []) {
                continue;
            }
            $result[] = [
                'product_ref' => $product->public_id,
                'name' => $product->name,
                'description' => $product->description,
                'category' => ['slug' => $product->category->slug, 'name' => $product->category->name],
                'image_url' => $product->image_path !== null
                    ? Storage::disk((string) config('catalog.media_disk', 'public'))->url($product->image_path)
                    : null,
                'variants' => $variantRows,
            ];
        }

        return $result;
    }

    private function findByTrackingToken(string $token, ?int $qrTokenId = null): SelfOrderRequest
    {
        $token = trim($token);
        if ($token === '') {
            throw SelfOrderException::requestNotFound();
        }

        $request = SelfOrderRequest::query()
            ->with(['items', 'table'])
            ->where('tracking_token_hash', hash('sha256', $token))
            ->when($qrTokenId !== null, fn ($query) => $query->where('table_qr_token_id', $qrTokenId))
            ->first();
        if ($request === null) {
            throw SelfOrderException::requestNotFound();
        }

        return $request;
    }

    /**
     * @return array<string, string>
     */
    private function pricingPayload(OrderPricingResult $pricing): array
    {
        return [
            'subtotal' => $pricing->subtotalAmount,
            'service_charge_amount' => $pricing->serviceChargeAmount,
            'tax_amount' => $pricing->taxAmount,
            'estimated_total' => $pricing->grandTotal,
        ];
    }

    private function isUniqueViolation(Throwable $e): bool
    {
        $current = $e;
        while ($current !== null) {
            if (str_contains($current->getMessage(), '23505') || str_contains($current->getMessage(), 'duplicate key')) {
                return true;
            }
            $current = $current->getPrevious();
        }

        return false;
    }
}
