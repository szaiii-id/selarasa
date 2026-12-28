<?php

declare(strict_types=1);

namespace App\Services\SelfOrder;

use App\Exceptions\OrderCatalogChangedException;
use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\SelfOrderException;
use App\Models\CashierShift;
use App\Models\DiningTable;
use App\Models\ModifierOption;
use App\Models\OpenBill;
use App\Models\OpenBillGroup;
use App\Models\Order;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentIntent;
use App\Models\Product;
use App\Models\SelfOrderRequest;
use App\Models\SelfOrderRequestItem;
use App\Models\TableQrToken;
use App\Models\User;
use App\Services\Dining\OpenBillConflictException;
use App\Services\Dining\OpenBillInsufficientStockException;
use App\Services\Dining\OpenBillService;
use App\Services\Order\OrderPricingService;
use App\Support\BcMath;
use App\Support\IdempotencyKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Cashier confirmation / rejection of staged self-order requests.
 *
 * Confirm reuses the Open Bill pipeline (open -> addItem -> fire) inside one
 * transaction with the canonical lock order:
 * cashier_shifts -> dining_tables -> table_qr_tokens -> open_bill_groups ->
 * open_bills -> payment_intents -> self_order_requests -> orders -> catalog ->
 * raw_materials -> outlet_ingredients.
 */
final class SelfOrderConfirmationService
{
    public function __construct(
        private readonly OpenBillService $openBills,
        private readonly SelfOrderService $selfOrders,
        private readonly OrderPricingService $pricing,
    ) {}

