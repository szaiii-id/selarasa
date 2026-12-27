<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Order\CheckoutOrderData;
use App\DTOs\Order\CheckoutOrderItemData;
use App\DTOs\Order\OrderPricingResult;
use App\DTOs\Order\PricedLine;
use App\DTOs\Payment\PaymentSettlementOutcome;
use App\DTOs\Payment\ProcessedPaymentLine;
use App\DTOs\Payment\ProcessedPayments;
use App\Exceptions\GracePeriodExhaustedException;
use App\Exceptions\OrderCatalogChangedException;
use App\Exceptions\OrderInsufficientStockException;
use App\Exceptions\PaymentSettlementConflictException;
use App\Models\CashierShift;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\OpenBillItemModifier;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\OutletSalesChannel;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentEventDispatch;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use App\Models\PaymentMdrRate;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\User;
use App\Services\Dining\DiningReservationService;
use App\Services\Dining\EqualSplitAllocationService;
use App\Services\Dining\OpenBillConflictException;
use App\Services\Dining\OpenBillGroupService;
use App\Services\Dining\OpenBillSettleService;
use App\Services\Kds\KdsTicketService;
use App\Services\Order\OrderCheckoutService;
use App\Services\Order\OrderCompletionService;
use App\Services\Order\OrderLineCostResolver;
use App\Services\Shift\ShiftOvertimeGuard;
use App\Support\BcMath;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * TX 2 gateway settlement: captured payment intent -> immutable order
 * (PRD-SR-PAY-003 §6.2, §7.1–§7.3).
 *
 * Deterministic business conflicts are recorded as `captured_unsettled` with
 * the actual captured_amount; technical/transient errors bubble to the caller
 * so the dispatch can be retried without losing money.
 */
final class PaymentIntentSettlementService
{
    public function __construct(
        private readonly OrderCheckoutService $checkout,
        private readonly OrderLineCostResolver $lineCosts,
        private readonly OpenBillSettleService $openBillSettle,
        private readonly OpenBillGroupService $groups,
        private readonly DiningReservationService $reservations,
        private readonly ShiftOvertimeGuard $overtime,
        private readonly PaymentIntentSnapshotService $snapshots,
        private readonly EqualSplitAllocationService $equalSplit,
        private readonly KdsTicketService $kds,
        private readonly OrderCompletionService $orderCompletion,
    ) {}

