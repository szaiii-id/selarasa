<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Contracts\Payments\PaymentProcessorInterface;
use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\DTOs\Order\CheckoutOrderData;
use App\DTOs\Order\CheckoutOrderItemData;
use App\DTOs\Order\CheckoutOrderResult;
use App\DTOs\Order\CheckoutPaymentData;
use App\DTOs\Order\OrderPricingResult;
use App\DTOs\Order\QuoteOrderData;
use App\DTOs\Order\QuoteOrderResult;
use App\DTOs\Payment\PaymentContext;
use App\DTOs\Payment\PaymentLineData;
use App\DTOs\Payment\ProcessedPayments;
use App\DTOs\StockMovementData;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\NoOpenShiftException;
use App\Exceptions\OrderCatalogChangedException;
use App\Exceptions\OrderInsufficientStockException;
use App\Exceptions\OutletNotAvailableException;
use App\Exceptions\ShiftNotOpenException;
use App\Models\CashierShift;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\OrderPayment;
use App\Models\OrderPaymentEvent;
use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletPaymentSetting;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\Kds\KdsTicketService;
use App\Services\Payment\CashRoundingCalculator;
use App\Services\Payment\PaymentIntentBlockerService;
use App\Services\Payment\TenderProcessor;
use App\Services\SalesChannel\ChannelPricingService;
use App\Services\Shift\ShiftOvertimeGuard;
use App\Support\BcMath;
use App\Support\IdempotencyKey;
use App\Support\OrderChannelConfigHash;
use App\Support\OrderStockReference;
use App\Support\OutletContext;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Atomic, idempotent order checkout (PRD-SR-ORD-001 v1.1).
 *
 * Everything is recomputed server-side from the database: the client only
 * sends expected_* values so a stale quote is rejected with 409
 * catalog_changed. Lock acquisition follows the PRD total lock order:
 *
 *   cashier_shifts -> sales_channels -> outlet_sales_channels ->
 *   modifier_groups -> modifier_options -> products -> product_variants ->
 *   orders (idempotency lookup) -> outlet_order_sequences ->
 *   raw_materials (id ASC) -> units -> unit_conversions.
 *
 * Two deliberate deviations from the literal PRD lock list:
 * - the idempotency pre-check on `orders` is a plain read, never FOR UPDATE:
 *   a concurrent duplicate is resolved by the UNIQUE (idempotency_key) index
 *   and the 23505 replay/conflict handler, which keeps retries lock-free;
 * - `units` and `unit_conversions` are only read during recipe resolution, so
 *   they are not locked: MVCC reads cannot deadlock, and locking them would
 *   serialize every checkout against recipe edits for no consistency gain
 *   inside the snapshot we already compute the bill from.
 */
final class OrderCheckoutService
{
    private const MAX_QUANTITY = 999;

    private const MAX_OPTIONS = 50;

    private const MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    public function __construct(
        private readonly CashierShiftRepositoryInterface $cashierShifts,
        private readonly ChannelPricingService $channelPricing,
        private readonly OrderLineCostResolver $lineCostResolver,
        private readonly OrderPricingService $orderPricing,
        private readonly OrderNumberService $orderNumbers,
        private readonly InventoryService $inventory,
        private readonly OutletContext $outletContext,
        private readonly OrderRepositoryInterface $orders,
        private readonly PaymentProcessorInterface $paymentProcessor,
        private readonly OutletPaymentSettingRepositoryInterface $paymentSettings,
        private readonly CashRoundingCalculator $cashRounding,
        private readonly ShiftOvertimeGuard $overtimeGuard,
        private readonly PaymentIntentBlockerService $paymentIntents,
        private readonly KdsTicketService $kds,
        private readonly TenderProcessor $tenders,
    ) {}

