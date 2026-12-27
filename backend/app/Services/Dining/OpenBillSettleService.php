<?php

declare(strict_types=1);

namespace App\Services\Dining;

use App\Contracts\Payments\PaymentProcessorInterface;
use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\DTOs\Order\CheckoutOrderData;
use App\DTOs\Order\CheckoutOrderItemData;
use App\DTOs\Order\CheckoutPaymentData;
use App\DTOs\Payment\PaymentContext;
use App\DTOs\Payment\PaymentLineData;
use App\DTOs\StockMovementData;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\OrderCatalogChangedException;
use App\Exceptions\OrderInsufficientStockException;
use App\Exceptions\ShiftVersionConflictException;
use App\Models\CashierShift;
use App\Models\ModifierOption;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPaymentEvent;
use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\OutletSalesChannel;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\Order\OrderCheckoutService;
use App\Services\Order\OrderLineCostResolver;
use App\Services\Order\OrderPricingService;
use App\Services\Payment\PaymentIntentBlockerService;
use App\Services\Payment\TenderProcessor;
use App\Services\Shift\ShiftOvertimeGuard;
use App\Support\BcMath;
use App\Support\OrderStockReference;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Settle an Open Bill into one immutable Order (PRD-SR-OBL-001).
 *
 * Prices and channel rates come from the bill snapshots, never from the live
 * catalog, so a rate change after opening never blocks the guest. The order is
 * written through the shared writer, SALE_OUT is issued from the material
 * reservation snapshot (current WAC per ADR 0004), then the snapshot is
 * released in the same transaction.
 */