    public function settleCapturedIntent(int $intentId, ?int $dispatchId = null): PaymentSettlementOutcome
    {
        $preview = PaymentIntent::query()->find($intentId);

        if (! $preview instanceof PaymentIntent) {
            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
        }

        if ($preview->status !== PaymentIntent::STATUS_CAPTURED || $preview->settled_order_id !== null) {
            return $this->resolveSkipped($intentId, $dispatchId);
        }

        try {
            return DB::transaction(function () use ($intentId, $dispatchId, $preview): PaymentSettlementOutcome {
                return $this->settleInTransaction($intentId, $dispatchId, $preview);
            });
        } catch (PaymentSettlementConflictException $exception) {
            $this->markCapturedUnsettled($intentId, $exception->reason, $exception->detail, $dispatchId);

            return new PaymentSettlementOutcome(
                PaymentSettlementOutcome::OUTCOME_UNSETTLED,
                null,
                $exception->reason,
            );
        } catch (OrderInsufficientStockException $exception) {
            $detail = $exception->getMessage();
            foreach ($exception->errors() as $error) {
                $detail .= ' '.$error['raw_material_name'].' ('.$error['sku'].')';
            }
            $this->markCapturedUnsettled($intentId, 'insufficient_stock', $detail, $dispatchId);

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_UNSETTLED, null, 'insufficient_stock');
        } catch (GracePeriodExhaustedException) {
            $this->markCapturedUnsettled($intentId, 'grace_period_exhausted', 'The shift has already used its grace-period order.', $dispatchId);

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_UNSETTLED, null, 'grace_period_exhausted');
        } catch (OpenBillConflictException $exception) {
            $this->markCapturedUnsettled($intentId, $exception->code(), $exception->getMessage(), $dispatchId);

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_UNSETTLED, null, $exception->code());
        } catch (OrderCatalogChangedException) {
            $this->markCapturedUnsettled($intentId, 'catalog_changed', 'The order catalog changed during settlement.', $dispatchId);

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_UNSETTLED, null, 'catalog_changed');
        } catch (ValidationException $exception) {
            $this->markCapturedUnsettled($intentId, 'validation_failed', $exception->getMessage(), $dispatchId);

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_UNSETTLED, null, 'validation_failed');
        }
    }

    private function settleInTransaction(int $intentId, ?int $dispatchId, PaymentIntent $preview): PaymentSettlementOutcome
    {
        $outlet = Outlet::query()->whereKey($preview->outlet_id)->lockForUpdate()->first();

        if (! $outlet instanceof Outlet) {
            throw (new ModelNotFoundException)->setModel(Outlet::class, [$preview->outlet_id]);
        }

        if ($preview->source_type === PaymentIntent::SOURCE_PAYMENT_LINK || $preview->is_shift_bound === false) {
            return $this->settleRemoteInTransaction($intentId, $dispatchId, $outlet, $preview);
        }

        $shift = CashierShift::query()->whereKey($preview->cashier_shift_id)->lockForUpdate()->first();

        if (! $shift instanceof CashierShift) {
            throw (new ModelNotFoundException)->setModel(CashierShift::class, [$preview->cashier_shift_id]);
        }

        if ($preview->source_type === PaymentIntent::SOURCE_ORDER_PAYMENT) {
            return $this->settleOrderPaymentInTransaction($intentId, $dispatchId, $outlet, $shift, $preview);
        }

        $openBill = null;
        $openBillItems = new Collection;
        $equalSplitParent = null;
        $isEqualSplitShare = false;
        $groupIds = [];
        $optionIds = [];
        $productIds = [];
        $variantIds = [];

        if ($preview->source_type === PaymentIntent::SOURCE_OPEN_BILL) {
            $billId = (int) $preview->open_bill_id;
            $billPreview = OpenBill::query()->find($billId);

            if (! $billPreview instanceof OpenBill) {
                throw new PaymentSettlementConflictException('open_bill_not_open', 'The open bill no longer exists.');
            }

            $group = OpenBillGroup::query()->whereKey($billPreview->split_group_id)->lockForUpdate()->first();
            $openBill = OpenBill::query()->whereKey($billId)->lockForUpdate()->first();

            if (! $group instanceof OpenBillGroup || ! $openBill instanceof OpenBill) {
                throw new PaymentSettlementConflictException('open_bill_not_open', 'The open bill or its group no longer exists.');
            }

            if ((int) $openBill->split_group_id !== (int) $group->id) {
                throw new PaymentSettlementConflictException('open_bill_fingerprint_mismatch', 'The bill group changed.');
            }

            if (! $openBill->isOpen()) {
                throw new PaymentSettlementConflictException('open_bill_not_open', 'The bill is no longer open.');
            }

            if ((int) $openBill->version !== (int) $preview->open_bill_version) {
                throw new PaymentSettlementConflictException('open_bill_version_mismatch', 'The bill version changed after the QR was issued.');
            }

            if ($openBill->equal_split_parent_bill_id !== null) {
                $equalSplitParent = OpenBill::query()
                    ->whereKey((int) $openBill->equal_split_parent_bill_id)
                    ->lockForUpdate()
                    ->first();

                if (! $equalSplitParent instanceof OpenBill
                    || (int) $equalSplitParent->split_group_id !== (int) $openBill->split_group_id
                    || $equalSplitParent->status !== OpenBill::STATUS_SPLIT) {
                    throw new PaymentSettlementConflictException('open_bill_not_open', 'The equal split parent bill no longer exists.');
                }

                $isEqualSplitShare = true;
                $fingerprint = $this->snapshots->openBillFingerprint($openBill, new Collection);

                if (! hash_equals((string) $preview->open_bill_fingerprint, $fingerprint)) {
                    throw new PaymentSettlementConflictException('open_bill_fingerprint_mismatch', 'The equal split share changed after the QR was issued.');
                }
            } else {
                $openBillItems = OpenBillItem::query()
                    ->with('modifiers')
                    ->where('open_bill_id', $openBill->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($openBillItems->contains(fn (OpenBillItem $item): bool => $item->status === OpenBillItem::STATUS_DRAFT)) {
                    throw new PaymentSettlementConflictException('open_bill_fingerprint_mismatch', 'The bill has draft items that were not part of the QR.');
                }

                $fired = $openBillItems->where('status', OpenBillItem::STATUS_FIRED)->values();

                if ($fired->isEmpty()) {
                    throw new PaymentSettlementConflictException('open_bill_fingerprint_mismatch', 'The bill has no fired items.');
                }

                $fingerprint = $this->snapshots->openBillFingerprint($openBill, $fired);

                if (! hash_equals((string) $preview->open_bill_fingerprint, $fingerprint)) {
                    throw new PaymentSettlementConflictException('open_bill_fingerprint_mismatch', 'The bill content changed after the QR was issued.');
                }

                foreach ($fired as $item) {
                    $variantIds[] = (int) $item->product_variant_id;
                    $productIds[] = (int) $item->product_id;

                    foreach ($item->modifiers as $modifier) {
                        /** @var OpenBillItemModifier $modifier */
                        $groupIds[] = (int) $modifier->modifier_group_id;
                        $optionIds[] = (int) $modifier->modifier_option_id;
                    }
                }
            }
        } else {
            $cartSnapshot = $preview->cart_snapshot;

            if (! is_array($cartSnapshot) || ! isset($cartSnapshot['items']) || ! is_array($cartSnapshot['items'])) {
                throw new PaymentSettlementConflictException('snapshot_version_unsupported', 'The cart snapshot is missing.');
            }

            foreach ($cartSnapshot['items'] as $cartItem) {
                if (! is_array($cartItem)) {
                    throw new PaymentSettlementConflictException('snapshot_version_unsupported', 'The cart snapshot is malformed.');
                }

                $variantIds[] = (int) ($cartItem['variant_id'] ?? 0);
                $productIds[] = (int) ($cartItem['product_id'] ?? 0);
                $modifiers = is_array($cartItem['modifiers'] ?? null) ? $cartItem['modifiers'] : [];

                foreach ($modifiers as $modifier) {
                    if (is_array($modifier)) {
                        $groupIds[] = (int) ($modifier['group_id'] ?? 0);
                        $optionIds[] = (int) ($modifier['option_id'] ?? 0);
                    }
                }
            }
        }

        $catalog = $this->lockCatalog($groupIds, $optionIds, $productIds, $variantIds);

        $intent = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

        if (! $intent instanceof PaymentIntent) {
            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
        }

        if ($intent->status === PaymentIntent::STATUS_SETTLED && $intent->settled_order_id !== null) {
            $this->markDispatchProcessed($dispatchId, $intent);

            return new PaymentSettlementOutcome(
                PaymentSettlementOutcome::OUTCOME_SETTLED,
                (int) $intent->settled_order_id,
            );
        }

        if ($intent->status === PaymentIntent::STATUS_CAPTURED_UNSETTLED) {
            $this->markDispatchNeedsAttention($dispatchId, $intent, (string) ($intent->unsettled_reason ?? 'captured_unsettled'));

            return new PaymentSettlementOutcome(
                PaymentSettlementOutcome::OUTCOME_UNSETTLED,
                null,
                $intent->unsettled_reason,
            );
        }

        if ($intent->status !== PaymentIntent::STATUS_CAPTURED || $intent->settled_order_id !== null) {
            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
        }

        if ($intent->captured_amount === null || $intent->captured_at === null) {
            throw new PaymentSettlementConflictException('invalid_intent_state', 'The captured intent has no captured amount.');
        }

        if (bccomp((string) $intent->captured_amount, (string) $intent->amount, BcMath::MONEY_SCALE) !== 0) {
            throw new PaymentSettlementConflictException('amount_mismatch', 'Captured amount differs from the intent amount.');
        }

        $settledAfterShiftClose = $shift->status !== CashierShift::STATUS_OPEN;
        $isGracePeriodOrder = false;

        if (! $settledAfterShiftClose) {
            $isGracePeriodOrder = $this->overtime->resolveGracePeriod($shift, $outlet);
        }

        $actor = User::query()->find($intent->created_by_user_id);

        if (! $actor instanceof User) {
            throw new PaymentSettlementConflictException('intent_actor_missing', 'The cashier who created the intent no longer exists.');
        }

        $pricingSnapshot = $intent->pricing_snapshot;

        if (($pricingSnapshot['snapshot_version'] ?? null) !== 1
            || ! is_array($pricingSnapshot['pricing'] ?? null)
            || ! is_array($pricingSnapshot['channel'] ?? null)
            || ! is_array($pricingSnapshot['channel_config'] ?? null)
            || ! is_array($pricingSnapshot['lines'] ?? null)) {
            throw new PaymentSettlementConflictException('snapshot_version_unsupported', 'The pricing snapshot is not supported.');
        }

        $targetFoodCost = OutletCatalogSetting::query()
            ->where('outlet_id', $outlet->id)
            ->value('target_food_cost_percent');
        $targetFoodCost = $targetFoodCost !== null ? (string) $targetFoodCost : null;

        if ($isEqualSplitShare) {
            $prepared = $this->equalSplit->syntheticPrepared($openBill, $equalSplitParent);
            $subtotal = BcMath::round((string) $openBill->equal_split_allocated_subtotal, BcMath::MONEY_SCALE);
            $built = [
                'prepared_items' => $prepared,
                'item_dtos' => [$prepared[0]['item']],
                'priced_lines' => [[
                    'unit_price' => $subtotal,
                    'line_subtotal' => $subtotal,
                    'quantity' => 1,
                    'line_hpp' => null,
                    'hpp_status' => OrderPricingResult::HPP_NOT_APPLICABLE,
                ]],
            ];
        } elseif ($openBill instanceof OpenBill) {
            $built = $this->buildOpenBillPrepared(
                $openBill,
                $openBillItems->where('status', OpenBillItem::STATUS_FIRED)->values(),
                $pricingSnapshot,
                $catalog,
                $targetFoodCost,
            );
        } else {
            $built = $this->buildDirectPrepared(
                is_array($intent->cart_snapshot) ? $intent->cart_snapshot : [],
                $pricingSnapshot,
                $catalog,
                $targetFoodCost,
            );
        }

        $pricing = $this->pricingFromSnapshot($pricingSnapshot, $built['priced_lines']);
        $channelArray = $pricingSnapshot['channel'];
        $configArray = $pricingSnapshot['channel_config'];

        $channel = SalesChannel::withTrashed()->find($pricingSnapshot['sales_channel_id']);

        if (! $channel instanceof SalesChannel) {
            throw new PaymentSettlementConflictException('product_inactive', 'The sales channel no longer exists.');
        }

        $channel->forceFill([
            'code' => (string) ($channelArray['code'] ?? ''),
            'name' => (string) ($channelArray['name'] ?? ''),
            'channel_type' => (string) ($channelArray['channel_type'] ?? ''),
            'is_active' => true,
        ]);

        $channelConfig = new OutletSalesChannel;
        $channelConfig->forceFill([
            'outlet_id' => (int) ($configArray['outlet_id'] ?? $outlet->id),
            'sales_channel_id' => (int) ($configArray['sales_channel_id'] ?? $channel->id),
            'is_active' => true,
            'commission_percent' => (string) ($configArray['commission_percent'] ?? '0.00'),
            'tax_rate_percent' => (string) ($configArray['tax_rate_percent'] ?? '0.00'),
            'service_charge_rate_percent' => (string) ($configArray['service_charge_rate_percent'] ?? '0.00'),
            'tax_inclusive' => (bool) ($configArray['tax_inclusive'] ?? false),
            'service_charge_taxable' => (bool) ($configArray['service_charge_taxable'] ?? false),
            'version' => (int) ($configArray['version'] ?? 0),
        ]);

        $mdr = $this->resolveMdr($intent);
        $capturedAmount = (string) $intent->captured_amount;
        $mdrRate = $mdr['rate'];
        $mdrAmount = $mdr['amount'];
        $netSettlement = $mdrRate instanceof PaymentMdrRate && $mdrAmount !== null
            ? BcMath::round(bcsub($capturedAmount, $mdrAmount, BcMath::SCALE), BcMath::MONEY_SCALE)
            : null;

        $paymentLine = new ProcessedPaymentLine(
            paymentMethod: $intent->payment_method,
            provider: $intent->provider,
            paymentStatus: OrderPayment::STATUS_CAPTURED,
            amount: $capturedAmount,
            cashReceived: null,
            changeAmount: '0.00',
            externalReference: null,
            referenceNumber: null,
            issuerLabel: null,
            cardLast4: null,
            paymentIntentId: (int) $intent->id,
            mdrRateId: $mdrRate instanceof PaymentMdrRate ? (int) $mdrRate->id : null,
            mdrPercentRateSnapshot: $mdrRate instanceof PaymentMdrRate ? (string) $mdrRate->percent_rate : null,
            mdrFixedFeeSnapshot: $mdrRate instanceof PaymentMdrRate ? (string) $mdrRate->fixed_fee : null,
            mdrAmount: $mdrAmount,
            feeBearer: $mdrRate instanceof PaymentMdrRate ? PaymentMdrRate::FEE_BEARER_MERCHANT : null,
            netSettlementAmount: $netSettlement,
            externalPaymentId: $intent->external_payment_id,
        );

        $processed = new ProcessedPayments(
            lines: [$paymentLine],
            roundingAmount: '0.00',
            totalPaid: $capturedAmount,
        );

        $orderData = new CheckoutOrderData(
            channelId: (int) ($pricingSnapshot['sales_channel_id'] ?? $channel->id),
            expectedChannelConfigHash: (string) ($pricingSnapshot['channel_config_hash'] ?? ''),
            expectedGrandTotal: $pricing->grandTotal,
            items: $built['item_dtos'],
            payments: [],
            expectedRoundingMode: null,
            customerNote: is_array($intent->cart_snapshot) && isset($intent->cart_snapshot['customer_note'])
                ? (string) $intent->cart_snapshot['customer_note']
                : null,
        );

        $order = $this->checkout->writeSettledOrder(
            data: $orderData,
            idempotencyKey: PaymentIntent::UUID_PREFIX.$intent->uuid,
            fingerprint: hash('sha256', PaymentIntent::UUID_PREFIX.$intent->uuid),
            actor: $actor,
            outlet: $outlet,
            shift: $shift,
            channel: $channel,
            channelConfig: $channelConfig,
            preparedItems: $built['prepared_items'],
            pricing: $pricing,
            payments: $processed,
            isGracePeriodOrder: $isGracePeriodOrder,
            settledAfterShiftClose: $settledAfterShiftClose,
            equalSplitParentBillId: $isEqualSplitShare ? (int) $equalSplitParent->id : null,
        );

        if ($isEqualSplitShare) {
            $this->openBillSettle->finalizeEqualSplitShare(
                $order,
                $openBill,
                $equalSplitParent,
                $outlet,
                $actor,
                null,
                null,
                '0.00',
                $intent->uuid,
            );
        } elseif ($openBill instanceof OpenBill) {
            $this->openBillSettle->issueSaleOut($order, $openBill, $outlet, $actor);
            $this->reservations->releaseForBill($openBill, OpenBillItemMaterial::RELEASE_BILL_SETTLED);

            $openBill->update([
                'status' => OpenBill::STATUS_SETTLED,
                'settled_order_id' => $order->id,
                'settled_by_user_id' => $actor->id,
                'settled_at' => now(),
                'version' => (int) $openBill->version + 1,
            ]);

            OpenBillEvent::query()->create([
                'outlet_id' => $openBill->outlet_id,
                'open_bill_id' => $openBill->id,
                'event_type' => OpenBillEvent::BILL_SETTLED,
                'actor_user_id' => $actor->id,
                'approved_by_user_id' => null,
                'reason' => null,
                'metadata' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'payment_intent_uuid' => $intent->uuid,
                    'rounding_amount' => '0.00',
                ],
                'idempotency_key' => null,
                'request_fingerprint' => null,
                'occurred_at' => now(),
            ]);

            $this->groups->closeIfNoOpenBills((int) $openBill->split_group_id);
        } else {
            $this->checkout->deductPreparedStock($built['prepared_items'], $order, $outlet, $actor);
            $this->kds->createTicketsForDirectOrder($order, $actor);
        }

        $intent->status = PaymentIntent::STATUS_SETTLED;
        $intent->settled_order_id = $order->id;
        $intent->settled_at = now();
        $intent->settled_after_shift_close = $settledAfterShiftClose;
        $intent->mdr_rate_id = $mdrRate instanceof PaymentMdrRate ? (int) $mdrRate->id : null;
        $intent->estimated_mdr_amount = $mdrAmount;
        $intent->version = (int) $intent->version + 1;
        $intent->save();

        $this->markDispatchProcessed($dispatchId, $intent);

        return new PaymentSettlementOutcome(
            PaymentSettlementOutcome::OUTCOME_SETTLED,
            (int) $order->id,
        );
    }

    /**
     * Settle an off-shift remote payment link intent (PRD-SR-PAY-003 v1.1):
     * the awaiting order already exists with its immutable stock plan, so
     * settlement only attaches the payment, completes the order (SAVEPOINT
     * deferred stock + KDS suppression) and marks the link/intent terminal.
     */
    private function settleRemoteInTransaction(
        int $intentId,
        ?int $dispatchId,
        Outlet $outlet,
        PaymentIntent $preview,
    ): PaymentSettlementOutcome {
        if ($preview->order_id === null) {
            throw new PaymentSettlementConflictException('order_not_found', 'The remote payment intent has no order link.');
        }

        // Canonical lock order: outlets (already locked) -> orders -> payment_links -> payment_intents.
        $order = Order::query()
            ->where('outlet_id', $outlet->id)
            ->whereKey((int) $preview->order_id)
            ->lockForUpdate()
            ->first();

        if (! $order instanceof Order) {
            throw new PaymentSettlementConflictException('order_not_found', 'The remote order for this payment no longer exists.');
        }

        $links = PaymentLink::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $link = $preview->payment_link_id !== null
            ? $links->firstWhere('id', (int) $preview->payment_link_id)
            : null;

        if ($link instanceof PaymentLink && (int) $link->outlet_id !== (int) $outlet->id) {
            $link = null;
        }

        $superseding = $preview->source_type === PaymentIntent::SOURCE_PAYMENT_LINK
            ? $links->first(static fn (PaymentLink $candidate): bool => $candidate->id !== $link?->id
                && in_array($candidate->status, [PaymentLink::STATUS_ACTIVE, PaymentLink::STATUS_PAID], true))
            : null;

        $intent = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

        if (! $intent instanceof PaymentIntent) {
            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
        }

        if ($intent->status === PaymentIntent::STATUS_SETTLED && $intent->settled_order_id !== null) {
            $this->markDispatchProcessed($dispatchId, $intent);

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SETTLED, (int) $intent->settled_order_id);
        }

        if ($intent->status === PaymentIntent::STATUS_CAPTURED_UNSETTLED) {
            $this->markDispatchNeedsAttention($dispatchId, $intent, (string) ($intent->unsettled_reason ?? 'captured_unsettled'));

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_UNSETTLED, null, $intent->unsettled_reason);
        }

        if ($intent->status !== PaymentIntent::STATUS_CAPTURED || $intent->settled_order_id !== null) {
            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
        }

        if ($intent->captured_amount === null || $intent->captured_at === null) {
            throw new PaymentSettlementConflictException('invalid_intent_state', 'The captured intent has no captured amount.');
        }

        if (bccomp((string) $intent->captured_amount, (string) $intent->amount, BcMath::MONEY_SCALE) !== 0) {
            throw new PaymentSettlementConflictException('amount_mismatch', 'Captured amount differs from the intent amount.');
        }

        if (bccomp((string) $intent->captured_amount, (string) $order->grand_total, BcMath::MONEY_SCALE) !== 0) {
            throw new PaymentSettlementConflictException('amount_mismatch', 'Captured amount differs from the remote order total.');
        }

        if ($preview->source_type === PaymentIntent::SOURCE_PAYMENT_LINK) {
            $lateReason = $this->lateRemoteSettlementReason($link, $superseding, $order);

            if ($lateReason !== null) {
                return $this->markRemoteCapturedUnsettled(
                    $intent,
                    $order,
                    $link,
                    $lateReason,
                    $superseding instanceof PaymentLink ? (int) $superseding->id : null,
                    $dispatchId,
                );
            }
        } elseif ($order->status !== Order::STATUS_AWAITING_REMOTE_PAYMENT) {
            throw new PaymentSettlementConflictException(
                $order->status === Order::STATUS_COMPLETED ? 'order_already_paid' : 'order_not_payable',
                'The remote order is no longer awaiting payment.',
            );
        }

        $actor = User::query()->find($intent->created_by_user_id);

        if (! $actor instanceof User) {
            throw new PaymentSettlementConflictException('intent_actor_missing', 'The staff user who created the remote payment no longer exists.');
        }

        $captured = BcMath::round((string) $intent->captured_amount, BcMath::MONEY_SCALE);
        $mdr = $this->resolveMdr($intent);
        $mdrRate = $mdr['rate'];
        $mdrAmount = $mdr['amount'];
        $netSettlement = $mdrRate instanceof PaymentMdrRate && $mdrAmount !== null
            ? BcMath::round(bcsub($captured, $mdrAmount, BcMath::SCALE), BcMath::MONEY_SCALE)
            : null;
        $instruction = is_array($intent->instruction_payload) ? $intent->instruction_payload : [];
        $reference = $instruction['va_number'] ?? $instruction['bill_key'] ?? null;
        $cardLast4 = null;

        if (is_string($intent->masked_card) && preg_match('/(\d{4})\D*$/', $intent->masked_card, $match) === 1) {
            $cardLast4 = $match[1];
        }

        $issuerLabel = $intent->channel_provider ?? $intent->card_bank ?? $intent->card_type;

        OrderPayment::query()->create([
            'order_id' => $order->id,
            'payment_method' => $intent->payment_method,
            'provider' => $intent->provider,
            'payment_status' => OrderPayment::STATUS_CAPTURED,
            'amount' => $captured,
            'applied_amount' => $captured,
            'tendered_amount' => $captured,
            'status' => OrderPayment::STATUS_POSTED,
            'cash_received' => null,
            'change_amount' => '0.00',
            'external_reference' => null,
            'reference_number' => is_string($reference) && $reference !== '' ? mb_substr($reference, 0, 64) : null,
            'issuer_label' => is_string($issuerLabel) && $issuerLabel !== '' ? mb_substr($issuerLabel, 0, 32) : null,
            'card_last4' => $cardLast4,
            'recorded_by_user_id' => $actor->id,
            'paid_at' => now(),
            'payment_intent_id' => $intent->id,
            'mdr_rate_id' => $mdrRate instanceof PaymentMdrRate ? (int) $mdrRate->id : null,
            'mdr_percent_rate_snapshot' => $mdrRate instanceof PaymentMdrRate ? (string) $mdrRate->percent_rate : null,
            'mdr_fixed_fee_snapshot' => $mdrRate instanceof PaymentMdrRate ? (string) $mdrRate->fixed_fee : null,
            'mdr_amount' => $mdrAmount,
            'fee_bearer' => $mdrRate instanceof PaymentMdrRate ? PaymentMdrRate::FEE_BEARER_MERCHANT : null,
            'net_settlement_amount' => $netSettlement,
            'external_payment_id' => $intent->external_payment_id,
            'idempotency_key' => null,
        ]);

        $this->orderCompletion->complete($order->fresh(), $outlet, $actor, $intent->uuid);

        if ($link instanceof PaymentLink) {
            $link->status = PaymentLink::STATUS_PAID;
            $link->paid_at = now();
            $link->save();

            PaymentChannelEvent::query()->create([
                'outlet_id' => $outlet->id,
                'payment_intent_id' => $intent->id,
                'payment_link_id' => $link->id,
                'order_id' => $order->id,
                'event_type' => 'link_paid',
                'actor_id' => null,
                'payload' => [
                    'payment_intent_uuid' => $intent->uuid,
                    'payment_method' => $intent->payment_method,
                ],
            ]);
        }

        $intent->status = PaymentIntent::STATUS_SETTLED;
        $intent->settled_order_id = $order->id;
        $intent->settled_at = now();
        $intent->settled_after_shift_close = false;
        $intent->mdr_rate_id = $mdrRate instanceof PaymentMdrRate ? (int) $mdrRate->id : null;
        $intent->estimated_mdr_amount = $mdrAmount;
        $intent->version = (int) $intent->version + 1;
        $intent->save();

        $this->markDispatchProcessed($dispatchId, $intent);

        return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SETTLED, (int) $order->id);
    }

    private function lateRemoteSettlementReason(
        ?PaymentLink $link,
        ?PaymentLink $superseding,
        Order $order,
    ): ?string {
        if (! $link instanceof PaymentLink) {
            return 'payment_link_not_found';
        }

        if ($link->status !== PaymentLink::STATUS_ACTIVE) {
            return 'payment_link_'.$link->status;
        }

        if ($superseding instanceof PaymentLink) {
            return 'payment_link_superseded';
        }

        if ($order->status !== Order::STATUS_AWAITING_REMOTE_PAYMENT) {
            return $order->status === Order::STATUS_COMPLETED ? 'order_already_paid' : 'order_not_payable';
        }

        return null;
    }

    private function markRemoteCapturedUnsettled(
        PaymentIntent $intent,
        Order $order,
        ?PaymentLink $link,
        string $reason,
        ?int $supersedingLinkId,
        ?int $dispatchId,
    ): PaymentSettlementOutcome {
        $linkStatus = $link instanceof PaymentLink ? $link->status : 'missing';
        $detail = sprintf(
            'Late settlement captured for payment link #%s (status %s; superseding link #%s), order status %s.',
            $link instanceof PaymentLink ? (string) $link->id : 'none',
            $linkStatus,
            $supersedingLinkId !== null ? (string) $supersedingLinkId : 'none',
            $order->status,
        );

        $intent->status = PaymentIntent::STATUS_CAPTURED_UNSETTLED;
        $intent->unsettled_reason = $reason;
        $intent->unsettled_detail = mb_substr($detail, 0, 4000);
        $intent->version = (int) $intent->version + 1;
        $intent->save();

        PaymentChannelEvent::query()->create([
            'outlet_id' => $intent->outlet_id,
            'payment_intent_id' => $intent->id,
            'payment_link_id' => $link instanceof PaymentLink ? (int) $link->id : $intent->payment_link_id,
            'order_id' => $order->id,
            'event_type' => PaymentChannelEvent::TYPE_LATE_SETTLEMENT_CAPTURED,
            'actor_id' => null,
            'payload' => [
                'payment_intent_uuid' => $intent->uuid,
                'payment_method' => $intent->payment_method,
                'captured_amount' => $intent->captured_amount !== null ? (string) $intent->captured_amount : null,
                'reason' => $reason,
                'payment_link_status' => $linkStatus,
                'superseding_payment_link_id' => $supersedingLinkId,
                'order_status' => $order->status,
            ],
        ]);

        $this->markDispatchNeedsAttention($dispatchId, $intent, $reason, $detail);

        return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_UNSETTLED, null, $reason);
    }

    /**
     * Settle a QRIS leg for an existing partially_paid order. Lock order:
     * outlets -> cashier_shifts -> orders -> payments -> payment_intents.
     * If the order was already completed by manual cash/EDC first, the
     * conflict is caught by the outer handler and the captured QRIS becomes
     * captured_unsettled (DL-MIX1-04).
     */
    private function settleOrderPaymentInTransaction(
        int $intentId,
        ?int $dispatchId,
        Outlet $outlet,
        CashierShift $shift,
        PaymentIntent $preview,
    ): PaymentSettlementOutcome {
        if ($preview->order_id === null) {
            throw new PaymentSettlementConflictException('order_not_found', 'The order payment intent has no order link.');
        }

        $order = Order::query()
            ->where('outlet_id', $outlet->id)
            ->whereKey((int) $preview->order_id)
            ->lockForUpdate()
            ->first();

        if (! $order instanceof Order) {
            throw new PaymentSettlementConflictException('order_not_found', 'The order for this QRIS payment no longer exists.');
        }

        $intent = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

        if (! $intent instanceof PaymentIntent) {
            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
        }

        if ($intent->status === PaymentIntent::STATUS_SETTLED) {
            $this->markDispatchProcessed($dispatchId, $intent);

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SETTLED, (int) $order->id);
        }

        if ($intent->status === PaymentIntent::STATUS_CAPTURED_UNSETTLED) {
            $this->markDispatchNeedsAttention($dispatchId, $intent, (string) ($intent->unsettled_reason ?? 'captured_unsettled'));

            return new PaymentSettlementOutcome(
                PaymentSettlementOutcome::OUTCOME_UNSETTLED,
                null,
                $intent->unsettled_reason,
            );
        }

        if ($intent->status !== PaymentIntent::STATUS_CAPTURED) {
            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
        }

        if ($intent->captured_amount === null || $intent->captured_at === null) {
            throw new PaymentSettlementConflictException('invalid_intent_state', 'The captured intent has no captured amount.');
        }

        if (bccomp((string) $intent->captured_amount, (string) $intent->amount, BcMath::MONEY_SCALE) !== 0) {
            throw new PaymentSettlementConflictException('amount_mismatch', 'Captured amount differs from the intent amount.');
        }

        if ($order->status !== Order::STATUS_PARTIALLY_PAID) {
            throw new PaymentSettlementConflictException(
                $order->status === Order::STATUS_COMPLETED ? 'order_already_paid' : 'order_not_payable',
                'The order is no longer awaiting a QRIS payment.',
            );
        }

        $captured = BcMath::round((string) $intent->captured_amount, BcMath::MONEY_SCALE);
        $remaining = BcMath::round((string) $order->remaining_amount, BcMath::MONEY_SCALE);

        if (bccomp($captured, $remaining, BcMath::MONEY_SCALE) > 0) {
            throw new PaymentSettlementConflictException(
                'amount_exceeds_remaining',
                "Captured QRIS amount {$captured} exceeds the order remaining balance {$remaining}.",
            );
        }

        $actor = User::query()->find($intent->created_by_user_id);

        if (! $actor instanceof User) {
            throw new PaymentSettlementConflictException('intent_actor_missing', 'The cashier who created the intent no longer exists.');
        }

        $mdr = $this->resolveMdr($intent);
        $mdrRate = $mdr['rate'];
        $mdrAmount = $mdr['amount'];
        $netSettlement = $mdrRate instanceof PaymentMdrRate && $mdrAmount !== null
            ? BcMath::round(bcsub($captured, $mdrAmount, BcMath::SCALE), BcMath::MONEY_SCALE)
            : null;

        OrderPayment::query()->create([
            'order_id' => $order->id,
            'payment_method' => OrderPayment::METHOD_QRIS,
            'provider' => $intent->provider,
            'payment_status' => OrderPayment::STATUS_CAPTURED,
            'amount' => $captured,
            'applied_amount' => $captured,
            'tendered_amount' => $captured,
            'status' => OrderPayment::STATUS_POSTED,
            'cash_received' => null,
            'change_amount' => '0.00',
            'external_reference' => null,
            'reference_number' => $intent->external_payment_id,
            'issuer_label' => null,
            'card_last4' => null,
            'recorded_by_user_id' => $actor->id,
            'paid_at' => now(),
            'payment_intent_id' => $intent->id,
            'mdr_rate_id' => $mdrRate instanceof PaymentMdrRate ? (int) $mdrRate->id : null,
            'mdr_percent_rate_snapshot' => $mdrRate instanceof PaymentMdrRate ? (string) $mdrRate->percent_rate : null,
            'mdr_fixed_fee_snapshot' => $mdrRate instanceof PaymentMdrRate ? (string) $mdrRate->fixed_fee : null,
            'mdr_amount' => $mdrAmount,
            'fee_bearer' => $mdrRate instanceof PaymentMdrRate ? PaymentMdrRate::FEE_BEARER_MERCHANT : null,
            'net_settlement_amount' => $netSettlement,
            'external_payment_id' => $intent->external_payment_id,
            'idempotency_key' => null,
        ]);

        $newPaid = BcMath::round(bcadd((string) $order->paid_amount, $captured, BcMath::SCALE), BcMath::MONEY_SCALE);
        $newRemaining = BcMath::round(bcsub($remaining, $captured, BcMath::SCALE), BcMath::MONEY_SCALE);

        $order->update([
            'paid_amount' => $newPaid,
            'remaining_amount' => $newRemaining,
            'version' => (int) $order->version + 1,
        ]);

        if (bccomp($newRemaining, '0', BcMath::MONEY_SCALE) === 0) {
            $this->orderCompletion->complete($order->fresh(), $outlet, $actor, $intent->uuid);
        }

        $intent->status = PaymentIntent::STATUS_SETTLED;
        $intent->settled_order_id = null;
        $intent->settled_at = now();
        $intent->settled_after_shift_close = $shift->status !== CashierShift::STATUS_OPEN;
        $intent->mdr_rate_id = $mdrRate instanceof PaymentMdrRate ? (int) $mdrRate->id : null;
        $intent->estimated_mdr_amount = $mdrAmount;
        $intent->version = (int) $intent->version + 1;
        $intent->save();

        $this->markDispatchProcessed($dispatchId, $intent);

        return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SETTLED, (int) $order->id);
    }

    /**
     * @param  array<string, mixed>  $pricingSnapshot
     * @param  array{groups: Collection<int, ModifierGroup>, options: Collection<int, ModifierOption>, products: Collection<int, Product>, variants: Collection<int, ProductVariant>}  $catalog
     * @return array{
     *     prepared_items: list<array<string, mixed>>,
     *     item_dtos: list<CheckoutOrderItemData>,
     *     priced_lines: list<array<string, mixed>>
     * }
     */
    private function buildDirectPrepared(
        array $cartSnapshot,
        array $pricingSnapshot,
        array $catalog,
        ?string $targetFoodCostPercent,
    ): array {
        $cartItems = $cartSnapshot['items'] ?? null;

        if (! is_array($cartItems) || $cartItems === []) {
            throw new PaymentSettlementConflictException('snapshot_version_unsupported', 'The cart snapshot has no items.');
        }

        $preparedItems = [];
        $itemDtos = [];
        $pricedLines = [];

        foreach ($cartItems as $cartItem) {
            if (! is_array($cartItem)) {
                throw new PaymentSettlementConflictException('snapshot_version_unsupported', 'The cart snapshot is malformed.');
            }

            $variantId = (int) ($cartItem['variant_id'] ?? 0);
            $productId = (int) ($cartItem['product_id'] ?? 0);
            $variant = $catalog['variants']->get($variantId);
            $product = $catalog['products']->get($productId);

            if (! $variant instanceof ProductVariant || ! $product instanceof Product
                || $variant->trashed() || $product->trashed()
                || ! $variant->is_active || ! $product->is_active) {
                throw new PaymentSettlementConflictException('product_inactive', 'A product or variant in the cart is no longer active.');
            }

            $variant->setRelation('product', $product);
            $selectedModifiers = $this->selectedModifiersFromSnapshot(
                is_array($cartItem['modifiers'] ?? null) ? $cartItem['modifiers'] : [],
                $catalog,
            );

            $options = array_map(static fn (array $modifier): ModifierOption => $modifier['option'], $selectedModifiers);
            $unitPrice = BcMath::round((string) ($cartItem['unit_price'] ?? $pricingSnapshot['lines'][count($pricedLines)]['unit_price'] ?? '0'), BcMath::MONEY_SCALE);
            $quantity = (int) ($cartItem['quantity'] ?? 0);
            $lineSubtotal = BcMath::round((string) ($cartItem['line_subtotal'] ?? bcmul($unitPrice, (string) $quantity, BcMath::SCALE)), BcMath::MONEY_SCALE);

            $cost = $this->lineCosts->resolve(
                $variant,
                $options,
                (string) $product->stock_mode,
                $unitPrice,
                $targetFoodCostPercent,
            );

            $lineHpp = $cost['hpp'] !== null
                ? BcMath::round(bcmul($cost['hpp'], (string) $quantity, BcMath::SCALE), BcMath::MONEY_SCALE)
                : null;

            $itemDto = new CheckoutOrderItemData(
                variantId: $variantId,
                quantity: $quantity,
                selectedOptionIds: array_map(static fn (array $m): int => (int) $m['option_id'], $selectedModifiers),
                notes: isset($cartItem['notes']) ? (string) $cartItem['notes'] : null,
            );

            $itemDtos[] = $itemDto;
            $preparedItems[] = [
                'item' => $itemDto,
                'variant' => $variant,
                'product' => $product,
                'selected_modifiers' => $selectedModifiers,
                'unit_base_price' => (string) ($cartItem['unit_base_price'] ?? $unitPrice),
                'unit_modifiers_total' => (string) ($cartItem['unit_modifiers_total'] ?? '0.00'),
                'unit_price' => $unitPrice,
                'is_taxable' => (bool) ($cartItem['is_taxable'] ?? true),
                'is_service_chargeable' => (bool) ($cartItem['is_service_chargeable'] ?? true),
                'resolved_recipe' => $cost['recipe'],
                'hpp_status' => $cost['status'],
                'unit_hpp' => $cost['hpp'],
                'product_name_snapshot' => (string) ($cartItem['product_name_snapshot'] ?? $product->name),
                'variant_name_snapshot' => (string) ($cartItem['variant_name_snapshot'] ?? $variant->name),
                'sku_snapshot' => (string) ($cartItem['sku_snapshot'] ?? $variant->sku),
            ];

            $pricedLines[] = [
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'line_subtotal' => $lineSubtotal,
                'line_hpp' => $lineHpp,
                'hpp_status' => $cost['status'],
            ];
        }

        return [
            'prepared_items' => $preparedItems,
            'item_dtos' => $itemDtos,
            'priced_lines' => $pricedLines,
        ];
    }

    /**
     * @param  Collection<int, OpenBillItem>  $items
     * @param  array<string, mixed>  $pricingSnapshot
     * @param  array{groups: Collection<int, ModifierGroup>, options: Collection<int, ModifierOption>, products: Collection<int, Product>, variants: Collection<int, ProductVariant>}  $catalog
     * @return array{
     *     prepared_items: list<array<string, mixed>>,
     *     item_dtos: list<CheckoutOrderItemData>,
     *     priced_lines: list<array<string, mixed>>
     * }
     */
    private function buildOpenBillPrepared(
        OpenBill $bill,
        Collection $items,
        array $pricingSnapshot,
        array $catalog,
        ?string $targetFoodCostPercent,
    ): array {
        $snapshotLines = [];

        foreach ($pricingSnapshot['lines'] as $line) {
            if (is_array($line) && isset($line['ref'])) {
                $snapshotLines[(int) $line['ref']] = $line;
            }
        }

        $preparedItems = [];
        $itemDtos = [];
        $pricedLines = [];

        foreach ($items as $item) {
            $variant = $catalog['variants']->get((int) $item->product_variant_id);
            $product = $catalog['products']->get((int) $item->product_id);

            if (! $variant instanceof ProductVariant || ! $product instanceof Product
                || $variant->trashed() || $product->trashed()
                || ! $variant->is_active || ! $product->is_active) {
                throw new PaymentSettlementConflictException('product_inactive', 'A product or variant in the open bill is no longer active.');
            }

            $variant->setRelation('product', $product);
            $modifierSnapshot = [];

            foreach ($item->modifiers as $modifier) {
                /** @var OpenBillItemModifier $modifier */
                $modifierSnapshot[] = [
                    'group_id' => (int) $modifier->modifier_group_id,
                    'option_id' => (int) $modifier->modifier_option_id,
                    'group_name' => (string) $modifier->group_name_snapshot,
                    'option_name' => (string) $modifier->option_name_snapshot,
                    'price_delta' => (string) $modifier->price_delta_snapshot,
                ];
            }

            $selectedModifiers = $this->selectedModifiersFromSnapshot($modifierSnapshot, $catalog);
            $options = array_map(static fn (array $modifier): ModifierOption => $modifier['option'], $selectedModifiers);
            $lineSnapshot = $snapshotLines[(int) $item->id] ?? null;

            if (! is_array($lineSnapshot)) {
                throw new PaymentSettlementConflictException('open_bill_fingerprint_mismatch', 'The open bill pricing snapshot does not match the bill items.');
            }

            $unitPrice = BcMath::round((string) ($lineSnapshot['unit_price'] ?? '0'), BcMath::MONEY_SCALE);
            $quantity = (int) $item->quantity;
            $lineSubtotal = BcMath::round((string) ($lineSnapshot['line_subtotal'] ?? '0'), BcMath::MONEY_SCALE);

            $cost = $this->lineCosts->resolve(
                $variant,
                $options,
                (string) $product->stock_mode,
                $unitPrice,
                $targetFoodCostPercent,
            );

            $lineHpp = $cost['hpp'] !== null
                ? BcMath::round(bcmul($cost['hpp'], (string) $quantity, BcMath::SCALE), BcMath::MONEY_SCALE)
                : null;

            $itemDto = new CheckoutOrderItemData(
                variantId: (int) $variant->id,
                quantity: $quantity,
                selectedOptionIds: array_map(static fn (array $m): int => (int) $m['option_id'], $selectedModifiers),
                notes: $item->notes,
            );

            $itemDtos[] = $itemDto;
            $preparedItems[] = [
                'item' => $itemDto,
                'variant' => $variant,
                'product' => $product,
                'selected_modifiers' => $selectedModifiers,
                'unit_base_price' => (string) $item->unit_price_snapshot,
                'unit_modifiers_total' => (string) $item->modifiers_unit_total_snapshot,
                'unit_price' => $unitPrice,
                'is_taxable' => true,
                'is_service_chargeable' => true,
                'resolved_recipe' => $cost['recipe'],
                'hpp_status' => $cost['status'],
                'unit_hpp' => $cost['hpp'],
                'product_name_snapshot' => (string) $item->product_name_snapshot,
                'variant_name_snapshot' => (string) $item->variant_name_snapshot,
                'sku_snapshot' => (string) $item->sku_snapshot,
            ];

            $pricedLines[] = [
                'unit_price' => $unitPrice,
                'quantity' => $quantity,
                'line_subtotal' => $lineSubtotal,
                'line_hpp' => $lineHpp,
                'hpp_status' => $cost['status'],
            ];
        }

        return [
            'prepared_items' => $preparedItems,
            'item_dtos' => $itemDtos,
            'priced_lines' => $pricedLines,
        ];
    }

    /**
     * @param  array<int, mixed>  $modifiers
     * @param  array{groups: Collection<int, ModifierGroup>, options: Collection<int, ModifierOption>, products: Collection<int, Product>, variants: Collection<int, ProductVariant>}  $catalog
     * @return list<array{group: ModifierGroup, option: ModifierOption, option_id: int, group_id: int, option_name: string, group_name: string, price_delta: string}>
     */
    private function selectedModifiersFromSnapshot(array $modifiers, array $catalog): array
    {
        $selected = [];

        foreach ($modifiers as $modifier) {
            if (! is_array($modifier)) {
                throw new PaymentSettlementConflictException('product_inactive', 'A modifier snapshot is malformed.');
            }

            $groupId = (int) ($modifier['group_id'] ?? 0);
            $optionId = (int) ($modifier['option_id'] ?? 0);
            $group = $catalog['groups']->get($groupId);
            $option = $catalog['options']->get($optionId);

            if (! $group instanceof ModifierGroup || ! $option instanceof ModifierOption
                || $group->trashed() || $option->trashed()
                || ! $group->is_active || ! $option->is_active) {
                throw new PaymentSettlementConflictException('product_inactive', 'A modifier in the order is no longer active.');
            }

            $selected[] = [
                'group' => $group,
                'option' => $option,
                'option_id' => $optionId,
                'group_id' => $groupId,
                'option_name' => (string) ($modifier['option_name'] ?? $option->name),
                'group_name' => (string) ($modifier['group_name'] ?? $group->name),
                'price_delta' => BcMath::round((string) ($modifier['price_delta'] ?? '0'), BcMath::MONEY_SCALE),
            ];
        }

        return $selected;
    }

    /**
     * @param  list<int>  $groupIds
     * @param  list<int>  $optionIds
     * @param  list<int>  $productIds
     * @param  list<int>  $variantIds
     * @return array{
     *     groups: Collection<int, ModifierGroup>,
     *     options: Collection<int, ModifierOption>,
     *     products: Collection<int, Product>,
     *     variants: Collection<int, ProductVariant>
     * }
     */
    private function lockCatalog(array $groupIds, array $optionIds, array $productIds, array $variantIds): array
    {
        $groupIds = array_values(array_unique(array_filter($groupIds, static fn (int $id): bool => $id > 0)));
        $optionIds = array_values(array_unique(array_filter($optionIds, static fn (int $id): bool => $id > 0)));
        $productIds = array_values(array_unique(array_filter($productIds, static fn (int $id): bool => $id > 0)));
        $variantIds = array_values(array_unique(array_filter($variantIds, static fn (int $id): bool => $id > 0)));

        sort($groupIds, SORT_NUMERIC);
        sort($optionIds, SORT_NUMERIC);
        sort($productIds, SORT_NUMERIC);
        sort($variantIds, SORT_NUMERIC);

        $groups = $groupIds === []
            ? new Collection
            : ModifierGroup::withTrashed()->whereIn('id', $groupIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $options = $optionIds === []
            ? new Collection
            : ModifierOption::withTrashed()->whereIn('id', $optionIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $products = $productIds === []
            ? new Collection
            : Product::withTrashed()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $variants = $variantIds === []
            ? new Collection
            : ProductVariant::withTrashed()->whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [
            'groups' => $groups,
            'options' => $options,
            'products' => $products,
            'variants' => $variants,
        ];
    }

    /**
     * @param  array<string, mixed>  $pricingSnapshot
     * @param  list<array<string, mixed>>  $pricedLines
     */
    private function pricingFromSnapshot(array $pricingSnapshot, array $pricedLines): OrderPricingResult
    {
        $lines = [];
        $hppSum = '0';
        $statuses = [];

        foreach ($pricedLines as $line) {
            $lineHpp = $line['line_hpp'] !== null ? (string) $line['line_hpp'] : null;
            $status = (string) $line['hpp_status'];

            if ($lineHpp !== null) {
                $hppSum = bcadd($hppSum, $lineHpp, BcMath::SCALE);
            }

            $statuses[] = $status;
            $lines[] = new PricedLine(
                unitPrice: (string) $line['unit_price'],
                lineSubtotal: (string) $line['line_subtotal'],
                lineHpp: $lineHpp,
                hppStatus: $status,
            );
        }

        $unique = array_values(array_unique($statuses));
        $hppStatus = match (true) {
            in_array(OrderPricingResult::HPP_MISSING_RECIPE, $unique, true) => OrderPricingResult::HPP_MISSING_RECIPE,
            in_array(OrderPricingResult::HPP_INCOMPLETE, $unique, true) => OrderPricingResult::HPP_INCOMPLETE,
            $unique === [OrderPricingResult::HPP_NOT_APPLICABLE] => OrderPricingResult::HPP_NOT_APPLICABLE,
            default => OrderPricingResult::HPP_COMPLETE,
        };

        $totalHpp = in_array($hppStatus, [OrderPricingResult::HPP_COMPLETE, OrderPricingResult::HPP_NOT_APPLICABLE], true)
            ? BcMath::round($hppSum, BcMath::MONEY_SCALE)
            : null;

        $data = $pricingSnapshot['pricing'];

        return new OrderPricingResult(
            lines: $lines,
            subtotalAmount: (string) $data['subtotal_amount'],
            serviceChargeAmount: (string) $data['service_charge_amount'],
            itemTaxAmount: (string) $data['item_tax_amount'],
            serviceChargeTaxAmount: (string) $data['service_charge_tax_amount'],
            taxAmount: (string) $data['tax_amount'],
            roundingAmount: (string) $data['rounding_amount'],
            grandTotal: (string) $data['grand_total'],
            commissionAmount: (string) $data['commission_amount'],
            netProceeds: (string) $data['net_proceeds'],
            merchantPayoutEstimate: (string) $data['merchant_payout_estimate'],
            totalHpp: $totalHpp,
            hppStatus: $hppStatus,
        );
    }

    /**
     * @return array{rate: ?PaymentMdrRate, amount: ?string}
     */
    private function resolveMdr(PaymentIntent $intent): array
    {
        $capturedAt = $intent->captured_at ?? now();
        $amount = (string) $intent->captured_amount;

        $rate = PaymentMdrRate::query()
            ->where('provider', $intent->provider)
            ->where('payment_method', $intent->payment_method)
            ->where(function ($query) use ($intent): void {
                $query->where('outlet_id', $intent->outlet_id)->orWhereNull('outlet_id');
            })
            ->where('min_amount', '<=', $amount)
            ->where(function ($query) use ($amount): void {
                $query->whereNull('max_amount')->orWhere('max_amount', '>=', $amount);
            })
            ->where('effective_from', '<=', $capturedAt)
            ->where(function ($query) use ($capturedAt): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $capturedAt);
            })
            ->orderByRaw('CASE WHEN outlet_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if (! $rate instanceof PaymentMdrRate) {
            return ['rate' => null, 'amount' => null];
        }

        $percentFee = bcdiv(bcmul($amount, (string) $rate->percent_rate, BcMath::SCALE), '100', BcMath::SCALE);
        $mdr = BcMath::round(bcadd($percentFee, (string) $rate->fixed_fee, BcMath::SCALE), BcMath::MONEY_SCALE);

        return ['rate' => $rate, 'amount' => $mdr];
    }

    private function resolveSkipped(int $intentId, ?int $dispatchId): PaymentSettlementOutcome
    {
        return DB::transaction(function () use ($intentId, $dispatchId): PaymentSettlementOutcome {
            $intent = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

            if (! $intent instanceof PaymentIntent) {
                return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
            }

            if ($intent->status === PaymentIntent::STATUS_SETTLED) {
                $this->markDispatchProcessed($dispatchId, $intent);

                return new PaymentSettlementOutcome(
                    PaymentSettlementOutcome::OUTCOME_SETTLED,
                    $intent->settled_order_id !== null
                        ? (int) $intent->settled_order_id
                        : ($intent->order_id !== null ? (int) $intent->order_id : null),
                );
            }

            if ($intent->status === PaymentIntent::STATUS_CAPTURED_UNSETTLED) {
                $this->markDispatchNeedsAttention(
                    $dispatchId,
                    $intent,
                    (string) ($intent->unsettled_reason ?? 'captured_unsettled'),
                );

                return new PaymentSettlementOutcome(
                    PaymentSettlementOutcome::OUTCOME_UNSETTLED,
                    null,
                    $intent->unsettled_reason,
                );
            }

            return new PaymentSettlementOutcome(PaymentSettlementOutcome::OUTCOME_SKIPPED);
        });
    }

    private function markCapturedUnsettled(int $intentId, string $reason, ?string $detail, ?int $dispatchId): void
    {
        DB::transaction(function () use ($intentId, $reason, $detail, $dispatchId): void {
            $intent = PaymentIntent::query()->whereKey($intentId)->lockForUpdate()->first();

            if (! $intent instanceof PaymentIntent) {
                return;
            }

            if ($intent->status === PaymentIntent::STATUS_CAPTURED && $intent->settled_order_id === null) {
                $intent->status = PaymentIntent::STATUS_CAPTURED_UNSETTLED;
                $intent->unsettled_reason = $reason;
                $intent->unsettled_detail = $detail !== null ? mb_substr($detail, 0, 4000) : null;
                $intent->version = (int) $intent->version + 1;
                $intent->save();
            }

            if ($dispatchId !== null) {
                $this->markDispatchNeedsAttention($dispatchId, $intent, $reason, $detail);
            }
        });
    }

    private function markDispatchProcessed(?int $dispatchId, PaymentIntent $intent): void
    {
        if ($dispatchId === null) {
            return;
        }

        PaymentEventDispatch::query()->whereKey($dispatchId)->update([
            'status' => PaymentEventDispatch::STATUS_PROCESSED,
            'payment_intent_id' => (int) $intent->id,
            'attempts' => DB::raw('attempts + 1'),
            'last_error_code' => null,
            'last_error_message' => null,
            'next_retry_at' => null,
            'processed_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function markDispatchNeedsAttention(
        ?int $dispatchId,
        PaymentIntent $intent,
        string $reason,
        ?string $detail = null,
    ): void {
        if ($dispatchId === null) {
            return;
        }

        PaymentEventDispatch::query()->whereKey($dispatchId)->update([
            'status' => PaymentEventDispatch::STATUS_NEEDS_ATTENTION,
            'payment_intent_id' => (int) $intent->id,
            'attempts' => DB::raw('attempts + 1'),
            'last_error_code' => mb_substr($reason, 0, 64),
            'last_error_message' => $detail !== null ? mb_substr($detail, 0, 2000) : null,
            'next_retry_at' => null,
            'updated_at' => now(),
        ]);
    }
}