    public function checkout(CheckoutOrderData $data, string $idempotencyKey, User $actor): CheckoutOrderResult
    {
        $idempotencyKey = IdempotencyKey::normalize($idempotencyKey);

        $actorId = (string) $actor->getAuthIdentifier();
        $shift = $this->cashierShifts->findOpenShiftByUser($actorId);

        if ($shift === null) {
            throw new NoOpenShiftException;
        }

        $outlet = $shift->outlet;

        if (! $outlet instanceof Outlet) {
            throw OutletNotAvailableException::missingId((int) $shift->outlet_id);
        }

        $fingerprint = $this->fingerprint($data, (int) $outlet->id, $actorId, (int) $shift->id);

        // Fast replay path: identical retries never lock catalog rows.
        $existing = $this->orders->findByIdempotencyKey($idempotencyKey);

        if ($existing !== null) {
            return $this->replay($existing, $fingerprint);
        }

        $this->validatePayload($data);

        try {
            return DB::transaction(function () use ($data, $idempotencyKey, $fingerprint, $actor, $actorId, $shift): CheckoutOrderResult {
                $lockedShift = CashierShift::query()
                    ->whereKey($shift->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedShift instanceof CashierShift
                    || $lockedShift->status !== CashierShift::STATUS_OPEN
                    || (string) $lockedShift->user_id !== $actorId) {
                    throw new ShiftNotOpenException;
                }

                $outlet = $lockedShift->outlet;

                if (! $outlet instanceof Outlet) {
                    throw OutletNotAvailableException::missingId((int) $lockedShift->outlet_id);
                }

                // Every catalog/price/recipe lookup below must see the outlet
                // of the cashier's shift, never the configured default.
                $this->outletContext->useOutlet($outlet);

                $existing = $this->orders->findByIdempotencyKey($idempotencyKey);

                if ($existing !== null) {
                    return $this->replay($existing, $fingerprint);
                }

                $isGracePeriodOrder = $this->overtimeGuard->resolveGracePeriod($lockedShift, $outlet);

                [$channel, $channelConfig] = $this->lockChannel($data->channelId, $outlet);

                $changes = [];

                $currentHash = OrderChannelConfigHash::make($channelConfig, $channel);

                if (! hash_equals($data->expectedChannelConfigHash, $currentHash)) {
                    $changes[] = [
                        'type' => 'channel_config_changed',
                        'expected_channel_config_hash' => $data->expectedChannelConfigHash,
                        'current_channel_config_hash' => $currentHash,
                    ];
                }

                $prepared = $this->prepareItems($data->items, $outlet, $channel, $changes);

                if ($prepared['unresolved']) {
                    throw OrderCatalogChangedException::withChanges($changes);
                }

                $pricing = $this->orderPricing->price($prepared['pricing_lines'], $channelConfig);

                $expectedGrandTotal = $this->canonicalMoney($data->expectedGrandTotal);

                if (bccomp($expectedGrandTotal, $pricing->grandTotal, BcMath::MONEY_SCALE) !== 0) {
                    $changes[] = [
                        'type' => 'grand_total_changed',
                        'expected_grand_total' => $expectedGrandTotal,
                        'current_grand_total' => $pricing->grandTotal,
                    ];
                }

                if ($changes !== []) {
                    throw OrderCatalogChangedException::withChanges($changes);
                }

                // A direct payment whose instruction total is below the bill
                // opens a partially_paid multi-tender session (DL-MIX1-01).
                // Aggregator channels keep their locked single-tender rail.
                $requestedNominal = '0';
                foreach ($data->payments as $paymentLine) {
                    $requestedNominal = bcadd($requestedNominal, (string) $paymentLine->amount, BcMath::SCALE);
                }

                $isPartial = (string) $channel->channel_type !== SalesChannel::TYPE_AGGREGATOR
                    && bccomp(BcMath::round($requestedNominal, BcMath::MONEY_SCALE), $pricing->grandTotal, BcMath::MONEY_SCALE) < 0;

                if ($isPartial) {
                    $settings = $this->paymentSettings->forOutlet((int) $outlet->id);
                    $payments = $this->tenders->processPartial(
                        array_map(
                            static fn (CheckoutPaymentData $payment): PaymentLineData => new PaymentLineData(
                                paymentMethod: $payment->paymentMethod,
                                amount: $payment->amount,
                                cashReceived: $payment->cashReceived,
                                externalReference: $payment->externalReference,
                                referenceNumber: $payment->referenceNumber,
                                issuerLabel: $payment->issuerLabel,
                                cardLast4: $payment->cardLast4,
                            ),
                            $data->payments,
                        ),
                        $pricing->grandTotal,
                        $settings,
                    );
                } else {
                    $payments = $this->resolvePayments($data, $channel, $pricing, $outlet);
                }

                // Manual checkout is blocked while this shift has a pending or
                // in-flight gateway capture (captured_unsettled does not freeze
                // the cashier).
                $this->paymentIntents->assertDirectCheckoutClear((int) $lockedShift->id);

                $paidAmount = $isPartial
                    ? $payments->totalPaid
                    : BcMath::round((string) $pricing->grandTotal, BcMath::MONEY_SCALE);
                $remainingAmount = $isPartial
                    ? BcMath::round(bcsub((string) $pricing->grandTotal, $payments->totalPaid, BcMath::SCALE), BcMath::MONEY_SCALE)
                    : '0.00';

                $order = $this->persistOrder(
                    $data,
                    $idempotencyKey,
                    $fingerprint,
                    $actor,
                    $outlet,
                    $lockedShift,
                    $channel,
                    $channelConfig,
                    $prepared['items'],
                    $pricing,
                    $payments,
                    $isGracePeriodOrder,
                    status: $isPartial ? Order::STATUS_PARTIALLY_PAID : Order::STATUS_COMPLETED,
                    paidAmount: $paidAmount,
                    remainingAmount: $remainingAmount,
                );

                if ($isPartial) {
                    OrderPaymentEvent::query()->create([
                        'outlet_id' => $outlet->id,
                        'order_id' => $order->id,
                        'event_type' => OrderPaymentEvent::EVENT_SESSION_OPENED,
                        'actor_id' => (string) $actor->getAuthIdentifier(),
                        'reason' => null,
                        'payload' => [
                            'paid_amount' => $paidAmount,
                            'remaining_amount' => $remainingAmount,
                            'payments' => $order->payments()->orderBy('id')->pluck('id')->all(),
                        ],
                    ]);
                } else {
                    $this->deductStock($prepared['items'], $order, $outlet, $actor);
                    $this->kds->createTicketsForDirectOrder($order, $actor);
                }

                $openDrawer = false;
                foreach ($payments->lines as $line) {
                    if ($line->paymentMethod === OrderPayment::METHOD_CASH && bccomp($line->amount, '0', BcMath::MONEY_SCALE) > 0) {
                        $openDrawer = true;
                    }
                }

                return new CheckoutOrderResult(
                    $this->loadOrder($order),
                    replayed: false,
                    openDrawer: $openDrawer,
                    partiallyPaid: $isPartial,
                );
            });
        } catch (QueryException $exception) {
            // A concurrent retry with the same key may win the unique index
            // between our lookup and insert. Resolve it as replay/conflict.
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                $existing = $this->orders->findByIdempotencyKey($idempotencyKey);

                if ($existing !== null) {
                    return $this->replay($existing, $fingerprint);
                }
            }

            throw $exception;
        }
    }

    /**
     * Read-only cart preview for the POS payment screen (FR-ORD-01).
     *
     * Runs the same catalog/price/modifier resolution as checkout without
     * locking rows, costing HPP or writing anything, and returns the channel
     * config hash the client echoes back on checkout.
     */
    public function quote(QuoteOrderData $data, User $actor): QuoteOrderResult
    {
        $errors = [];

        if ($data->channelId < 1) {
            $errors['channel_id'][] = 'The selected channel is inactive or does not exist for this outlet.';
        }

        $this->validateItems($data->items, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $shift = $this->cashierShifts->findOpenShiftByUser((string) $actor->getAuthIdentifier());

        if ($shift === null) {
            throw new NoOpenShiftException;
        }

        $outlet = $shift->outlet;

        if (! $outlet instanceof Outlet) {
            throw OutletNotAvailableException::missingId((int) $shift->outlet_id);
        }

        // Prices, modifiers and availability are resolved for the shift's
        // outlet, never the configured default.
        $this->outletContext->useOutlet($outlet);

        [$channel, $channelConfig] = $this->lockChannel($data->channelId, $outlet, lock: false);

        $changes = [];

        $prepared = $this->prepareItems(
            $data->items,
            $outlet,
            $channel,
            $changes,
            lock: false,
            withCosting: false,
        );

        if ($prepared['unresolved']) {
            throw OrderCatalogChangedException::withChanges($changes);
        }

        $pricing = $this->orderPricing->price($prepared['pricing_lines'], $channelConfig);
        $settings = $this->paymentSettings->forOutlet((int) $outlet->id);
        $rounding = $this->cashRounding->calculate($pricing->grandTotal, $settings->cash_rounding_mode);

        return new QuoteOrderResult(
            $channel,
            $channelConfig,
            OrderChannelConfigHash::make($channelConfig, $channel),
            $pricing,
            $prepared['items'],
            paymentPolicy: [
                'cash_rounding_mode' => $settings->cash_rounding_mode,
                'enabled_payment_methods' => $settings->enabled_payment_methods,
                'require_reference_for_edc' => (bool) $settings->require_reference_for_edc,
                'require_reference_for_transfer' => (bool) $settings->require_reference_for_transfer,
                'max_split_payments' => (int) $settings->max_split_payments,
                'qris_mode' => $settings->qris_mode,
                'gateway_enabled' => (bool) $settings->gateway_enabled,
                'gateway_provider' => $settings->gateway_provider,
            ],
            fullCashRoundingPreview: [
                'rounding_amount' => $rounding->roundingAmount,
                'cash_payable' => $rounding->roundedAmount,
            ],
        );
    }

    /**
     * Shared immutable-order writer for the Open Bill settle path.
     *
     * The caller owns the transaction, the shift/bill locks, the locked-rate
     * pricing and the material reservations. This method only persists the
     * order, its lines, modifiers and processed payments.
     *
     * @param  list<array<string, mixed>>  $preparedItems
     */
    public function writeSettledOrder(
        CheckoutOrderData $data,
        string $idempotencyKey,
        string $fingerprint,
        User $actor,
        Outlet $outlet,
        CashierShift $shift,
        SalesChannel $channel,
        OutletSalesChannel $channelConfig,
        array $preparedItems,
        OrderPricingResult $pricing,
        ProcessedPayments $payments,
        bool $isGracePeriodOrder,
        bool $settledAfterShiftClose = false,
        ?int $equalSplitParentBillId = null,
        string $status = Order::STATUS_COMPLETED,
        ?string $paidAmount = null,
        ?string $remainingAmount = null,
        ?int $openBillId = null,
    ): Order {
        return $this->persistOrder(
            $data,
            $idempotencyKey,
            $fingerprint,
            $actor,
            $outlet,
            $shift,
            $channel,
            $channelConfig,
            $preparedItems,
            $pricing,
            $payments,
            $isGracePeriodOrder,
            $settledAfterShiftClose,
            $equalSplitParentBillId,
            $status,
            $paidAmount,
            $remainingAmount,
            $openBillId,
        );
    }

    /**
     * Persist an off-shift remote order awaiting payment (PRD-SR-PAY-003 v1.1).
     *
     * @param  list<CheckoutOrderItemData>  $items
     * @return array{order: Order, pricing: OrderPricingResult}
     */
    public function createRemoteAwaitingOrder(
        Outlet $outlet,
        int $channelId,
        array $items,
        ?string $expectedGrandTotal,
        ?string $customerNote,
        string $idempotencyKey,
        string $fingerprint,
        User $actor,
        bool $suppressKds,
    ): array {
        $changes = [];
        [$channel, $channelConfig] = $this->lockChannel($channelId, $outlet);
        $prepared = $this->prepareItems($items, $outlet, $channel, $changes, lock: true, withCosting: true);

        if ($prepared['unresolved']) {
            throw OrderCatalogChangedException::withChanges($changes);
        }

        $pricing = $this->orderPricing->price($prepared['pricing_lines'], $channelConfig);

        if ($expectedGrandTotal !== null && trim($expectedGrandTotal) !== '') {
            $expected = $this->canonicalMoney($expectedGrandTotal);

            if (bccomp($expected, $pricing->grandTotal, BcMath::MONEY_SCALE) !== 0) {
                throw OrderCatalogChangedException::withChanges([[
                    'type' => 'grand_total_changed',
                    'expected_grand_total' => $expected,
                    'current_grand_total' => $pricing->grandTotal,
                ]]);
            }
        }

        $data = new CheckoutOrderData(
            channelId: $channelId,
            expectedChannelConfigHash: OrderChannelConfigHash::make($channelConfig, $channel),
            expectedGrandTotal: $pricing->grandTotal,
            items: $items,
            payments: [],
            expectedRoundingMode: null,
            customerNote: $customerNote,
        );

        $order = $this->persistOrder(
            $data,
            $idempotencyKey,
            $fingerprint,
            $actor,
            $outlet,
            null,
            $channel,
            $channelConfig,
            $prepared['items'],
            $pricing,
            new ProcessedPayments([], '0.00', '0.00'),
            false,
            false,
            null,
            Order::STATUS_AWAITING_REMOTE_PAYMENT,
            '0.00',
            (string) $pricing->grandTotal,
            null,
            true,
            $suppressKds,
        );

        return [
            'order' => $order->load(['items.modifiers', 'payments', 'salesChannel']),
            'pricing' => $pricing,
        ];
    }

    /**
     * Price a direct-checkout gateway cart under the caller's transaction
     * locks. No costing/recipe resolution is done here: HPP is computed at
     * settlement per ADR 0004 (PRD-SR-PAY-003 §7.3).
     *
     * @param  list<CheckoutOrderItemData>  $items
     * @return array{
     *     channel: SalesChannel,
     *     channel_config: OutletSalesChannel,
     *     channel_config_hash: string,
     *     pricing: OrderPricingResult,
     *     prepared_items: list<array<string, mixed>>
     * }
     */
    public function priceGatewayDirectCart(
        int $channelId,
        array $items,
        Outlet $outlet,
        string $expectedGrandTotal,
    ): array {
        $changes = [];
        [$channel, $channelConfig] = $this->lockChannel($channelId, $outlet);
        $prepared = $this->prepareItems($items, $outlet, $channel, $changes, lock: true, withCosting: false);

        if ($prepared['unresolved']) {
            throw OrderCatalogChangedException::withChanges($changes);
        }

        $pricing = $this->orderPricing->price($prepared['pricing_lines'], $channelConfig);
        $expected = $this->canonicalMoney($expectedGrandTotal);

        if (bccomp($expected, $pricing->grandTotal, BcMath::MONEY_SCALE) !== 0) {
            $changes[] = [
                'type' => 'grand_total_changed',
                'expected_grand_total' => $expected,
                'current_grand_total' => $pricing->grandTotal,
            ];

            throw OrderCatalogChangedException::withChanges($changes);
        }

        return [
            'channel' => $channel,
            'channel_config' => $channelConfig,
            'channel_config_hash' => OrderChannelConfigHash::make($channelConfig, $channel),
            'pricing' => $pricing,
            'prepared_items' => $prepared['items'],
        ];
    }

    /**
     * Issue SALE_OUT movements for prepared items of a captured gateway order.
     *
     * @param  list<array<string, mixed>>  $preparedItems
     */
    public function deductPreparedStock(array $preparedItems, Order $order, Outlet $outlet, User $actor): void
    {
        $this->deductStock($preparedItems, $order, $outlet, $actor);
    }

    // ==========================================
    // VALIDATION / FINGERPRINT
    // ==========================================

    private function validatePayload(CheckoutOrderData $data): void
    {
        $errors = [];

        if ($data->channelId < 1) {
            $errors['channel_id'][] = 'The selected channel is inactive or does not exist for this outlet.';
        }

        if (trim($data->expectedChannelConfigHash) === '') {
            $errors['expected_channel_config_hash'][] = 'The expected channel config hash is required.';
        }

        if (! $this->isMoneyString($data->expectedGrandTotal)) {
            $errors['expected_grand_total'][] = 'The expected grand total must be a non-negative amount with at most two decimals.';
        }

        if ($data->customerNote !== null && mb_strlen($data->customerNote) > 255) {
            $errors['customer_note'][] = 'The customer note may not be greater than 255 characters.';
        }

        $this->validateItems($data->items, $errors);

        if ($data->payments === []) {
            $errors['payments'][] = 'At least one payment line is required.';
        }

        foreach ($data->payments as $index => $payment) {
            $prefix = "payments.{$index}";

            if (! $this->isMoneyString($payment->amount)) {
                $errors["{$prefix}.amount"][] = 'The payment amount must be a non-negative amount with at most two decimals.';
            }

            if ($payment->cashReceived !== null && ! $this->isMoneyString($payment->cashReceived)) {
                $errors["{$prefix}.cash_received"][] = 'The cash received amount must be a non-negative amount with at most two decimals.';
            }

            if ($payment->externalReference !== null && mb_strlen($payment->externalReference) > 64) {
                $errors["{$prefix}.external_reference"][] = 'The external reference may not be greater than 64 characters.';
            }

            if ($payment->referenceNumber !== null && mb_strlen($payment->referenceNumber) > 64) {
                $errors["{$prefix}.reference_number"][] = 'The reference number may not be greater than 64 characters.';
            }

            if ($payment->issuerLabel !== null && mb_strlen($payment->issuerLabel) > 32) {
                $errors["{$prefix}.issuer_label"][] = 'The issuer label may not be greater than 32 characters.';
            }

            if ($payment->cardLast4 !== null && preg_match('/^[0-9]{4}$/', $payment->cardLast4) !== 1) {
                $errors["{$prefix}.card_last4"][] = 'The card last4 must be exactly four digits.';
            }
        }

        if ($data->expectedRoundingMode !== null
            && ! in_array($data->expectedRoundingMode, OutletPaymentSetting::ROUNDING_MODES, true)) {
            $errors['expected_rounding_mode'][] = 'The expected rounding mode is invalid.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Structural cart validation shared by quote and checkout. Expected_*
     * values are only present on checkout items; null values are skipped.
     *
     * @param  list<CheckoutOrderItemData>  $items
     * @param  array<string, list<string>>  $errors
     */
    private function validateItems(array $items, array &$errors): void
    {
        if ($items === []) {
            $errors['items'][] = 'An order must contain at least one item.';

            return;
        }

        foreach ($items as $index => $item) {
            $prefix = "items.{$index}";

            if ($item->variantId < 1) {
                $errors["{$prefix}.variant_id"][] = 'The selected variant is invalid.';
            }

            if ($item->quantity < 1 || $item->quantity > self::MAX_QUANTITY) {
                $errors["{$prefix}.quantity"][] = 'The quantity must be an integer between 1 and '.self::MAX_QUANTITY.'.';
            }

            $optionIds = $this->normalizeOptionIds($item->selectedOptionIds);

            if (count($item->selectedOptionIds) > self::MAX_OPTIONS) {
                $errors["{$prefix}.selected_option_ids"][] = 'At most '.self::MAX_OPTIONS.' modifier options may be selected.';
            }

            if ($optionIds === [] && $item->selectedOptionIds !== []) {
                $errors["{$prefix}.selected_option_ids"][] = 'One or more selected modifier option ids are invalid.';
            }

            if ($item->notes !== null && mb_strlen($item->notes) > 200) {
                $errors["{$prefix}.notes"][] = 'The item notes may not be greater than 200 characters.';
            }

            if ($item->expectedUnitPrice !== null && ! $this->isMoneyString($item->expectedUnitPrice)) {
                $errors["{$prefix}.expected_unit_price"][] = 'The expected unit price must be a non-negative amount with at most two decimals.';
            }

            if ($item->expectedModifierPriceDeltas !== null) {
                foreach ($item->expectedModifierPriceDeltas as $optionId => $delta) {
                    if (! ctype_digit((string) $optionId) || (int) $optionId < 1) {
                        $errors["{$prefix}.expected_modifier_price_deltas"][] = 'The modifier price deltas must be keyed by a valid modifier option id.';
                    }

                    if (! $this->isMoneyString((string) $delta)) {
                        $errors["{$prefix}.expected_modifier_price_deltas"][] = 'Each modifier price delta must be a non-negative amount with at most two decimals.';
                    }
                }
            }
        }
    }

    /**
     * @param  list<int>  $optionIds
     * @return list<int>
     */
    private function normalizeOptionIds(array $optionIds): array
    {
        $normalized = [];

        foreach ($optionIds as $optionId) {
            $id = (int) $optionId;

            if ($id < 1) {
                return [];
            }

            $normalized[$id] = $id;
        }

        $normalized = array_values($normalized);
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    private function fingerprint(
        CheckoutOrderData $data,
        int $outletId,
        string $cashierUserId,
        int $cashierShiftId,
    ): string {
        $items = [];

        foreach ($data->items as $item) {
            $deltas = [];

            if ($item->expectedModifierPriceDeltas !== null) {
                foreach ($item->expectedModifierPriceDeltas as $optionId => $delta) {
                    $deltas[(string) (int) $optionId] = $this->canonicalMoney((string) $delta);
                }

                ksort($deltas, SORT_NATURAL);
            }

            $items[] = [
                'variant_id' => $item->variantId,
                'quantity' => $item->quantity,
                'selected_option_ids' => $this->normalizeOptionIds($item->selectedOptionIds),
                'expected_unit_price' => $item->expectedUnitPrice !== null
                    ? $this->canonicalMoney($item->expectedUnitPrice)
                    : null,
                'expected_modifier_price_deltas' => $item->expectedModifierPriceDeltas !== null
                    ? $deltas
                    : null,
                'notes' => $item->notes,
            ];
        }

        return RequestFingerprint::make([
            'outlet_id' => $outletId,
            'cashier_user_id' => $cashierUserId,
            'cashier_shift_id' => $cashierShiftId,
            'sales_channel_id' => $data->channelId,
            'payload' => [
                'channel_id' => $data->channelId,
                'expected_channel_config_hash' => $data->expectedChannelConfigHash,
                'expected_grand_total' => $this->canonicalMoney($data->expectedGrandTotal),
                'customer_note' => $data->customerNote,
                'items' => $items,
                // Client order is preserved on purpose: a reordered retry is
                // a different payload and must conflict.
                'payments' => array_map(
                    static fn (CheckoutPaymentData $payment): array => $payment->toArray(),
                    $data->payments,
                ),
                'expected_rounding_mode' => $data->expectedRoundingMode,
            ],
        ]);
    }

    private function isMoneyString(string $value): bool
    {
        return preg_match(self::MONEY_PATTERN, trim($value)) === 1;
    }

    private function canonicalMoney(string $value): string
    {
        $value = trim($value);

        return $this->isMoneyString($value)
            ? BcMath::round($value, BcMath::MONEY_SCALE)
            : $value;
    }

    // ==========================================
    // LIFECYCLE / LOCKS
    // ==========================================

    private function replay(Order $order, string $fingerprint): CheckoutOrderResult
    {
        if (! hash_equals((string) $order->request_fingerprint, $fingerprint)) {
            throw IdempotencyConflictException::keyReused();
        }

        return new CheckoutOrderResult($this->loadOrder($order), replayed: true);
    }

    private function loadOrder(Order $order): Order
    {
        return $order->load([
            'items.modifiers',
            'payments',
            'salesChannel',
        ]);
    }

    /**
     * Lock in total order: sales_channels then outlet_sales_channels.
     *
     * @return array{0: SalesChannel, 1: OutletSalesChannel}
     */
    private function lockChannel(int $channelId, Outlet $outlet, bool $lock = true): array
    {
        $channel = SalesChannel::query()
            ->whereKey($channelId)
            ->when($lock, static fn (Builder $query) => $query->lockForUpdate())
            ->first();

        if (! $channel instanceof SalesChannel || ! $channel->is_active) {
            throw ValidationException::withMessages([
                'channel_id' => ['The selected channel is inactive or does not exist for this outlet.'],
            ]);
        }

        $config = OutletSalesChannel::query()
            ->where('outlet_id', $outlet->id)
            ->where('sales_channel_id', $channel->id)
            ->when($lock, static fn (Builder $query) => $query->lockForUpdate())
            ->first();

        if (! $config instanceof OutletSalesChannel || ! $config->is_active) {
            throw ValidationException::withMessages([
                'channel_id' => ['The selected channel is inactive or does not exist for this outlet.'],
            ]);
        }

        return [$channel, $config];
    }

    // ==========================================
    // CATALOG VALIDATION & PRICING
    // ==========================================

    /**
     * Resolve every cart line against the locked (checkout) or plain-read
     * (quote) catalog. When `$withCosting` is false no recipe is resolved and
     * no HPP is computed: a quote never touches cost data.
     *
     * @param  list<CheckoutOrderItemData>  $items
     * @param  list<array<string, mixed>>  $changes
     * @return array{
     *     items: list<array<string, mixed>>,
     *     pricing_lines: list<array<string, mixed>>,
     *     unresolved: bool
     * }
     */
    private function prepareItems(
        array $items,
        Outlet $outlet,
        SalesChannel $channel,
        array &$changes,
        bool $lock = true,
        bool $withCosting = true,
    ): array {
        $variantIds = [];
        $selectedOptionIds = [];

        foreach ($items as $item) {
            $variantIds[] = $item->variantId;

            foreach ($this->normalizeOptionIds($item->selectedOptionIds) as $optionId) {
                $selectedOptionIds[] = $optionId;
            }
        }

        $variantIds = array_values(array_unique($variantIds));
        $selectedOptionIds = array_values(array_unique($selectedOptionIds));
        sort($variantIds, SORT_NUMERIC);
        sort($selectedOptionIds, SORT_NUMERIC);

        $catalog = $this->lockCatalogReferences($variantIds, $selectedOptionIds, $lock);

        $outletVariantRows = OutletProductVariant::query()
            ->where('outlet_id', $outlet->id)
            ->whereIn('product_variant_id', $variantIds)
            ->get()
            ->keyBy('product_variant_id');

        $channelVariantRows = OutletVariantChannelPrice::query()
            ->where('outlet_id', $outlet->id)
            ->where('sales_channel_id', $channel->id)
            ->whereIn('product_variant_id', $variantIds)
            ->get()
            ->keyBy('product_variant_id');

        $outletOptionRows = OutletModifierOption::query()
            ->where('outlet_id', $outlet->id)
            ->whereIn('modifier_option_id', $selectedOptionIds)
            ->get()
            ->keyBy('modifier_option_id');

        $channelOptionRows = OutletModifierChannelPrice::query()
            ->where('outlet_id', $outlet->id)
            ->where('sales_channel_id', $channel->id)
            ->whereIn('modifier_option_id', $selectedOptionIds)
            ->get()
            ->keyBy('modifier_option_id');

        $targetFoodCostPercent = $withCosting
            ? OutletCatalogSetting::query()->where('outlet_id', $outlet->id)->value('target_food_cost_percent')
            : null;

        $preparedItems = [];
        $pricingLines = [];
        $unresolved = false;

        foreach ($items as $index => $item) {
            $variant = $catalog['variants']->get($item->variantId);

            if (! $variant instanceof ProductVariant || $variant->trashed()) {
                $changes[] = [
                    'variant_id' => $item->variantId,
                    'type' => 'unavailable',
                    'reason' => 'variant_unavailable',
                ];
                $unresolved = true;

                continue;
            }

            $product = $catalog['products']->get((int) $variant->product_id);

            if (! $product instanceof Product || $product->trashed()) {
                $changes[] = [
                    'variant_id' => $item->variantId,
                    'type' => 'unavailable',
                    'reason' => 'product_unavailable',
                ];
                $unresolved = true;

                continue;
            }

            if (! $variant->is_active || ! $product->is_active) {
                $changes[] = [
                    'variant_id' => $item->variantId,
                    'type' => 'unavailable',
                    'reason' => $product->is_active ? 'variant_inactive' : 'product_inactive',
                ];
                $unresolved = true;

                continue;
            }

            $priceResult = $this->channelPricing->variantPriceFromRows(
                $variant,
                $channel,
                $outletVariantRows->get((int) $variant->id),
                $channelVariantRows->get((int) $variant->id),
            );

            if (! $priceResult->isAvailable()) {
                $changes[] = [
                    'variant_id' => $item->variantId,
                    'type' => 'unavailable',
                    'reason' => $this->unavailableReason(
                        $priceResult->status,
                        $outletVariantRows->get((int) $variant->id)?->is_available,
                        $channelVariantRows->get((int) $variant->id) !== null,
                    ),
                ];
                $unresolved = true;

                continue;
            }

            $basePrice = (string) $priceResult->price;
            $optionIds = $this->normalizeOptionIds($item->selectedOptionIds);

            // Structural selection validity mirrors ModifierSimulationService.
            $this->assertModifierSelectionIsValid(
                $index,
                $variant,
                $product,
                $optionIds,
                $catalog,
            );

            $selectedModifiers = [];
            $actualDeltas = [];
            $modifierUnavailable = false;

            foreach ($optionIds as $optionId) {
                $option = $catalog['options']->get($optionId);

                if (! $option instanceof ModifierOption) {
                    $changes[] = [
                        'variant_id' => $item->variantId,
                        'modifier_option_id' => $optionId,
                        'type' => 'modifier_unavailable',
                        'reason' => 'modifier_option_unavailable',
                    ];
                    $modifierUnavailable = true;

                    continue;
                }

                $modifierResult = $this->channelPricing->modifierPriceFromRows(
                    $option,
                    $channel,
                    $outletOptionRows->get($optionId),
                    $channelOptionRows->get($optionId),
                );

                if (! $modifierResult->isAvailable()) {
                    $changes[] = [
                        'variant_id' => $item->variantId,
                        'modifier_option_id' => $optionId,
                        'type' => 'modifier_unavailable',
                        'reason' => $this->unavailableReason(
                            $modifierResult->status,
                            $outletOptionRows->get($optionId)?->is_available,
                            $channelOptionRows->get($optionId) !== null,
                        ),
                    ];
                    $modifierUnavailable = true;

                    continue;
                }

                $group = $catalog['groups']->get((int) $option->modifier_group_id);

                if (! $group instanceof ModifierGroup) {
                    $modifierUnavailable = true;

                    continue;
                }

                $delta = BcMath::round((string) $modifierResult->price, BcMath::MONEY_SCALE);
                $actualDeltas[$optionId] = $delta;

                $selectedModifiers[] = [
                    'option' => $option,
                    'group' => $group,
                    'option_id' => $optionId,
                    'group_id' => (int) $option->modifier_group_id,
                    'option_name' => (string) $option->name,
                    'group_name' => (string) $group->name,
                    'price_delta' => $delta,
                ];
            }

            if ($modifierUnavailable) {
                $unresolved = true;

                continue;
            }

            $modifiersTotal = '0.00';

            foreach ($selectedModifiers as $modifier) {
                $modifiersTotal = bcadd($modifiersTotal, $modifier['price_delta'], BcMath::MONEY_SCALE);
            }

            $unitPrice = BcMath::round(bcadd($basePrice, $modifiersTotal, BcMath::MONEY_SCALE), BcMath::MONEY_SCALE);

            if ($item->expectedUnitPrice !== null) {
                $expectedUnitPrice = $this->canonicalMoney($item->expectedUnitPrice);

                if (bccomp($expectedUnitPrice, $unitPrice, BcMath::MONEY_SCALE) !== 0) {
                    $changes[] = [
                        'variant_id' => $item->variantId,
                        'type' => 'price_changed',
                        'expected_unit_price' => $expectedUnitPrice,
                        'current_unit_price' => $unitPrice,
                    ];
                }
            }

            if ($item->expectedModifierPriceDeltas !== null) {
                foreach ($item->expectedModifierPriceDeltas as $optionId => $expectedDelta) {
                    $optionId = (int) $optionId;
                    $expected = $this->canonicalMoney((string) $expectedDelta);
                    $current = $actualDeltas[$optionId] ?? null;

                    if ($current === null || bccomp($expected, $current, BcMath::MONEY_SCALE) !== 0) {
                        $changes[] = [
                            'variant_id' => $item->variantId,
                            'modifier_option_id' => $optionId,
                            'type' => 'modifier_price_changed',
                            'expected_price_delta' => $expected,
                            'current_price_delta' => $current,
                        ];
                    }
                }
            }

            // Resolve HPP and stock composition using the order semantics
            // (an empty composition is missing_recipe, not complete at 0.00).
            $resolvedRecipe = null;
            $unitHpp = null;
            $itemHppStatus = OrderPricingResult::HPP_NOT_APPLICABLE;

            if ($withCosting) {
                $optionModels = array_map(
                    static fn (array $modifier): ModifierOption => $modifier['option'],
                    $selectedModifiers,
                );

                $cost = $this->lineCostResolver->resolve(
                    $variant,
                    $optionModels,
                    (string) $product->stock_mode,
                    $unitPrice,
                    $targetFoodCostPercent !== null ? (string) $targetFoodCostPercent : null,
                );

                $resolvedRecipe = $cost['recipe'];
                $itemHppStatus = $cost['status'];
                $unitHpp = $cost['hpp'];
            }

            $preparedItems[] = [
                'item' => $item,
                'variant' => $variant,
                'product' => $product,
                'selected_modifiers' => $selectedModifiers,
                'unit_base_price' => $basePrice,
                'unit_modifiers_total' => $modifiersTotal,
                'unit_price' => $unitPrice,
                'is_taxable' => (bool) $product->is_taxable,
                'is_service_chargeable' => (bool) $product->is_service_chargeable,
                'resolved_recipe' => $resolvedRecipe,
                'hpp_status' => $itemHppStatus,
                'unit_hpp' => $unitHpp,
            ];

            $pricingLines[] = [
                'unit_price' => $unitPrice,
                'quantity' => $item->quantity,
                'is_taxable' => (bool) $product->is_taxable,
                'is_service_chargeable' => (bool) $product->is_service_chargeable,
                'unit_hpp' => $unitHpp,
                'hpp_status' => $itemHppStatus,
            ];
        }

        return [
            'items' => $preparedItems,
            'pricing_lines' => $pricingLines,
            'unresolved' => $unresolved,
        ];
    }

    /**
     * Lock catalog references in the PRD total order:
     * modifier_groups -> modifier_options -> products -> product_variants.
     *
     * @param  list<int>  $variantIds
     * @param  list<int>  $selectedOptionIds
     * @return array{
     *     variants: Collection<int, ProductVariant>,
     *     products: Collection<int, Product>,
     *     groups: Collection<int, ModifierGroup>,
     *     options: Collection<int, ModifierOption>,
     *     attachments: array<int, array<int, object>>
     * }
     */
    private function lockCatalogReferences(array $variantIds, array $selectedOptionIds, bool $lock = true): array
    {
        $preVariants = $variantIds === []
            ? collect()
            : ProductVariant::withTrashed()->whereIn('id', $variantIds)->get(['id', 'product_id']);

        $productIds = $preVariants
            ->pluck('product_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $groupIds = [];

        if ($selectedOptionIds !== []) {
            $groupIds = DB::table('modifier_options')
                ->whereIn('id', $selectedOptionIds)
                ->pluck('modifier_group_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
        }

        if ($productIds !== []) {
            $groupIds = array_merge(
                $groupIds,
                DB::table('product_modifier_groups')
                    ->whereIn('product_id', $productIds)
                    ->pluck('modifier_group_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all(),
            );
        }

        $groupIds = array_values(array_unique($groupIds));
        sort($groupIds, SORT_NUMERIC);

        $groups = $groupIds === []
            ? new Collection
            : ModifierGroup::withTrashed()
                ->whereIn('id', $groupIds)
                ->orderBy('id')
                ->when($lock, static fn (Builder $query) => $query->lockForUpdate())
                ->get()
                ->keyBy('id');

        $options = $groupIds === []
            ? new Collection
            : ModifierOption::withTrashed()
                ->whereIn('modifier_group_id', $groupIds)
                ->orderBy('id')
                ->when($lock, static fn (Builder $query) => $query->lockForUpdate())
                ->get()
                ->keyBy('id');

        $products = $productIds === []
            ? new Collection
            : Product::withTrashed()
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->when($lock, static fn (Builder $query) => $query->lockForUpdate())
                ->get()
                ->keyBy('id');

        $variants = $variantIds === []
            ? new Collection
            : ProductVariant::withTrashed()
                ->whereIn('id', $variantIds)
                ->orderBy('id')
                ->when($lock, static fn (Builder $query) => $query->lockForUpdate())
                ->get()
                ->keyBy('id');

        /** @var array<int, array<int, object>> $attachments */
        $attachments = [];

        if ($productIds !== []) {
            $rows = DB::table('product_modifier_groups')
                ->whereIn('product_id', $productIds)
                ->get();

            foreach ($rows as $row) {
                $attachments[(int) $row->product_id][(int) $row->modifier_group_id] = $row;
            }
        }

        return [
            'variants' => $variants,
            'products' => $products,
            'groups' => $groups,
            'options' => $options,
            'attachments' => $attachments,
        ];
    }

    /**
     * @param  list<int>  $optionIds
     * @param  array{
     *     variants: Collection<int, ProductVariant>,
     *     products: Collection<int, Product>,
     *     groups: Collection<int, ModifierGroup>,
     *     options: Collection<int, ModifierOption>,
     *     attachments: array<int, array<int, object>>
     * }  $catalog
     */
    private function assertModifierSelectionIsValid(
        int $index,
        ProductVariant $variant,
        Product $product,
        array $optionIds,
        array $catalog,
    ): void {
        $messages = [];
        /** @var array<int, list<ModifierOption>> $byGroup */
        $byGroup = [];

        foreach ($optionIds as $optionId) {
            $option = $catalog['options']->get($optionId);

            if (! $option instanceof ModifierOption || $option->trashed()) {
                $messages[] = 'One or more selected modifier options no longer exist.';

                continue;
            }

            $group = $catalog['groups']->get((int) $option->modifier_group_id);

            if (! $group instanceof ModifierGroup || $group->trashed()) {
                $messages[] = "Modifier option \"{$option->name}\" belongs to a group that no longer exists.";

                continue;
            }

            if (! $option->is_active || ! $group->is_active) {
                $messages[] = "Modifier option \"{$option->name}\" or its group is inactive.";

                continue;
            }

            $attachment = $catalog['attachments'][(int) $product->id][(int) $group->id] ?? null;

            if ($attachment === null) {
                $messages[] = "Modifier group \"{$group->name}\" is not attached to this product.";

                continue;
            }

            $byGroup[(int) $group->id][] = $option;
        }

        foreach ($byGroup as $groupId => $groupOptions) {
            $group = $catalog['groups']->get($groupId);
            $attachment = $catalog['attachments'][(int) $product->id][$groupId] ?? null;

            if (! $group instanceof ModifierGroup || $attachment === null) {
                continue;
            }

            $minimum = $attachment->min_select_override ?? $group->min_select;
            $maximum = $attachment->max_select_override ?? $group->max_select;
            $count = count($groupOptions);

            if ($group->selection_type === 'single' && $count > 1) {
                $messages[] = "Modifier group \"{$group->name}\" is single-select; only one option may be chosen.";
            }

            if ($count < $minimum) {
                $messages[] = "Modifier group \"{$group->name}\" requires at least {$minimum} option(s); {$count} selected.";
            }

            if ($count > $maximum) {
                $messages[] = "Modifier group \"{$group->name}\" allows at most {$maximum} option(s); {$count} selected.";
            }
        }

        // Required groups that the omitted from the selection are invalid:
        // checkout cannot sell a variant without its mandatory modifiers.
        foreach ($catalog['attachments'][(int) $product->id] ?? [] as $groupId => $attachment) {
            $group = $catalog['groups']->get($groupId);

            if (! $group instanceof ModifierGroup || $group->trashed() || ! $group->is_active) {
                continue;
            }

            if (isset($byGroup[$groupId])) {
                continue;
            }

            $minimum = $attachment->min_select_override ?? $group->min_select;

            if ($minimum > 0) {
                $messages[] = "Modifier group \"{$group->name}\" requires at least {$minimum} option(s); 0 selected.";
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages([
                "items.{$index}.selected_option_ids" => $messages,
            ]);
        }
    }

    private function unavailableReason(
        string $status,
        ?bool $outletAvailable = null,
        bool $hasChannelRow = true,
    ): string {
        return match ($status) {
            'outlet_not_assigned' => 'outlet_not_assigned',
            'channel_price_missing' => 'channel_price_missing',
            'unavailable' => $outletAvailable === false
                ? 'outlet_sold_out'
                : 'channel_unavailable',
            default => $hasChannelRow ? 'channel_unavailable' : 'channel_price_missing',
        };
    }

    // ==========================================
    // PAYMENT
    // ==========================================

    private function resolvePayments(
        CheckoutOrderData $data,
        SalesChannel $channel,
        OrderPricingResult $pricing,
        Outlet $outlet,
    ): ProcessedPayments {
        $settings = $this->paymentSettings->forOutlet((int) $outlet->id);

        $lines = array_map(
            static fn (CheckoutPaymentData $payment): PaymentLineData => new PaymentLineData(
                paymentMethod: $payment->paymentMethod,
                amount: $payment->amount,
                cashReceived: $payment->cashReceived,
                externalReference: $payment->externalReference,
                referenceNumber: $payment->referenceNumber,
                issuerLabel: $payment->issuerLabel,
                cardLast4: $payment->cardLast4,
            ),
            $data->payments,
        );

        return $this->paymentProcessor->process(new PaymentContext(
            channelType: (string) $channel->channel_type,
            grandTotal: $pricing->grandTotal,
            expectedRoundingMode: $data->expectedRoundingMode,
            settings: $settings,
            lines: $lines,
        ));
    }

    // ==========================================
    // PERSISTENCE
    // ==========================================

    /**
     * @param  list<array<string, mixed>>  $preparedItems
     */
    private function persistOrder(
        CheckoutOrderData $data,
        string $idempotencyKey,
        string $fingerprint,
        User $actor,
        Outlet $outlet,
        ?CashierShift $shift,
        SalesChannel $channel,
        OutletSalesChannel $channelConfig,
        array $preparedItems,
        OrderPricingResult $pricing,
        ProcessedPayments $payments,
        bool $isGracePeriodOrder,
        bool $settledAfterShiftClose = false,
        ?int $equalSplitParentBillId = null,
        string $status = Order::STATUS_COMPLETED,
        ?string $paidAmount = null,
        ?string $remainingAmount = null,
        ?int $openBillId = null,
        bool $isRemoteOrder = false,
        bool $suppressKds = false,
    ): Order {
        $orderNumber = $this->orderNumbers->next($outlet);
        $completedAt = $status === Order::STATUS_AWAITING_REMOTE_PAYMENT ? null : now();
        $stockPlan = $this->buildStockPlan($preparedItems);

        $hasStockWarning = in_array(
            $pricing->hppStatus,
            [OrderPricingResult::HPP_INCOMPLETE, OrderPricingResult::HPP_MISSING_RECIPE],
            true,
        );

        $order = Order::query()->create([
            'outlet_id' => $outlet->id,
            'cashier_shift_id' => $shift?->id,
            'cashier_user_id' => $actor->getAuthIdentifier(),
            'is_remote_order' => $isRemoteOrder,
            'suppress_kds' => $suppressKds,
            'sales_channel_id' => $channel->id,
            'equal_split_parent_bill_id' => $equalSplitParentBillId,
            'open_bill_id' => $openBillId,
            'stock_plan' => $stockPlan,
            'order_number' => $orderNumber,
            'status' => $status,
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => $fingerprint,
            'is_grace_period_order' => $isGracePeriodOrder,
            'has_stock_warning' => $hasStockWarning,
            'channel_code_snapshot' => $channel->code,
            'channel_name_snapshot' => $channel->name,
            'channel_type_snapshot' => $channel->channel_type,
            'commission_percent_snapshot' => BcMath::round((string) $channelConfig->commission_percent, BcMath::MONEY_SCALE),
            'tax_rate_percent_snapshot' => BcMath::round((string) $channelConfig->tax_rate_percent, BcMath::MONEY_SCALE),
            'service_charge_rate_percent_snapshot' => BcMath::round((string) $channelConfig->service_charge_rate_percent, BcMath::MONEY_SCALE),
            'tax_inclusive_snapshot' => (bool) $channelConfig->tax_inclusive,
            'service_charge_taxable_snapshot' => (bool) $channelConfig->service_charge_taxable,
            'subtotal_amount' => $pricing->subtotalAmount,
            'service_charge_amount' => $pricing->serviceChargeAmount,
            'item_tax_amount' => $pricing->itemTaxAmount,
            'service_charge_tax_amount' => $pricing->serviceChargeTaxAmount,
            'tax_amount' => $pricing->taxAmount,
            'rounding_amount' => $payments->roundingAmount,
            'grand_total' => $pricing->grandTotal,
            'paid_amount' => $paidAmount ?? BcMath::round((string) $pricing->grandTotal, BcMath::MONEY_SCALE),
            'remaining_amount' => $remainingAmount ?? '0.00',
            'commission_amount' => $pricing->commissionAmount,
            'net_proceeds' => $pricing->netProceeds,
            'merchant_payout_estimate' => $pricing->merchantPayoutEstimate,
            'total_hpp_snapshot' => $pricing->totalHpp,
            'hpp_status' => $pricing->hppStatus,
            'settled_after_shift_close' => $settledAfterShiftClose,
            'customer_note' => $data->customerNote,
            'version' => 0,
            'completed_at' => $completedAt,
        ]);

        foreach ($preparedItems as $index => $prepared) {
            /** @var CheckoutOrderItemData $item */
            $item = $prepared['item'];
            $pricedLine = $pricing->lines[$index];
            $synthetic = (bool) ($prepared['is_equal_split_synthetic'] ?? false);

            if ($synthetic) {
                $orderItem = OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => null,
                    'product_variant_id' => null,
                    'is_equal_split_synthetic' => true,
                    'product_name_snapshot' => (string) $prepared['product_name_snapshot'],
                    'variant_name_snapshot' => (string) $prepared['variant_name_snapshot'],
                    'sku_snapshot' => (string) $prepared['sku_snapshot'],
                    'is_taxable_snapshot' => (bool) $prepared['is_taxable'],
                    'is_service_chargeable_snapshot' => (bool) $prepared['is_service_chargeable'],
                    'unit_base_price' => $prepared['unit_base_price'],
                    'unit_modifiers_total' => $prepared['unit_modifiers_total'],
                    'unit_price' => $prepared['unit_price'],
                    'quantity' => $item->quantity,
                    'line_subtotal' => $pricedLine->lineSubtotal,
                    'unit_hpp_snapshot' => null,
                    'line_hpp_snapshot' => null,
                    'hpp_status' => OrderPricingResult::HPP_NOT_APPLICABLE,
                    'notes' => $item->notes,
                ]);
            } else {
                /** @var ProductVariant $variant */
                $variant = $prepared['variant'];
                /** @var Product $product */
                $product = $prepared['product'];

                $orderItem = OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_variant_id' => $variant->id,
                    'is_equal_split_synthetic' => false,
                    'product_name_snapshot' => (string) ($prepared['product_name_snapshot'] ?? $product->name),
                    'variant_name_snapshot' => (string) ($prepared['variant_name_snapshot'] ?? $variant->name),
                    'sku_snapshot' => (string) ($prepared['sku_snapshot'] ?? $variant->sku),
                    'is_taxable_snapshot' => $prepared['is_taxable'],
                    'is_service_chargeable_snapshot' => $prepared['is_service_chargeable'],
                    'unit_base_price' => $prepared['unit_base_price'],
                    'unit_modifiers_total' => $prepared['unit_modifiers_total'],
                    'unit_price' => $prepared['unit_price'],
                    'quantity' => $item->quantity,
                    'line_subtotal' => $pricedLine->lineSubtotal,
                    'unit_hpp_snapshot' => $prepared['unit_hpp'],
                    'line_hpp_snapshot' => $pricedLine->lineHpp,
                    'hpp_status' => $prepared['hpp_status'],
                    'notes' => $item->notes,
                ]);
            }

            foreach ($prepared['selected_modifiers'] as $modifier) {
                OrderItemModifier::query()->create([
                    'order_item_id' => $orderItem->id,
                    'modifier_group_id' => $modifier['group_id'],
                    'modifier_option_id' => $modifier['option_id'],
                    'group_name_snapshot' => $modifier['group_name'],
                    'option_name_snapshot' => $modifier['option_name'],
                    'price_delta_snapshot' => $modifier['price_delta'],
                ]);
            }
        }

        foreach ($payments->lines as $line) {
            OrderPayment::query()->create([
                'order_id' => $order->id,
                'payment_method' => $line->paymentMethod,
                'provider' => $line->provider,
                'payment_status' => $line->paymentStatus,
                'amount' => $line->amount,
                'applied_amount' => $line->amount,
                'tendered_amount' => $line->cashReceived ?? $line->amount,
                'status' => OrderPayment::STATUS_POSTED,
                'cash_received' => $line->cashReceived,
                'change_amount' => $line->changeAmount,
                'external_reference' => $line->externalReference,
                'reference_number' => $line->referenceNumber,
                'issuer_label' => $line->issuerLabel,
                'card_last4' => $line->cardLast4,
                'recorded_by_user_id' => $actor->id,
                'paid_at' => $completedAt,
                'payment_intent_id' => $line->paymentIntentId,
                'mdr_rate_id' => $line->mdrRateId,
                'mdr_percent_rate_snapshot' => $line->mdrPercentRateSnapshot,
                'mdr_fixed_fee_snapshot' => $line->mdrFixedFeeSnapshot,
                'mdr_amount' => $line->mdrAmount,
                'fee_bearer' => $line->feeBearer,
                'net_settlement_amount' => $line->netSettlementAmount,
                'external_payment_id' => $line->externalPaymentId,
            ]);
        }

        return $order;
    }

    // ==========================================
    // STOCK (SALE_OUT)
    // ==========================================

    /**
     * Aggregate every recipe-based item's resolved composition per raw
     * material and issue one SALE_OUT per material in ascending id order.
     *
     * Stock is issued at the gross quantity (net adjusted for yield), which
     * matches the HPP calculation and the physical amount consumed.
     *
     * @param  list<array<string, mixed>>  $preparedItems
     */
    /**
     * @param  list<array<string, mixed>>  $preparedItems
     * @return list<list<array{raw_material_id: int, qty: string}>>
     */
    private function buildStockPlan(array $preparedItems): array
    {
        $plan = [];

        foreach ($preparedItems as $prepared) {
            $resolved = $prepared['resolved_recipe'] ?? null;

            if ($resolved === null || $resolved->stockMode === 'none') {
                $plan[] = [];

                continue;
            }

            $quantity = (string) $prepared['item']->quantity;
            $rows = [];

            foreach ($resolved->components as $component) {
                $qty = BcMath::round(bcmul($component->grossQtyBase, $quantity, BcMath::SCALE), BcMath::STORAGE_SCALE);

                if (! BcMath::isZero($qty)) {
                    $rows[$component->rawMaterialId] = bcadd($rows[$component->rawMaterialId] ?? '0', $qty, BcMath::SCALE);
                }
            }

            ksort($rows, SORT_NUMERIC);
            $itemPlan = [];

            foreach ($rows as $rawMaterialId => $qty) {
                $itemPlan[] = ['raw_material_id' => (int) $rawMaterialId, 'qty' => BcMath::round((string) $qty, BcMath::STORAGE_SCALE)];
            }

            $plan[] = $itemPlan;
        }

        return $plan;
    }

    /**
     * Issue one SALE_OUT per (order_item, raw material) from the immutable
     * stock plan so refund restock can replay the exact historical cost.
     *
     * @param  list<array<string, mixed>>  $preparedItems
     */
    private function deductStock(array $preparedItems, Order $order, Outlet $outlet, User $actor): void
    {
        $plan = $order->stock_plan ?? $this->buildStockPlan($preparedItems);

        if ($plan === []) {
            return;
        }

        $orderItems = $order->items()->orderBy('id')->get()->values();
        $singleItem = $orderItems->count() === 1;

        foreach ($orderItems as $index => $orderItem) {
            $itemPlan = $plan[$index] ?? null;

            if (! is_array($itemPlan)) {
                continue;
            }

            foreach ($itemPlan as $row) {
                $rawMaterialId = (int) ($row['raw_material_id'] ?? 0);
                $qty = BcMath::round((string) ($row['qty'] ?? '0'), BcMath::STORAGE_SCALE);

                if ($rawMaterialId <= 0 || BcMath::isZero($qty)) {
                    continue;
                }

                $idempotencyKey = $singleItem
                    ? OrderStockReference::saleIdempotencyKey((int) $order->id, $rawMaterialId)
                    : "order-{$order->id}-item-{$orderItem->id}-sale-{$rawMaterialId}";

                try {
                    $this->inventory->processStockMovement(
                        new StockMovementData(
                            rawMaterialId: $rawMaterialId,
                            movementType: 'SALE_OUT',
                            quantity: null,
                            reason: "Order sale {$order->order_number}",
                            referenceId: OrderStockReference::forOrder((int) $order->id),
                            inputQty: $qty,
                            orderItemId: (int) $orderItem->id,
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
    }
}