    /**
     * @return array{request: SelfOrderRequest, open_bill_id: int, open_bill_round_no: int}
     */
    public function confirm(CashierShift $shift, int $requestId, User $actor, ?string $idempotencyKey = null): array
    {
        $request = SelfOrderRequest::query()
            ->where('outlet_id', $shift->outlet_id)
            ->whereKey($requestId)
            ->first();
        if ($request === null) {
            throw SelfOrderException::requestNotFound();
        }

        try {
            $result = DB::transaction(function () use ($shift, $request, $actor, $idempotencyKey): array {
                $lockedShift = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->first();
                if ($lockedShift === null
                    || $lockedShift->status !== CashierShift::STATUS_OPEN
                    || (int) $lockedShift->outlet_id !== (int) $request->outlet_id) {
                    throw SelfOrderException::conflict('no_open_shift', 'Shift kasir tidak aktif.');
                }

                $table = DiningTable::query()
                    ->where('outlet_id', $request->outlet_id)
                    ->whereKey($request->dining_table_id)
                    ->lockForUpdate()
                    ->first();
                if ($table === null || ! $table->is_active) {
                    throw SelfOrderException::conflict('table_qr_not_found', 'Meja tidak ditemukan atau tidak aktif.');
                }

                TableQrToken::query()->whereKey($request->table_qr_token_id)->lockForUpdate()->first();

                $activeGroup = OpenBillGroup::query()
                    ->where('outlet_id', $request->outlet_id)
                    ->where('dining_table_id', $request->dining_table_id)
                    ->whereNull('closed_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                $billQuery = OpenBill::query()
                    ->where('outlet_id', $request->outlet_id)
                    ->where(function ($query) use ($request, $activeGroup): void {
                        $query->where('dining_table_id', $request->dining_table_id)
                            ->whereIn('status', [OpenBill::STATUS_OPEN, OpenBill::STATUS_SPLIT]);
                        if ($activeGroup !== null) {
                            $query->orWhere('split_group_id', $activeGroup->id);
                        }
                    })
                    ->orderBy('id')
                    ->lockForUpdate();

                $lockedBills = $billQuery->get();
                $billIds = $lockedBills->pluck('id')->map(fn ($id): int => (int) $id)->all();
                if ($billIds !== []) {
                    PaymentIntent::query()
                        ->whereIn('open_bill_id', $billIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();
                }

                $lockedRequest = SelfOrderRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

                if ($lockedRequest->status === SelfOrderRequest::STATUS_PENDING && $lockedRequest->expires_at->isPast()) {
                    throw SelfOrderException::conflict('self_order_request_expired', 'Pesanan sudah kedaluwarsa.');
                }
                if ($lockedRequest->status !== SelfOrderRequest::STATUS_PENDING) {
                    throw SelfOrderException::conflict('self_order_invalid_state', 'Pesanan sudah tidak dapat dikonfirmasi.', [
                        'status' => $lockedRequest->status,
                    ]);
                }

                $channel = OutletSalesChannel::query()
                    ->where('outlet_id', $request->outlet_id)
                    ->where('sales_channel_id', $request->sales_channel_id)
                    ->where('is_active', true)
                    ->first();
                if ($channel === null) {
                    throw SelfOrderException::conflict('self_order_channel_invalid', 'Channel Self Order tidak aktif di outlet.');
                }

                $openBills = $lockedBills
                    ->filter(fn (OpenBill $bill): bool => $bill->status === OpenBill::STATUS_OPEN
                        && (int) $bill->dining_table_id === (int) $request->dining_table_id)
                    ->values();

                if ($lockedBills->contains(fn (OpenBill $bill): bool => $bill->status === OpenBill::STATUS_SPLIT
                    || $bill->equal_split_parent_bill_id !== null)
                    || $openBills->count() > 1
                    || ($activeGroup !== null && $lockedBills->where('split_group_id', $activeGroup->id)->count() > 1)) {
                    throw SelfOrderException::conflict('open_bill_locked_by_split', 'Tagihan meja sedang dipisah — silakan hubungi kasir.');
                }

                $bill = $openBills->first();
                if ($bill !== null) {
                    if ((int) $bill->sales_channel_id !== (int) $request->sales_channel_id) {
                        throw SelfOrderException::conflict('open_bill_channel_mismatch', 'Tagihan meja menggunakan channel berbeda.');
                    }
                    if ($channel->is_active !== true) {
                        throw SelfOrderException::conflict('self_order_channel_invalid', 'Channel Self Order tidak aktif di outlet.');
                    }

                    $hasPayment = PaymentIntent::query()
                        ->where('open_bill_id', $bill->id)
                        ->where(function ($query): void {
                            $query->whereIn('status', [
                                PaymentIntent::STATUS_PENDING,
                                PaymentIntent::STATUS_PENDING_REVIEW,
                                PaymentIntent::STATUS_CAPTURED,
                            ])->orWhere(fn ($q) => $q->where('status', PaymentIntent::STATUS_CAPTURED_UNSETTLED)->whereNull('unsettled_resolved_at'));
                        })
                        ->exists();
                    if ($hasPayment
                        || Order::query()->where('open_bill_id', $bill->id)->where('status', Order::STATUS_PARTIALLY_PAID)->exists()) {
                        throw SelfOrderException::conflict('open_bill_has_pending_payment', 'Tagihan meja sedang dalam proses pembayaran.');
                    }
                } else {
                    $bill = $this->openBills->open($lockedShift, [
                        'channel_id' => (int) $request->sales_channel_id,
                        'dining_table_id' => (int) $request->dining_table_id,
                        'guest_label' => $lockedRequest->guest_name,
                    ], $actor);
                    $bill = OpenBill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();
                }

                $requestItems = SelfOrderRequestItem::query()
                    ->where('self_order_request_id', $lockedRequest->id)
                    ->orderBy('id')
                    ->get();
                if ($requestItems->isEmpty()) {
                    throw SelfOrderException::unprocessable('items_required', 'Pesanan tidak memiliki item.');
                }

                $newItemIds = [];
                $pricingLines = [];

                foreach ($requestItems as $requestItem) {
                    $outletVariant = OutletProductVariant::query()
                        ->where('outlet_id', $lockedRequest->outlet_id)
                        ->where('product_variant_id', $requestItem->product_variant_id)
                        ->first();
                    $channelPrice = OutletVariantChannelPrice::query()
                        ->where('outlet_id', $lockedRequest->outlet_id)
                        ->where('sales_channel_id', $lockedRequest->sales_channel_id)
                        ->where('product_variant_id', $requestItem->product_variant_id)
                        ->first();
                    if ($outletVariant === null || ! $outletVariant->is_available
                        || $channelPrice === null || ! $channelPrice->is_available_on_channel) {
                        throw SelfOrderException::unprocessable('item_unavailable', 'Ada item yang sedang habis atau tidak tersedia.');
                    }

                    $optionIds = collect($requestItem->modifiers_snapshot ?? [])
                        ->map(fn (array $modifier): int => (int) ($modifier['option_id'] ?? 0))
                        ->filter()
                        ->values()
                        ->all();
                    foreach ($optionIds as $optionId) {
                        $option = ModifierOption::query()->whereKey($optionId)->where('is_active', true)->first();
                        $outletOption = OutletModifierOption::query()
                            ->where('outlet_id', $lockedRequest->outlet_id)
                            ->where('modifier_option_id', $optionId)
                            ->first();
                        $channelOption = OutletModifierChannelPrice::query()
                            ->where('outlet_id', $lockedRequest->outlet_id)
                            ->where('sales_channel_id', $lockedRequest->sales_channel_id)
                            ->where('modifier_option_id', $optionId)
                            ->first();
                        if ($option === null || $outletOption === null || ! $outletOption->is_available
                            || $channelOption === null || ! $channelOption->is_available_on_channel) {
                            throw SelfOrderException::unprocessable('item_unavailable', 'Ada modifier yang sedang habis.');
                        }
                    }

                    try {
                        $item = $this->openBills->addItem($lockedShift, $bill, [
                            'expected_version' => (int) $bill->fresh()->version,
                            'variant_id' => (int) $requestItem->product_variant_id,
                            'quantity' => (int) $requestItem->qty,
                            'selected_option_ids' => $optionIds,
                            'notes' => $requestItem->item_note,
                            'self_order_request_id' => (int) $lockedRequest->id,
                        ], $actor);
                    } catch (PaymentIntentConflictException) {
                        throw SelfOrderException::conflict('open_bill_has_pending_payment', 'Tagihan meja sedang dalam proses pembayaran.');
                    } catch (OpenBillConflictException $e) {
                        if ($e->code() === 'cannot_modify_equal_split_share') {
                            throw SelfOrderException::conflict('open_bill_locked_by_split', 'Tagihan meja sedang dipisah — silakan hubungi kasir.');
                        }
                        throw SelfOrderException::conflict($e->code(), $e->getMessage());
                    } catch (ValidationException) {
                        throw SelfOrderException::unprocessable('item_unavailable', 'Ada item yang tidak tersedia.');
                    }

                    if (bccomp((string) $item->unit_price_snapshot, (string) $requestItem->unit_price_snapshot, BcMath::MONEY_SCALE) !== 0
                        || bccomp((string) $item->modifiers_unit_total_snapshot, (string) $requestItem->modifiers_total_snapshot, BcMath::MONEY_SCALE) !== 0
                        || bccomp((string) $item->line_subtotal_snapshot, (string) $requestItem->line_total, BcMath::MONEY_SCALE) !== 0) {
                        throw SelfOrderException::conflict('price_changed_since_submit', 'Harga menu berubah sejak pesanan dikirim. Minta tamu memuat ulang menu.');
                    }

                    $product = Product::query()->find((int) $requestItem->product_id);
                    if ($product === null) {
                        throw SelfOrderException::unprocessable('item_unavailable', 'Ada item yang tidak tersedia.');
                    }

                    $newItemIds[] = (int) $item->id;
                    $pricingLines[] = [
                        'unit_price' => BcMath::round(
                            bcadd((string) $item->unit_price_snapshot, (string) $item->modifiers_unit_total_snapshot, BcMath::SCALE),
                            BcMath::MONEY_SCALE,
                        ),
                        'quantity' => (int) $item->quantity,
                        'is_taxable' => (bool) $product->is_taxable,
                        'is_service_chargeable' => (bool) $product->is_service_chargeable,
                        'unit_hpp' => null,
                        'hpp_status' => 'not_applicable',
                    ];
                }

                $currentPricing = $this->pricing->price($pricingLines, $channel);
                if (bccomp($currentPricing->subtotalAmount, (string) $lockedRequest->subtotal, BcMath::MONEY_SCALE) !== 0
                    || bccomp($currentPricing->serviceChargeAmount, (string) $lockedRequest->service_charge_amount, BcMath::MONEY_SCALE) !== 0
                    || bccomp($currentPricing->taxAmount, (string) $lockedRequest->tax_amount, BcMath::MONEY_SCALE) !== 0
                    || bccomp($currentPricing->grandTotal, (string) $lockedRequest->estimated_total, BcMath::MONEY_SCALE) !== 0) {
                    throw SelfOrderException::conflict('price_changed_since_submit', 'Harga atau pajak berubah sejak pesanan dikirim. Minta tamu memuat ulang menu.');
                }

                $key = $idempotencyKey !== null && trim($idempotencyKey) !== ''
                    ? IdempotencyKey::normalize($idempotencyKey)
                    : (string) Str::uuid();

                try {
                    $fired = $this->openBills->fire(
                        $lockedShift,
                        $bill,
                        (int) $bill->fresh()->version,
                        $key,
                        $actor,
                        $newItemIds,
                    );
                } catch (OrderCatalogChangedException) {
                    throw SelfOrderException::conflict('price_changed_since_submit', 'Harga menu berubah sejak pesanan dikirim. Minta tamu memuat ulang menu.');
                } catch (OpenBillInsufficientStockException) {
                    throw SelfOrderException::unprocessable('item_unavailable', 'Stok bahan tidak mencukupi untuk pesanan ini.');
                } catch (PaymentIntentConflictException) {
                    throw SelfOrderException::conflict('open_bill_has_pending_payment', 'Tagihan meja sedang dalam proses pembayaran.');
                } catch (OpenBillConflictException $e) {
                    if ($e->code() === 'cannot_modify_equal_split_share') {
                        throw SelfOrderException::conflict('open_bill_locked_by_split', 'Tagihan meja sedang dipisah — silakan hubungi kasir.');
                    }
                    throw SelfOrderException::conflict($e->code(), $e->getMessage());
                } catch (ValidationException) {
                    throw SelfOrderException::unprocessable('item_unavailable', 'Ada item yang tidak tersedia.');
                }

                $roundNo = (int) $fired['round_no'];

                $lockedRequest->update([
                    'status' => SelfOrderRequest::STATUS_CONFIRMED,
                    'open_bill_id' => $bill->id,
                    'open_bill_round_no' => $roundNo,
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => now(),
                ]);

                $this->selfOrders->recordEvent(
                    (int) $lockedRequest->outlet_id,
                    (int) $lockedRequest->dining_table_id,
                    (int) $lockedRequest->table_qr_token_id,
                    (int) $lockedRequest->id,
                    'request_confirmed',
                    [
                        'open_bill_id' => (int) $bill->id,
                        'round_no' => $roundNo,
                        'item_ids' => $newItemIds,
                    ],
                    (string) $actor->id,
                );

                return [
                    'request' => $lockedRequest->fresh(['items', 'table']),
                    'open_bill_id' => (int) $bill->id,
                    'open_bill_round_no' => $roundNo,
                ];
            });
        } catch (SelfOrderException $e) {
            $fresh = $request->fresh();
            if ($e->code() === 'self_order_request_expired') {
                if ($fresh !== null) {
                    $this->selfOrders->lazyExpire($fresh);
                }
            } elseif ($fresh !== null && $fresh->status === SelfOrderRequest::STATUS_PENDING) {
                $this->selfOrders->recordEvent(
                    (int) $fresh->outlet_id,
                    (int) $fresh->dining_table_id,
                    (int) $fresh->table_qr_token_id,
                    (int) $fresh->id,
                    'request_confirm_failed',
                    ['code' => $e->code()],
                    (string) $actor->id,
                );
            }

            throw $e;
        } catch (OrderCatalogChangedException) {
            throw $this->failConfirm($request, $actor, 'price_changed_since_submit', 'Harga menu berubah sejak pesanan dikirim.', 'conflict');
        } catch (OpenBillInsufficientStockException) {
            throw $this->failConfirm($request, $actor, 'item_unavailable', 'Stok bahan tidak mencukupi untuk pesanan ini.', 'unprocessable');
        } catch (PaymentIntentConflictException) {
            throw $this->failConfirm($request, $actor, 'open_bill_has_pending_payment', 'Tagihan meja sedang dalam proses pembayaran.', 'conflict');
        } catch (ValidationException) {
            throw $this->failConfirm($request, $actor, 'item_unavailable', 'Ada item yang tidak tersedia.', 'unprocessable');
        } catch (OpenBillConflictException $e) {
            $code = $e->code() === 'cannot_modify_equal_split_share' ? 'open_bill_locked_by_split' : $e->code();
            throw $this->failConfirm($request, $actor, $code, $e->getMessage(), 'conflict');
        } catch (Throwable $e) {
            throw $e;
        }

        return $result;
    }

    /**
     * @return array{request: SelfOrderRequest}
     */
    public function reject(CashierShift $shift, int $requestId, string $reason, User $actor): array
    {
        $request = SelfOrderRequest::query()
            ->where('outlet_id', $shift->outlet_id)
            ->whereKey($requestId)
            ->first();
        if ($request === null) {
            throw SelfOrderException::requestNotFound();
        }

        try {
            $updated = DB::transaction(function () use ($shift, $request, $reason, $actor): SelfOrderRequest {
                $lockedShift = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->first();
                if ($lockedShift === null
                    || $lockedShift->status !== CashierShift::STATUS_OPEN
                    || (int) $lockedShift->outlet_id !== (int) $request->outlet_id) {
                    throw SelfOrderException::conflict('no_open_shift', 'Shift kasir tidak aktif.');
                }

                $locked = SelfOrderRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === SelfOrderRequest::STATUS_PENDING && $locked->expires_at->isPast()) {
                    throw SelfOrderException::conflict('self_order_request_expired', 'Pesanan sudah kedaluwarsa.');
                }
                if ($locked->status !== SelfOrderRequest::STATUS_PENDING) {
                    throw SelfOrderException::conflict('self_order_invalid_state', 'Pesanan sudah tidak dapat ditolak.', [
                        'status' => $locked->status,
                    ]);
                }

                $locked->update([
                    'status' => SelfOrderRequest::STATUS_REJECTED,
                    'reject_reason' => Str::limit(trim($reason), 250, ''),
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => now(),
                ]);

                $this->selfOrders->recordEvent(
                    (int) $locked->outlet_id,
                    (int) $locked->dining_table_id,
                    (int) $locked->table_qr_token_id,
                    (int) $locked->id,
                    'request_rejected',
                    ['reason' => $locked->reject_reason],
                    (string) $actor->id,
                );

                return $locked;
            });
        } catch (SelfOrderException $e) {
            $fresh = $request->fresh();
            if ($e->code() === 'self_order_request_expired' && $fresh !== null) {
                $this->selfOrders->lazyExpire($fresh);
            }
            throw $e;
        }

        return ['request' => $updated->fresh(['items', 'table'])];
    }

    private function failConfirm(SelfOrderRequest $request, User $actor, string $code, string $message, string $kind): SelfOrderException
    {
        $fresh = $request->fresh();
        if ($fresh !== null && $fresh->status === SelfOrderRequest::STATUS_PENDING) {
            $this->selfOrders->recordEvent(
                (int) $fresh->outlet_id,
                (int) $fresh->dining_table_id,
                (int) $fresh->table_qr_token_id,
                (int) $fresh->id,
                'request_confirm_failed',
                ['code' => $code],
                (string) $actor->id,
            );
        }

        return $kind === 'unprocessable'
            ? SelfOrderException::unprocessable($code, $message)
            : SelfOrderException::conflict($code, $message);
    }
}