final class OpenBillSettleService
{
    public function __construct(
        private readonly OrderCheckoutService $checkout,
        private readonly OrderPricingService $pricing,
        private readonly OrderLineCostResolver $lineCosts,
        private readonly PaymentProcessorInterface $paymentProcessor,
        private readonly OutletPaymentSettingRepositoryInterface $paymentSettings,
        private readonly ShiftOvertimeGuard $overtime,
        private readonly InventoryService $inventory,
        private readonly DiningReservationService $reservations,
        private readonly OpenBillGroupService $groups,
        private readonly PaymentIntentBlockerService $paymentIntents,
        private readonly EqualSplitAllocationService $equalSplit,
        private readonly TenderProcessor $tenders,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $paymentLines
     */
    public function settle(
        CashierShift $shift,
        OpenBill $bill,
        int $expectedVersion,
        string $expectedGrandTotal,
        ?string $expectedRoundingMode,
        array $paymentLines,
        string $idempotencyKey,
        User $actor,
    ): Order {
        return DB::transaction(function () use ($shift, $bill, $expectedVersion, $expectedGrandTotal, $expectedRoundingMode, $paymentLines, $idempotencyKey, $actor): Order {
            $lockedShift = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->firstOrFail();
            $outlet = $lockedShift->outlet()->firstOrFail();

            $group = $this->groups->lock((int) $bill->split_group_id);
            $lockedBill = OpenBill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            $this->groups->assertBillMatchesGroup($group, $lockedBill);

            if ((int) $lockedBill->outlet_id !== (int) $outlet->id) {
                throw (new ModelNotFoundException)->setModel(OpenBill::class, [$bill->id]);
            }

            $fingerprint = RequestFingerprint::make([
                'open_bill_id' => (int) $lockedBill->id,
                'expected_version' => $expectedVersion,
                'expected_grand_total' => $expectedGrandTotal,
                'expected_rounding_mode' => $expectedRoundingMode,
                // Client order is preserved: a reordered retry conflicts.
                'payments' => array_map(static fn (array $line): array => $line, $paymentLines),
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return Order::query()->findOrFail((int) $lockedBill->settled_order_id);
            }

            // A partially paid open-bill session has no BILL_SETTLED event
            // yet; the order itself carries the settlement idempotency key.
            $existingPartial = Order::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existingPartial instanceof Order) {
                if (! hash_equals((string) $existingPartial->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return $existingPartial->load(['items.modifiers', 'payments', 'salesChannel']);
            }

            if (! $lockedBill->isOpen()) {
                throw OpenBillConflictException::notOpen();
            }

            if ((int) $lockedBill->version !== $expectedVersion) {
                throw ShiftVersionConflictException::make($expectedVersion, (int) $lockedBill->version);
            }

            if ($lockedBill->equal_split_parent_bill_id !== null) {
                return $this->settleEqualSplitShare(
                    $lockedShift,
                    $lockedBill,
                    $expectedVersion,
                    $expectedGrandTotal,
                    $expectedRoundingMode,
                    $paymentLines,
                    $idempotencyKey,
                    $fingerprint,
                    $actor,
                    $outlet,
                );
            }

            $items = OpenBillItem::query()
                ->with(['modifiers', 'materials'])
                ->where('open_bill_id', $lockedBill->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            if ($items->where('status', OpenBillItem::STATUS_DRAFT)->isNotEmpty()) {
                throw OpenBillConflictException::hasDraftItems();
            }

            $fired = $items->where('status', OpenBillItem::STATUS_FIRED)->values();

            if ($fired->isEmpty()) {
                throw OpenBillConflictException::emptyBill();
            }

            $isGracePeriodOrder = $this->overtime->resolveGracePeriod($lockedShift, $outlet);

            $targetFoodCost = OutletCatalogSetting::query()
                ->where('outlet_id', $outlet->id)
                ->value('target_food_cost_percent');

            $config = $this->lockedChannelConfig($lockedBill);

            $prepared = [];
            $pricingLines = [];

            foreach ($fired as $item) {
                /** @var ProductVariant $variant */
                $variant = ProductVariant::query()->with('product')->findOrFail($item->product_variant_id);
                $options = $item->modifiers
                    ->map(fn ($modifier) => ModifierOption::query()->findOrFail($modifier->modifier_option_id))
                    ->all();

                $unitLinePrice = BcMath::round(
                    bcadd((string) $item->unit_price_snapshot, (string) $item->modifiers_unit_total_snapshot, 8),
                    2,
                );

                $cost = $this->lineCosts->resolve(
                    $variant,
                    $options,
                    (string) $variant->product->stock_mode,
                    $unitLinePrice,
                    $targetFoodCost !== null ? (string) $targetFoodCost : null,
                );

                $selectedModifiers = $item->modifiers->map(fn ($modifier): array => [
                    'option' => ModifierOption::query()->findOrFail($modifier->modifier_option_id),
                    'group' => null,
                    'option_id' => (int) $modifier->modifier_option_id,
                    'group_id' => (int) $modifier->modifier_group_id,
                    'option_name' => (string) $modifier->option_name_snapshot,
                    'group_name' => (string) $modifier->group_name_snapshot,
                    'price_delta' => (string) $modifier->price_delta_snapshot,
                ])->all();

                $prepared[] = [
                    'item' => new CheckoutOrderItemData(
                        variantId: (int) $variant->id,
                        quantity: (int) $item->quantity,
                        selectedOptionIds: $item->modifiers->pluck('modifier_option_id')->map(fn ($id): int => (int) $id)->all(),
                        notes: $item->notes,
                    ),
                    'variant' => $variant,
                    'product' => $variant->product,
                    'selected_modifiers' => $selectedModifiers,
                    'unit_base_price' => (string) $item->unit_price_snapshot,
                    'unit_modifiers_total' => (string) $item->modifiers_unit_total_snapshot,
                    'unit_price' => $unitLinePrice,
                    'is_taxable' => (bool) $variant->product->is_taxable,
                    'is_service_chargeable' => (bool) $variant->product->is_service_chargeable,
                    'resolved_recipe' => $cost['recipe'],
                    'hpp_status' => $cost['status'],
                    'unit_hpp' => $cost['hpp'],
                ];

                $pricingLines[] = [
                    'unit_price' => $unitLinePrice,
                    'quantity' => (int) $item->quantity,
                    'is_taxable' => (bool) $variant->product->is_taxable,
                    'is_service_chargeable' => (bool) $variant->product->is_service_chargeable,
                    'unit_hpp' => $cost['hpp'],
                    'hpp_status' => $cost['status'],
                ];
            }

            $pricing = $this->pricing->price($pricingLines, $config);

            if (bccomp($pricing->grandTotal, $expectedGrandTotal, 2) !== 0) {
                throw OrderCatalogChangedException::withChanges([[
                    'type' => 'grand_total_changed',
                    'expected_grand_total' => $expectedGrandTotal,
                    'current_grand_total' => $pricing->grandTotal,
                ]]);
            }

            $settings = $this->paymentSettings->forOutlet((int) $outlet->id);
            $paymentLineData = array_map(static fn (array $line): PaymentLineData => PaymentLineData::fromArray($line), $paymentLines);
            $requestedNominal = '0';

            foreach ($paymentLineData as $paymentLine) {
                $requestedNominal = bcadd($requestedNominal, (string) $paymentLine->amount, BcMath::SCALE);
            }

            $isPartial = bccomp(
                BcMath::round($requestedNominal, BcMath::MONEY_SCALE),
                (string) $pricing->grandTotal,
                BcMath::MONEY_SCALE,
            ) < 0;

            if ($isPartial) {
                $processed = $this->tenders->processPartial($paymentLineData, (string) $pricing->grandTotal, $settings);
            } else {
                $paymentContext = new PaymentContext(
                    channelType: SalesChannel::TYPE_DIRECT,
                    grandTotal: $pricing->grandTotal,
                    expectedRoundingMode: $expectedRoundingMode,
                    settings: $settings,
                    lines: $paymentLineData,
                );
                $processed = $this->paymentProcessor->process($paymentContext);
            }

            $channel = SalesChannel::query()->findOrFail($lockedBill->sales_channel_id);
            // Snapshot names of the moment the bill was opened; the settle must
            // not rewrite the order channel because someone renamed it later.
            $channel->forceFill([
                'code' => $lockedBill->channel_code_snapshot,
                'name' => $lockedBill->channel_name_snapshot,
                'channel_type' => $lockedBill->channel_type_snapshot,
            ]);

            $data = new CheckoutOrderData(
                channelId: (int) $lockedBill->sales_channel_id,
                expectedChannelConfigHash: '',
                expectedGrandTotal: $expectedGrandTotal,
                items: array_map(static fn (array $line): CheckoutOrderItemData => $line['item'], $prepared),
                payments: array_map(static fn (array $line): CheckoutPaymentData => CheckoutPaymentData::fromArray($line), $paymentLines),
                expectedRoundingMode: $expectedRoundingMode,
                customerNote: null,
            );

            $paidAmount = $isPartial
                ? $processed->totalPaid
                : BcMath::round((string) $pricing->grandTotal, BcMath::MONEY_SCALE);
            $remainingAmount = $isPartial
                ? BcMath::round(bcsub((string) $pricing->grandTotal, $processed->totalPaid, BcMath::SCALE), BcMath::MONEY_SCALE)
                : '0.00';

            $order = $this->checkout->writeSettledOrder(
                $data,
                $idempotencyKey,
                $fingerprint,
                $actor,
                $outlet,
                $lockedShift,
                $channel,
                $config,
                $prepared,
                $pricing,
                $processed,
                $isGracePeriodOrder,
                status: $isPartial ? Order::STATUS_PARTIALLY_PAID : Order::STATUS_COMPLETED,
                paidAmount: $paidAmount,
                remainingAmount: $remainingAmount,
                openBillId: (int) $lockedBill->id,
            );

            if ($isPartial) {
                OrderPaymentEvent::query()->create([
                    'outlet_id' => $outlet->id,
                    'order_id' => $order->id,
                    'event_type' => OrderPaymentEvent::EVENT_SESSION_OPENED,
                    'actor_id' => (string) $actor->getAuthIdentifier(),
                    'reason' => null,
                    'payload' => [
                        'open_bill_id' => (int) $lockedBill->id,
                        'paid_amount' => $paidAmount,
                        'remaining_amount' => $remainingAmount,
                        'payments' => $order->payments()->orderBy('id')->pluck('id')->all(),
                    ],
                ]);

                return $order->load(['items.modifiers', 'payments', 'salesChannel']);
            }

            $this->issueSaleOut($order, $lockedBill, $outlet, $actor);
            $this->reservations->releaseForBill($lockedBill, OpenBillItemMaterial::RELEASE_BILL_SETTLED);

            $lockedBill->update([
                'status' => OpenBill::STATUS_SETTLED,
                'settled_order_id' => $order->id,
                'settled_by_user_id' => $actor->id,
                'settled_at' => now(),
                'version' => (int) $lockedBill->version + 1,
            ]);

            OpenBillEvent::query()->create([
                'outlet_id' => $lockedBill->outlet_id,
                'open_bill_id' => $lockedBill->id,
                'event_type' => OpenBillEvent::BILL_SETTLED,
                'actor_user_id' => $actor->id,
                'approved_by_user_id' => null,
                'reason' => null,
                'metadata' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'rounding_amount' => $processed->roundingAmount,
                ],
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $fingerprint,
                'occurred_at' => now(),
            ]);

            $this->groups->closeIfNoOpenBills((int) $lockedBill->split_group_id);

            return $order->load(['items.modifiers', 'payments', 'salesChannel']);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $paymentLines
     */
    private function settleEqualSplitShare(
        CashierShift $shift,
        OpenBill $share,
        int $expectedVersion,
        string $expectedGrandTotal,
        ?string $expectedRoundingMode,
        array $paymentLines,
        string $idempotencyKey,
        string $fingerprint,
        User $actor,
        Outlet $outlet,
    ): Order {
        $parent = OpenBill::query()
            ->whereKey((int) $share->equal_split_parent_bill_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ((int) $parent->split_group_id !== (int) $share->split_group_id
            || $parent->status !== OpenBill::STATUS_SPLIT) {
            throw (new ModelNotFoundException)->setModel(OpenBill::class, [(int) $share->equal_split_parent_bill_id]);
        }

        $this->paymentIntents->assertOpenBillClear($share);

        $pricing = $this->equalSplit->priceShare($share, $parent);

        if (bccomp($pricing->grandTotal, $expectedGrandTotal, BcMath::MONEY_SCALE) !== 0) {
            throw OrderCatalogChangedException::withChanges([[
                'type' => 'grand_total_changed',
                'expected_grand_total' => $expectedGrandTotal,
                'current_grand_total' => $pricing->grandTotal,
            ]]);
        }

        $settings = $this->paymentSettings->forOutlet((int) $outlet->id);
        $paymentContext = new PaymentContext(
            channelType: SalesChannel::TYPE_DIRECT,
            grandTotal: $pricing->grandTotal,
            expectedRoundingMode: $expectedRoundingMode,
            settings: $settings,
            lines: array_map(static fn (array $line): PaymentLineData => PaymentLineData::fromArray($line), $paymentLines),
        );
        $processed = $this->paymentProcessor->process($paymentContext);

        $channel = SalesChannel::query()->findOrFail($share->sales_channel_id);
        $channel->forceFill([
            'code' => $share->channel_code_snapshot,
            'name' => $share->channel_name_snapshot,
            'channel_type' => $share->channel_type_snapshot,
        ]);
        $channelConfig = $this->lockedChannelConfig($share);
        $prepared = $this->equalSplit->syntheticPrepared($share, $parent);
        $isGracePeriodOrder = $this->overtime->resolveGracePeriod($shift, $outlet);

        $orderData = new CheckoutOrderData(
            channelId: (int) $share->sales_channel_id,
            expectedChannelConfigHash: '',
            expectedGrandTotal: $expectedGrandTotal,
            items: [$prepared[0]['item']],
            payments: array_map(static fn (array $line): CheckoutPaymentData => CheckoutPaymentData::fromArray($line), $paymentLines),
            expectedRoundingMode: $expectedRoundingMode,
            customerNote: null,
        );

        $order = $this->checkout->writeSettledOrder(
            data: $orderData,
            idempotencyKey: $idempotencyKey,
            fingerprint: $fingerprint,
            actor: $actor,
            outlet: $outlet,
            shift: $shift,
            channel: $channel,
            channelConfig: $channelConfig,
            preparedItems: $prepared,
            pricing: $pricing,
            payments: $processed,
            isGracePeriodOrder: $isGracePeriodOrder,
            settledAfterShiftClose: false,
            equalSplitParentBillId: (int) $parent->id,
        );

        $this->finalizeEqualSplitShare(
            $order,
            $share,
            $parent,
            $outlet,
            $actor,
            $idempotencyKey,
            $fingerprint,
            $processed->roundingAmount,
            null,
        );

        return $order->load(['items.modifiers', 'payments', 'salesChannel']);
    }

    public function finalizeEqualSplitShare(
        Order $order,
        OpenBill $share,
        OpenBill $parent,
        Outlet $outlet,
        User $actor,
        ?string $idempotencyKey,
        ?string $fingerprint,
        string $roundingAmount,
        ?string $paymentIntentUuid,
    ): void {
        $share->update([
            'status' => OpenBill::STATUS_SETTLED,
            'settled_order_id' => $order->id,
            'settled_by_user_id' => $actor->id,
            'settled_at' => now(),
            'version' => (int) $share->version + 1,
        ]);

        OpenBillEvent::query()->create([
            'outlet_id' => $share->outlet_id,
            'open_bill_id' => $share->id,
            'event_type' => OpenBillEvent::BILL_SETTLED,
            'actor_user_id' => $actor->id,
            'approved_by_user_id' => null,
            'reason' => null,
            'metadata' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'equal_split_parent_bill_id' => (int) $parent->id,
                'equal_split_index' => (int) $share->equal_split_index,
                'equal_split_count' => (int) $share->equal_split_count,
                'rounding_amount' => $roundingAmount,
                'payment_intent_uuid' => $paymentIntentUuid,
            ],
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => $fingerprint,
            'occurred_at' => now(),
        ]);

        $remainingOpen = OpenBill::query()
            ->where('equal_split_parent_bill_id', $parent->id)
            ->where('status', OpenBill::STATUS_OPEN)
            ->lockForUpdate()
            ->get();

        if ($remainingOpen->isEmpty()) {
            // The canonical parent reservations are consumed exactly once,
            // after every share has been settled.
            $this->issueSaleOut($order, $parent, $outlet, $actor);
            $this->reservations->releaseForBill($parent, OpenBillItemMaterial::RELEASE_BILL_SETTLED);
            $this->groups->closeIfNoOpenBills((int) $share->split_group_id);
        }
    }

    public function issueSaleOut(Order $order, OpenBill $bill, Outlet $outlet, User $actor): void
    {
        $firedItems = OpenBillItem::query()
            ->where('open_bill_id', $bill->id)
            ->where('status', OpenBillItem::STATUS_FIRED)
            ->orderBy('id')
            ->with(['materials' => fn ($query) => $query->whereNull('released_at')->orderBy('raw_material_id')])
            ->get()
            ->values();

        $orderItems = OrderItem::query()->where('order_id', $order->id)->orderBy('id')->get()->values();
        $singleItemOrder = $orderItems->count() === 1 && $firedItems->count() === 1;
        $rows = [];

        foreach ($firedItems as $index => $fired) {
            $orderItem = $orderItems->get($index);
            $orderItemId = $orderItem instanceof OrderItem && ! $orderItem->is_equal_split_synthetic
                ? (int) $orderItem->id
                : null;

            foreach ($fired->materials as $material) {
                $quantity = BcMath::round((string) $material->reserved_qty, BcMath::STORAGE_SCALE);

                if (BcMath::isZero($quantity)) {
                    continue;
                }

                $rawMaterialId = (int) $material->raw_material_id;
                $key = ($orderItemId ?? 0).':'.$rawMaterialId;
                $rows[$key] ??= [
                    'raw_material_id' => $rawMaterialId,
                    'order_item_id' => $orderItemId,
                    'qty' => '0',
                ];
                $rows[$key]['qty'] = bcadd($rows[$key]['qty'], $quantity, BcMath::SCALE);
            }
        }

        ksort($rows, SORT_NATURAL);

        foreach ($rows as $row) {
            $quantity = BcMath::round((string) $row['qty'], BcMath::STORAGE_SCALE);

            if (BcMath::isZero($quantity)) {
                continue;
            }

            $rawMaterialId = (int) $row['raw_material_id'];
            $orderItemId = $row['order_item_id'] !== null ? (int) $row['order_item_id'] : null;
            $idempotencyKey = $singleItemOrder
                ? OrderStockReference::saleIdempotencyKey((int) $order->id, $rawMaterialId)
                : 'order-'.(int) $order->id.'-item-'.($orderItemId ?? 0).'-sale-'.$rawMaterialId;

            try {
                $this->inventory->processStockMovement(
                    new StockMovementData(
                        rawMaterialId: $rawMaterialId,
                        movementType: 'SALE_OUT',
                        quantity: null,
                        reason: 'Open bill sale '.$bill->bill_number,
                        referenceId: OrderStockReference::forOrder((int) $order->id),
                        inputQty: $quantity,
                        orderItemId: $orderItemId,
                    ),
                    $actor,
                    $idempotencyKey,
                    $outlet,
                );
            } catch (InsufficientStockException) {
                $material = RawMaterial::withTrashed()->find($rawMaterialId);

                throw OrderInsufficientStockException::fromMaterials([[
                    'raw_material_name' => $material instanceof RawMaterial ? (string) $material->name : '',
                    'sku' => $material instanceof RawMaterial ? (string) $material->sku : '',
                ]]);
            }
        }
    }

    private function lockedChannelConfig(OpenBill $bill): OutletSalesChannel
    {
        return new OutletSalesChannel([
            'outlet_id' => $bill->outlet_id,
            'sales_channel_id' => $bill->sales_channel_id,
            'is_active' => true,
            'commission_percent' => $bill->commission_percent_snapshot,
            'tax_rate_percent' => $bill->tax_percent_snapshot,
            'service_charge_rate_percent' => $bill->service_charge_percent_snapshot,
            'tax_inclusive' => $bill->tax_inclusive_snapshot,
            'service_charge_taxable' => $bill->service_charge_taxable_snapshot,
            'version' => 0,
        ]);
    }
}
