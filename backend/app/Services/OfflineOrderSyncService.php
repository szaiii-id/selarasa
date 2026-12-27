<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Payments\PaymentProcessorInterface;
use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\DTOs\Order\OrderPricingResult;
use App\DTOs\Payment\PaymentContext;
use App\DTOs\Payment\PaymentLineData;
use App\DTOs\StockMovementData;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InventoryBaselineConflictException;
use App\Exceptions\OfflineDeviceDeactivatedException;
use App\Exceptions\OfflineOverrideForbiddenException;
use App\Exceptions\OfflineSyncConflictException;
use App\Exceptions\PaymentValidationException;
use App\Exceptions\ShiftNotOwnedException;
use App\Models\CashierShift;
use App\Models\ModifierOption;
use App\Models\OfflineSyncEvent;
use App\Models\OfflineSyncIssue;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletCatalogSetting;
use App\Models\OutletIngredient;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletPaymentSetting;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\PosDevice;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\User;
use App\Services\Order\OrderLineCostResolver;
use App\Services\Order\OrderNumberService;
use App\Services\Order\OrderPricingService;
use App\Support\BcMath;
use App\Support\OrderStockReference;
use App\Support\OutletContext;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Bounded append-only outbox sync engine (PRD-SR-OFF-001).
 *
 * Each order is processed in its own DB transaction so a malformed payload
 * never poisons the rest of the batch. Financial integrity is preserved even
 * when stock cannot be issued or pricing drifted: the order is stored with
 * snapshot prices, SALE_OUT is retried inside a savepoint and deferred to the
 * review queue when blocked.
 */
final class OfflineOrderSyncService
{
    private const MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    private const SNAPSHOT_MONEY_PATTERN = '/^\d{1,16}(\.\d{1,2})?$/';

    private const MAX_QUANTITY = 999;

    private const KDS_SUPPRESSION_MINUTES = 15;

    private const CLOCK_SKEW_TOLERANCE_MINUTES = 5;

    public function __construct(
        private readonly OrderNumberService $orderNumbers,
        private readonly OrderPricingService $orderPricing,
        private readonly OrderLineCostResolver $lineCosts,
        private readonly InventoryService $inventory,
        private readonly Kds\KdsTicketService $kds,
        private readonly PaymentProcessorInterface $paymentProcessor,
        private readonly OutletPaymentSettingRepositoryInterface $paymentSettings,
        private readonly OutletAccessService $outletAccess,
        private readonly OutletContext $outletContext,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{server_time: string, results: list<array<string, mixed>>}
     */
    public function syncOrders(array $payload, User $actor): array
    {
        $deviceUuid = strtolower(trim((string) $payload['device_uuid']));
        $device = PosDevice::query()->with('outlet')->where('device_uuid', $deviceUuid)->first();

        if ($device === null || ! $device->outlet instanceof Outlet) {
            throw ValidationException::withMessages([
                'device_uuid' => ['The device UUID is not registered.'],
            ]);
        }

        $outlet = $device->outlet;
        $adminOverride = (bool) ($payload['admin_override'] ?? false);
        $overrideReason = isset($payload['override_reason']) ? trim((string) $payload['override_reason']) : null;

        if ($adminOverride) {
            if ($actor->roleValue() !== 'admin') {
                throw new OfflineOverrideForbiddenException;
            }

            if ($overrideReason === null || $overrideReason === '') {
                throw ValidationException::withMessages([
                    'override_reason' => ['An override reason is required for admin_override sync.'],
                ]);
            }
        }

        if (! $outlet->is_active && ! $adminOverride) {
            throw OfflineSyncConflictException::outletInactive((int) $outlet->id);
        }

        if (! $device->is_active && ! $adminOverride) {
            throw new OfflineDeviceDeactivatedException;
        }

        if (! $adminOverride
            && $actor->roleValue() === 'manager'
            && ! $this->outletAccess->hasAccess($actor, (int) $outlet->id, true)) {
            throw new HttpException(403, 'outlet_access_denied');
        }

        $orders = array_values((array) ($payload['orders'] ?? []));

        // Security pre-scan: a cashier can never upload another cashier's
        // shift, even as one order inside an otherwise valid batch.
        if ($actor->roleValue() === 'cashier') {
            foreach ($orders as $orderPayload) {
                if (! is_array($orderPayload) || ! isset($orderPayload['cashier_shift_id'])) {
                    continue;
                }

                $shift = CashierShift::query()->find((int) $orderPayload['cashier_shift_id']);

                if ($shift !== null
                    && (int) $shift->outlet_id === (int) $outlet->id
                    && (string) $shift->user_id !== (string) $actor->id) {
                    throw new ShiftNotOwnedException('Unauthorized action: you cannot sync an offline order from another cashier shift.');
                }
            }
        }

        $this->outletContext->useOutlet($outlet);

        $results = [];

        foreach ($orders as $index => $orderPayload) {
            $results[] = $this->syncOne($orderPayload, $index, $device, $outlet, $actor, $adminOverride, $overrideReason);
        }

        if ($results !== []) {
            PosDevice::query()->whereKey($device->id)->update(['last_synced_at' => now()]);
        }

        return [
            'server_time' => now()->toIso8601String(),
            'results' => $results,
        ];
    }

    public function retryStockDeduction(int $outletId, int $issueId, User $actor): array
    {
        $previewIssue = OfflineSyncIssue::query()
            ->where('outlet_id', $outletId)
            ->whereKey($issueId)
            ->first();

        if ($previewIssue === null) {
            throw (new ModelNotFoundException)->setModel(OfflineSyncIssue::class, [$issueId]);
        }

        $previewOrder = Order::query()
            ->where('outlet_id', $outletId)
            ->whereKey($previewIssue->order_id)
            ->first();

        if ($previewOrder === null) {
            throw (new ModelNotFoundException)->setModel(Order::class, [$previewIssue->order_id]);
        }

        return DB::transaction(function () use ($outletId, $issueId, $actor, $previewOrder): array {
            $outlet = Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();

            CashierShift::query()->whereKey($previewOrder->cashier_shift_id)->lockForUpdate()->first();

            $order = Order::query()
                ->where('outlet_id', $outletId)
                ->whereKey($previewOrder->id)
                ->lockForUpdate()
                ->firstOrFail();

            $issues = OfflineSyncIssue::query()
                ->where('outlet_id', $outletId)
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var OfflineSyncIssue|null $issue */
            $issue = $issues->firstWhere('id', $issueId);

            if ($issue === null) {
                throw (new ModelNotFoundException)->setModel(OfflineSyncIssue::class, [$issueId]);
            }

            if (! $issue->isDeferredType()) {
                throw OfflineSyncConflictException::issueNotDeferred($issueId);
            }

            // A repeated retry after success is a safe no-op.
            if ($order->inventory_deduction_status === 'posted') {
                return [
                    'order' => $order->fresh(),
                    'issue' => $issue->fresh(),
                    'issues' => $issues->map(fn (OfflineSyncIssue $row): OfflineSyncIssue => $row->fresh())->all(),
                    'replayed' => true,
                ];
            }

            if ($issue->status === OfflineSyncIssue::STATUS_RESOLVED) {
                throw OfflineSyncConflictException::issueAlreadyResolved($issueId);
            }

            if ($order->inventory_deduction_status !== 'deferred') {
                throw OfflineSyncConflictException::issueNotDeferred($issueId);
            }

            $totals = $this->stockTotalsForOrder($order);

            try {
                $this->assertStockBalancesCanBeDeducted($totals, $outlet);

                DB::transaction(function () use ($totals, $order, $outlet, $actor): void {
                    foreach ($totals as $rawMaterialId => $qty) {
                        $this->inventory->processStockMovement(
                            new StockMovementData(
                                rawMaterialId: (int) $rawMaterialId,
                                movementType: 'SALE_OUT',
                                quantity: null,
                                reason: "Order sale {$order->order_number}",
                                referenceId: OrderStockReference::forOrder((int) $order->id),
                                inputQty: $qty,
                            ),
                            $actor,
                            OrderStockReference::saleIdempotencyKey((int) $order->id, (int) $rawMaterialId),
                            $outlet,
                        );
                    }
                });
            } catch (InventoryBaselineConflictException $exception) {
                throw OfflineSyncConflictException::stockStillUnavailable(
                    $exception->getMessage(),
                    ['error_code' => $exception->errorCode, 'detail' => $exception->detail],
                );
            } catch (InsufficientStockException $exception) {
                throw OfflineSyncConflictException::stockStillUnavailable(
                    $exception->getMessage(),
                    ['raw_material_ids' => array_keys($totals)],
                );
            }

            $order->update(['inventory_deduction_status' => 'posted']);

            $remainingNeedsReview = 0;
            $now = now();

            foreach ($issues as $row) {
                if (in_array($row->issue_type, OfflineSyncIssue::DEFERRED_TYPES, true)
                    && $row->status === OfflineSyncIssue::STATUS_OPEN) {
                    $row->update([
                        'status' => OfflineSyncIssue::STATUS_RESOLVED,
                        'resolved_by' => $actor->id,
                        'resolved_at' => $now,
                        'resolution_note' => $row->resolution_note ?: 'Stok berhasil dipotong ulang.',
                    ]);
                }
            }

            foreach ($issues as $row) {
                $fresh = $row->fresh();

                if ($fresh !== null
                    && $fresh->severity === OfflineSyncIssue::SEVERITY_NEEDS_REVIEW
                    && $fresh->status === OfflineSyncIssue::STATUS_OPEN) {
                    $remainingNeedsReview++;
                }
            }

            if ($remainingNeedsReview === 0) {
                $order->update(['sync_review_status' => 'resolved']);
            }

            $this->recordEvent(
                $outletId,
                (int) $order->id,
                $issueId,
                OfflineSyncEvent::EVENT_STOCK_DEDUCTION_RETRIED,
                $actor,
                ['raw_material_ids' => array_keys($totals)],
            );
            $this->recordEvent(
                $outletId,
                (int) $order->id,
                $issueId,
                OfflineSyncEvent::EVENT_STOCK_DEDUCTION_POSTED,
                $actor,
                ['raw_material_ids' => array_keys($totals)],
            );

            return [
                'order' => $order->fresh(),
                'issue' => $issue->fresh(),
                'issues' => OfflineSyncIssue::query()
                    ->where('outlet_id', $outletId)
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->get()
                    ->all(),
                'replayed' => false,
            ];
        });
    }

    public function resolveIssue(int $outletId, int $issueId, User $actor, string $note): array
    {
        $note = trim($note);

        if ($note === '') {
            throw ValidationException::withMessages([
                'resolution_note' => ['The resolution note is required.'],
            ]);
        }

        $previewIssue = OfflineSyncIssue::query()
            ->where('outlet_id', $outletId)
            ->whereKey($issueId)
            ->first();

        if ($previewIssue === null) {
            throw (new ModelNotFoundException)->setModel(OfflineSyncIssue::class, [$issueId]);
        }

        $previewOrder = Order::query()
            ->where('outlet_id', $outletId)
            ->whereKey($previewIssue->order_id)
            ->firstOrFail();

        return DB::transaction(function () use ($outletId, $issueId, $actor, $note, $previewOrder): array {
            Outlet::query()->whereKey($outletId)->lockForUpdate()->firstOrFail();
            CashierShift::query()->whereKey($previewOrder->cashier_shift_id)->lockForUpdate()->first();

            $order = Order::query()
                ->where('outlet_id', $outletId)
                ->whereKey($previewOrder->id)
                ->lockForUpdate()
                ->firstOrFail();

            $issues = OfflineSyncIssue::query()
                ->where('outlet_id', $outletId)
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var OfflineSyncIssue|null $issue */
            $issue = $issues->firstWhere('id', $issueId);

            if ($issue === null) {
                throw (new ModelNotFoundException)->setModel(OfflineSyncIssue::class, [$issueId]);
            }

            if ($issue->status === OfflineSyncIssue::STATUS_RESOLVED) {
                return [
                    'order' => $order->fresh(),
                    'issue' => $issue->fresh(),
                    'issues' => $issues->all(),
                ];
            }

            $issue->update([
                'status' => OfflineSyncIssue::STATUS_RESOLVED,
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
                'resolution_note' => $note,
            ]);

            $remainingNeedsReview = OfflineSyncIssue::query()
                ->where('outlet_id', $outletId)
                ->where('order_id', $order->id)
                ->where('severity', OfflineSyncIssue::SEVERITY_NEEDS_REVIEW)
                ->where('status', OfflineSyncIssue::STATUS_OPEN)
                ->whereKeyNot($issue->id)
                ->exists();

            if (! $remainingNeedsReview) {
                $order->update(['sync_review_status' => 'resolved']);
            } else {
                $order->update(['sync_review_status' => 'needs_review']);
            }

            $this->recordEvent(
                $outletId,
                (int) $order->id,
                (int) $issue->id,
                OfflineSyncEvent::EVENT_ISSUE_RESOLVED,
                $actor,
                [
                    'issue_type' => $issue->issue_type,
                    'resolution_note' => $note,
                ],
            );

            return [
                'order' => $order->fresh(),
                'issue' => $issue->fresh(),
                'issues' => OfflineSyncIssue::query()
                    ->where('outlet_id', $outletId)
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->get()
                    ->all(),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function syncOne(
        mixed $orderPayload,
        int $index,
        PosDevice $initialDevice,
        Outlet $outlet,
        User $actor,
        bool $adminOverride,
        ?string $overrideReason,
    ): array {
        $rawUuid = is_array($orderPayload) && isset($orderPayload['client_order_uuid']) && is_string($orderPayload['client_order_uuid'])
            ? strtolower(trim($orderPayload['client_order_uuid']))
            : null;

        if (! is_array($orderPayload)) {
            return $this->rejectedResult($rawUuid, ['order' => ["Order at index {$index} must be an object."]]);
        }

        $validator = Validator::make($orderPayload, self::orderRules());

        if ($validator->fails()) {
            return $this->rejectedResult($rawUuid, $validator->errors()->toArray());
        }

        $validated = $validator->validated();
        $uuid = strtolower(trim((string) $validated['client_order_uuid']));
        $fingerprint = RequestFingerprint::make([
            'client_order_uuid' => $uuid,
            'order' => $orderPayload,
        ]);

        try {
            return DB::transaction(function () use (
                $validated,
                $uuid,
                $fingerprint,
                $initialDevice,
                $outlet,
                $actor,
                $adminOverride,
                $overrideReason,
            ): array {
                $lockedOutlet = Outlet::query()->whereKey($outlet->id)->lockForUpdate()->firstOrFail();
                $device = PosDevice::query()->whereKey($initialDevice->id)->lockForUpdate()->firstOrFail();

                if (! $device->is_active && ! $adminOverride) {
                    throw new OfflineDeviceDeactivatedException;
                }

                if (! $lockedOutlet->is_active && ! $adminOverride) {
                    throw OfflineSyncConflictException::outletInactive((int) $lockedOutlet->id);
                }

                $shift = CashierShift::query()
                    ->whereKey((int) $validated['cashier_shift_id'])
                    ->lockForUpdate()
                    ->first();

                if ($shift === null || (int) $shift->outlet_id !== (int) $lockedOutlet->id) {
                    throw ValidationException::withMessages([
                        'cashier_shift_id' => ['The selected cashier shift does not exist for this outlet.'],
                    ]);
                }

                if (isset($validated['cashier_user_id'])
                    && (string) $validated['cashier_user_id'] !== (string) $shift->user_id) {
                    throw ValidationException::withMessages([
                        'cashier_user_id' => ['The supplied cashier does not own the selected shift.'],
                    ]);
                }

                if ($actor->roleValue() === 'cashier' && (string) $shift->user_id !== (string) $actor->id) {
                    throw new ShiftNotOwnedException('Unauthorized action: you cannot sync an offline order from another cashier shift.');
                }

                $cashier = User::query()->find((string) $shift->user_id);
                $cashierInactive = $cashier === null || ! $cashier->is_active;

                if ($cashierInactive && ! $adminOverride) {
                    throw new HttpException(403, 'cashier_deactivated');
                }

                $idempotencyKey = 'offline:'.$uuid;
                $existing = Order::query()
                    ->where(function ($query) use ($idempotencyKey, $uuid): void {
                        $query->where('idempotency_key', $idempotencyKey)
                            ->orWhere('idempotency_key', $uuid)
                            ->orWhere('client_order_uuid', $uuid);
                    })
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    // Detect cross-outlet collisions globally so another outlet
                    // cannot create a duplicate order, but never reveal metadata
                    // belonging to the other outlet.
                    if ((int) $existing->outlet_id !== (int) $lockedOutlet->id) {
                        return $this->conflictResult($uuid);
                    }

                    // A timed-out online checkout may already have persisted the
                    // order under the raw UUID idempotency key. Reusing the same
                    // client_order_uuid on offline fallback must not duplicate it.
                    $onlineOriginal = (string) $existing->idempotency_key === $uuid
                        && $existing->client_order_uuid === null;

                    if ($onlineOriginal) {
                        if (! $this->onlineReplayMatches($existing, $shift, $actor, $validated)) {
                            return $this->conflictResult($uuid);
                        }
                    } elseif (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                        throw IdempotencyConflictException::keyReused();
                    }

                    $this->recordEvent(
                        (int) $lockedOutlet->id,
                        (int) $existing->id,
                        null,
                        OfflineSyncEvent::EVENT_ORDER_SYNC_REPLAYED,
                        $actor,
                        [
                            'client_order_uuid' => $uuid,
                            'device_uuid' => $device->device_uuid,
                        ],
                    );

                    $issues = OfflineSyncIssue::query()
                        ->where('outlet_id', $lockedOutlet->id)
                        ->where('order_id', $existing->id)
                        ->orderBy('id')
                        ->get();

                    return $this->resultFromExistingOrder(
                        $existing,
                        $issues->all(),
                        $uuid,
                        (int) $lockedOutlet->id,
                    );
                }

                $channel = SalesChannel::withTrashed()->whereKey((int) $validated['channel_id'])->first();

                if (! $channel instanceof SalesChannel || $channel->channel_type !== SalesChannel::TYPE_DIRECT) {
                    throw ValidationException::withMessages([
                        'channel_id' => ['The selected channel is not a valid offline direct channel.'],
                    ]);
                }

                $channelConfig = OutletSalesChannel::query()
                    ->where('outlet_id', $lockedOutlet->id)
                    ->where('sales_channel_id', $channel->id)
                    ->first();

                if (! $channelConfig instanceof OutletSalesChannel) {
                    throw ValidationException::withMessages([
                        'channel_id' => ['The selected channel is not configured for this outlet.'],
                    ]);
                }

                $taxConfig = $validated['tax_config'];
                $this->assertRate($taxConfig['tax_rate_percent'], 'tax_config.tax_rate_percent');
                $this->assertRate($taxConfig['service_charge_rate_percent'], 'tax_config.service_charge_rate_percent');

                $snapshotConfig = new OutletSalesChannel([
                    'outlet_id' => $lockedOutlet->id,
                    'sales_channel_id' => $channel->id,
                    'is_active' => true,
                    'commission_percent' => $channelConfig->commission_percent,
                    'tax_rate_percent' => $this->money((string) $taxConfig['tax_rate_percent']),
                    'service_charge_rate_percent' => $this->money((string) $taxConfig['service_charge_rate_percent']),
                    'tax_inclusive' => (bool) $taxConfig['tax_inclusive'],
                    'service_charge_taxable' => (bool) $taxConfig['service_charge_taxable'],
                ]);

                $roundingMode = (string) $validated['rounding_mode'];

                if (! in_array($roundingMode, OutletPaymentSetting::ROUNDING_MODES, true)) {
                    throw ValidationException::withMessages([
                        'rounding_mode' => ['The rounding mode is invalid.'],
                    ]);
                }

                $issues = [];
                $priceIssues = [];
                $missingIssues = [];
                $prepared = [];
                $pricingLines = [];
                $targetFoodCost = OutletCatalogSetting::query()
                    ->where('outlet_id', $lockedOutlet->id)
                    ->value('target_food_cost_percent');

                foreach ($validated['items'] as $itemIndex => $itemData) {
                    $basePrice = $this->money((string) $itemData['unit_base_price']);
                    $modifiersTotal = $this->money((string) $itemData['unit_modifiers_total']);
                    $unitPrice = $this->money((string) $itemData['unit_price']);
                    $lineSubtotal = $this->money((string) $itemData['line_subtotal']);
                    $quantity = (int) $itemData['quantity'];

                    if (bccomp($unitPrice, bcadd($basePrice, $modifiersTotal, BcMath::SCALE), BcMath::MONEY_SCALE) !== 0) {
                        throw ValidationException::withMessages([
                            "items.{$itemIndex}.unit_price" => ['unit_price must equal unit_base_price + unit_modifiers_total.'],
                        ]);
                    }

                    $expectedLine = BcMath::round(
                        bcmul($unitPrice, (string) $quantity, BcMath::SCALE),
                        BcMath::MONEY_SCALE,
                    );

                    if (bccomp($lineSubtotal, $expectedLine, BcMath::MONEY_SCALE) !== 0) {
                        throw ValidationException::withMessages([
                            "items.{$itemIndex}.line_subtotal" => ['line_subtotal does not match unit_price x quantity.'],
                        ]);
                    }

                    $modifiers = array_values((array) ($itemData['modifiers'] ?? []));
                    $modifierSum = '0';

                    foreach ($modifiers as $modifierIndex => $modifierData) {
                        $modifierSum = bcadd($modifierSum, $this->money((string) $modifierData['price_delta']), BcMath::SCALE);
                    }

                    if (bccomp($this->money($modifierSum), $modifiersTotal, BcMath::MONEY_SCALE) !== 0) {
                        throw ValidationException::withMessages([
                            "items.{$itemIndex}.unit_modifiers_total" => ['unit_modifiers_total does not match modifier price deltas.'],
                        ]);
                    }

                    $variantId = (int) $itemData['variant_id'];
                    $variant = ProductVariant::withTrashed()
                        ->with(['product' => fn ($query) => $query->withTrashed()])
                        ->find($variantId);
                    $product = $variant?->product;

                    $options = [];
                    $selectedModifiers = [];
                    $modifierRows = [];

                    foreach ($modifiers as $modifierData) {
                        $optionId = (int) $modifierData['modifier_option_id'];
                        $option = ModifierOption::withTrashed()->find($optionId);

                        if (! $option instanceof ModifierOption || $option->trashed() || ! $option->is_active) {
                            $missingIssues[] = [
                                'variant_id' => $variantId,
                                'modifier_option_id' => $optionId,
                                'reason' => 'modifier_missing',
                            ];
                        } else {
                            $options[] = $option;
                        }

                        $selectedModifiers[] = [
                            'option' => $option,
                            'option_id' => $optionId,
                            'group_id' => $option?->modifier_group_id !== null ? (int) $option->modifier_group_id : null,
                            'option_name' => (string) $modifierData['option_name'],
                            'group_name' => (string) $modifierData['group_name'],
                            'price_delta' => $this->money((string) $modifierData['price_delta']),
                        ];
                        $modifierRows[] = [
                            'modifier_option_id' => $optionId,
                            'group_name_snapshot' => (string) $modifierData['group_name'],
                            'option_name_snapshot' => (string) $modifierData['option_name'],
                            'price_delta_snapshot' => $this->money((string) $modifierData['price_delta']),
                        ];
                    }

                    $variantAvailable = $variant instanceof ProductVariant
                        && $product !== null
                        && ! $variant->trashed()
                        && ! $product->trashed()
                        && $variant->is_active
                        && $product->is_active;

                    if (! $variantAvailable) {
                        $missingIssues[] = [
                            'variant_id' => $variantId,
                            'reason' => $variant === null || $product === null ? 'variant_missing' : 'variant_unavailable',
                        ];
                    } else {
                        $outletRow = OutletProductVariant::query()
                            ->where('outlet_id', $lockedOutlet->id)
                            ->where('product_variant_id', $variantId)
                            ->first();
                        $channelRow = OutletVariantChannelPrice::query()
                            ->where('outlet_id', $lockedOutlet->id)
                            ->where('product_variant_id', $variantId)
                            ->where('sales_channel_id', $channel->id)
                            ->first();

                        if ($outletRow === null
                            || $channelRow === null
                            || ! $outletRow->is_available
                            || ! $channelRow->is_available_on_channel) {
                            $missingIssues[] = [
                                'variant_id' => $variantId,
                                'reason' => 'channel_item_unavailable',
                            ];
                        } elseif (bccomp($this->money((string) $channelRow->price), $basePrice, BcMath::MONEY_SCALE) !== 0) {
                            $priceIssues[] = [
                                'variant_id' => $variantId,
                                'field' => 'unit_base_price',
                                'snapshot' => $basePrice,
                                'active' => $this->money((string) $channelRow->price),
                            ];
                        }

                        foreach ($modifiers as $modifierData) {
                            $optionId = (int) $modifierData['modifier_option_id'];
                            $option = ModifierOption::withTrashed()->find($optionId);

                            if (! $option instanceof ModifierOption || $option->trashed() || ! $option->is_active) {
                                continue;
                            }

                            $outletOptionRow = OutletModifierOption::query()
                                ->where('outlet_id', $lockedOutlet->id)
                                ->where('modifier_option_id', $optionId)
                                ->first();
                            $channelOptionRow = OutletModifierChannelPrice::query()
                                ->where('outlet_id', $lockedOutlet->id)
                                ->where('modifier_option_id', $optionId)
                                ->where('sales_channel_id', $channel->id)
                                ->first();

                            if ($outletOptionRow === null
                                || $channelOptionRow === null
                                || ! $outletOptionRow->is_available
                                || ! $channelOptionRow->is_available_on_channel) {
                                $missingIssues[] = [
                                    'variant_id' => $variantId,
                                    'modifier_option_id' => $optionId,
                                    'reason' => 'modifier_unavailable',
                                ];
                            } elseif (bccomp($this->money((string) $channelOptionRow->price_delta), $this->money((string) $modifierData['price_delta']), BcMath::MONEY_SCALE) !== 0) {
                                $priceIssues[] = [
                                    'variant_id' => $variantId,
                                    'field' => 'modifier_price_delta',
                                    'modifier_option_id' => $optionId,
                                    'snapshot' => $this->money((string) $modifierData['price_delta']),
                                    'active' => $this->money((string) $channelOptionRow->price_delta),
                                ];
                            }
                        }
                    }

                    $cost = ['recipe' => null, 'hpp' => null, 'status' => OrderPricingResult::HPP_MISSING_RECIPE];

                    if ($variant instanceof ProductVariant && $product !== null) {
                        $cost = $this->lineCosts->resolve(
                            $variant,
                            $options,
                            (string) $product->stock_mode,
                            $unitPrice,
                            $targetFoodCost !== null ? (string) $targetFoodCost : null,
                        );
                    }

                    $prepared[] = [
                        'variant' => $variant,
                        'product' => $product,
                        'variant_id' => $variantId,
                        'product_id' => $product?->id,
                        'quantity' => $quantity,
                        'unit_base_price' => $basePrice,
                        'unit_modifiers_total' => $modifiersTotal,
                        'unit_price' => $unitPrice,
                        'is_taxable' => (bool) $itemData['is_taxable'],
                        'is_service_chargeable' => (bool) $itemData['is_service_chargeable'],
                        'resolved_recipe' => $cost['recipe'],
                        'unit_hpp' => $cost['hpp'],
                        'hpp_status' => $cost['status'],
                        'selected_modifiers' => $selectedModifiers,
                        'modifier_rows' => $modifierRows,
                        'snapshot' => [
                            'product_name_snapshot' => (string) $itemData['product_name'],
                            'variant_name_snapshot' => (string) $itemData['variant_name'],
                            'sku_snapshot' => (string) $itemData['sku'],
                        ],
                    ];

                    $pricingLines[] = [
                        'unit_price' => $unitPrice,
                        'quantity' => $quantity,
                        'is_taxable' => (bool) $itemData['is_taxable'],
                        'is_service_chargeable' => (bool) $itemData['is_service_chargeable'],
                        'unit_hpp' => $cost['hpp'],
                        'hpp_status' => $cost['status'],
                    ];
                }

                $pricing = $this->orderPricing->price($pricingLines, $snapshotConfig);

                $this->assertMoneyMatches('subtotal_amount', (string) $validated['subtotal_amount'], $pricing->subtotalAmount);
                $this->assertMoneyMatches('service_charge_amount', (string) $validated['service_charge_amount'], $pricing->serviceChargeAmount);
                $this->assertMoneyMatches('item_tax_amount', (string) $validated['item_tax_amount'], $pricing->itemTaxAmount);
                $this->assertMoneyMatches('service_charge_tax_amount', (string) $validated['service_charge_tax_amount'], $pricing->serviceChargeTaxAmount);
                $this->assertMoneyMatches('tax_amount', (string) $validated['tax_amount'], $pricing->taxAmount);
                $this->assertMoneyMatches('grand_total', (string) $validated['grand_total'], $pricing->grandTotal);

                $paymentLineData = [];
                $paymentPayloads = array_values((array) $validated['payments']);

                foreach ($paymentPayloads as $paymentPayload) {
                    $paymentLineData[] = new PaymentLineData(
                        paymentMethod: (string) $paymentPayload['payment_method'],
                        amount: $this->money((string) $paymentPayload['amount']),
                        cashReceived: isset($paymentPayload['cash_received'])
                            ? $this->money((string) $paymentPayload['cash_received'])
                            : null,
                        externalReference: null,
                        referenceNumber: isset($paymentPayload['reference_number'])
                            ? trim((string) $paymentPayload['reference_number'])
                            : null,
                        issuerLabel: isset($paymentPayload['issuer_label'])
                            ? trim((string) $paymentPayload['issuer_label'])
                            : null,
                        cardLast4: isset($paymentPayload['card_last4'])
                            ? trim((string) $paymentPayload['card_last4'])
                            : null,
                    );
                }

                $baseSettings = $this->paymentSettings->forOutlet((int) $lockedOutlet->id);
                $effectiveSettings = clone $baseSettings;
                $effectiveSettings->cash_rounding_mode = $roundingMode;
                $effectiveSettings->enabled_payment_methods = OfflineCatalogService::OFFLINE_PAYMENT_METHODS;

                $processed = $this->paymentProcessor->process(new PaymentContext(
                    channelType: SalesChannel::TYPE_DIRECT,
                    grandTotal: $pricing->grandTotal,
                    expectedRoundingMode: $roundingMode,
                    settings: $effectiveSettings,
                    lines: $paymentLineData,
                ));

                $this->assertMoneyMatches('rounding_amount', (string) $validated['rounding_amount'], $processed->roundingAmount);

                $deviceOccurredAt = Carbon::parse((string) $validated['device_occurred_at']);
                $occurredAt = Carbon::parse((string) $validated['occurred_at']);
                $serverNow = now();
                $correctedOccurredAt = $occurredAt;

                if ($occurredAt->greaterThan($serverNow->copy()->addMinutes(self::CLOCK_SKEW_TOLERANCE_MINUTES))) {
                    $correctedOccurredAt = $serverNow->copy();
                    $issues[] = [
                        'issue_type' => OfflineSyncIssue::TYPE_CLOCK_SKEW_DETECTED,
                        'details' => [
                            'device_occurred_at' => $deviceOccurredAt->toIso8601String(),
                            'received_occurred_at' => $occurredAt->toIso8601String(),
                            'clamped_to' => $correctedOccurredAt->toIso8601String(),
                        ],
                    ];
                }

                if ($shift->status === CashierShift::STATUS_CLOSED) {
                    $issues[] = [
                        'issue_type' => OfflineSyncIssue::TYPE_LATE_AFTER_SHIFT_CLOSE,
                        'details' => [
                            'cashier_shift_id' => (int) $shift->id,
                            'shift_status' => $shift->status,
                            'ended_at' => $shift->ended_at?->toIso8601String(),
                        ],
                    ];
                }

                if (! $lockedOutlet->is_active) {
                    $issues[] = [
                        'issue_type' => OfflineSyncIssue::TYPE_INACTIVE_OUTLET_OVERRIDE,
                        'details' => [
                            'outlet_id' => (int) $lockedOutlet->id,
                            'override_reason' => $overrideReason,
                        ],
                    ];
                }

                if (! $device->is_active) {
                    $issues[] = [
                        'issue_type' => OfflineSyncIssue::TYPE_DEACTIVATED_DEVICE_OVERRIDE,
                        'details' => [
                            'pos_device_id' => (int) $device->id,
                            'device_code' => $device->device_code,
                            'override_reason' => $overrideReason,
                        ],
                    ];
                }

                if ($priceIssues !== []) {
                    $issues[] = [
                        'issue_type' => OfflineSyncIssue::TYPE_PRICE_MISMATCH,
                        'details' => [
                            'catalog_version_snapshot' => (string) $validated['catalog_version'],
                            'items' => $priceIssues,
                        ],
                    ];
                }

                if ($missingIssues !== []) {
                    $issues[] = [
                        'issue_type' => OfflineSyncIssue::TYPE_CATALOG_ITEM_MISSING,
                        'details' => [
                            'catalog_version_snapshot' => (string) $validated['catalog_version'],
                            'items' => $missingIssues,
                        ],
                    ];
                }

                $suppressKds = $serverNow->greaterThan(
                    $correctedOccurredAt->copy()->addMinutes(self::KDS_SUPPRESSION_MINUTES),
                );

                if ($suppressKds) {
                    $issues[] = [
                        'issue_type' => OfflineSyncIssue::TYPE_KDS_SUPPRESSED,
                        'details' => [
                            'occurred_at' => $correctedOccurredAt->toIso8601String(),
                            'delay_seconds' => max(0, $serverNow->diffInSeconds($correctedOccurredAt)),
                        ],
                    ];
                }

                $stockTotals = $this->stockTotalsFromPrepared($prepared);
                $hasStock = $stockTotals !== [];

                $order = Order::query()->create([
                    'outlet_id' => $lockedOutlet->id,
                    'cashier_shift_id' => $shift->id,
                    'cashier_user_id' => $shift->user_id,
                    'sales_channel_id' => $channel->id,
                    'order_number' => $this->orderNumbers->next($lockedOutlet),
                    'status' => Order::STATUS_COMPLETED,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'client_order_uuid' => $uuid,
                    'pos_device_id' => $device->id,
                    'offline_ref_number' => (string) $validated['offline_ref_number'],
                    'is_offline_order' => true,
                    'device_occurred_at' => $deviceOccurredAt,
                    'offline_occurred_at' => $correctedOccurredAt,
                    'synced_at' => now(),
                    'catalog_version_snapshot' => (string) $validated['catalog_version'],
                    'inventory_deduction_status' => $hasStock ? 'deferred' : 'not_required',
                    'sync_review_status' => 'none',
                    'is_grace_period_order' => false,
                    'has_stock_warning' => in_array($pricing->hppStatus, [
                        OrderPricingResult::HPP_INCOMPLETE,
                        OrderPricingResult::HPP_MISSING_RECIPE,
                    ], true),
                    'channel_code_snapshot' => $channel->code,
                    'channel_name_snapshot' => $channel->name,
                    'channel_type_snapshot' => $channel->channel_type,
                    'commission_percent_snapshot' => BcMath::round((string) $channelConfig->commission_percent, BcMath::MONEY_SCALE),
                    'tax_rate_percent_snapshot' => BcMath::round((string) $taxConfig['tax_rate_percent'], BcMath::MONEY_SCALE),
                    'service_charge_rate_percent_snapshot' => BcMath::round((string) $taxConfig['service_charge_rate_percent'], BcMath::MONEY_SCALE),
                    'tax_inclusive_snapshot' => (bool) $taxConfig['tax_inclusive'],
                    'service_charge_taxable_snapshot' => (bool) $taxConfig['service_charge_taxable'],
                    'subtotal_amount' => $pricing->subtotalAmount,
                    'service_charge_amount' => $pricing->serviceChargeAmount,
                    'item_tax_amount' => $pricing->itemTaxAmount,
                    'service_charge_tax_amount' => $pricing->serviceChargeTaxAmount,
                    'tax_amount' => $pricing->taxAmount,
                    'rounding_amount' => $processed->roundingAmount,
                    'grand_total' => $pricing->grandTotal,
                    'commission_amount' => $pricing->commissionAmount,
                    'net_proceeds' => $pricing->netProceeds,
                    'merchant_payout_estimate' => $pricing->merchantPayoutEstimate,
                    'total_hpp_snapshot' => $pricing->totalHpp,
                    'hpp_status' => $pricing->hppStatus,
                    'settled_after_shift_close' => $shift->status === CashierShift::STATUS_CLOSED,
                    'customer_note' => isset($validated['customer_note'])
                        ? trim((string) $validated['customer_note'])
                        : null,
                    'version' => 0,
                    'completed_at' => $correctedOccurredAt,
                ]);

                foreach ($prepared as $index => $preparedItem) {
                    $orderItem = OrderItem::query()->create([
                        'order_id' => $order->id,
                        'product_id' => $preparedItem['product_id'],
                        'product_variant_id' => $preparedItem['variant_id'],
                        'is_equal_split_synthetic' => false,
                        'product_name_snapshot' => $preparedItem['snapshot']['product_name_snapshot'],
                        'variant_name_snapshot' => $preparedItem['snapshot']['variant_name_snapshot'],
                        'sku_snapshot' => $preparedItem['snapshot']['sku_snapshot'],
                        'is_taxable_snapshot' => $preparedItem['is_taxable'],
                        'is_service_chargeable_snapshot' => $preparedItem['is_service_chargeable'],
                        'unit_base_price' => $preparedItem['unit_base_price'],
                        'unit_modifiers_total' => $preparedItem['unit_modifiers_total'],
                        'unit_price' => $preparedItem['unit_price'],
                        'quantity' => $preparedItem['quantity'],
                        'line_subtotal' => $pricing->lines[$index]->lineSubtotal,
                        'unit_hpp_snapshot' => $preparedItem['unit_hpp'],
                        'line_hpp_snapshot' => $pricing->lines[$index]->lineHpp,
                        'hpp_status' => $preparedItem['hpp_status'],
                        'notes' => null,
                    ]);

                    foreach ($preparedItem['selected_modifiers'] as $modifier) {
                        if ($modifier['option'] instanceof ModifierOption && $modifier['group_id'] !== null) {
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
                }

                foreach ($processed->lines as $paymentLine) {
                    OrderPayment::query()->create([
                        'order_id' => $order->id,
                        'payment_method' => $paymentLine->paymentMethod,
                        'provider' => $paymentLine->provider,
                        'payment_status' => $paymentLine->paymentStatus,
                        'amount' => $paymentLine->amount,
                        'cash_received' => $paymentLine->cashReceived,
                        'change_amount' => $paymentLine->changeAmount,
                        'external_reference' => $paymentLine->externalReference,
                        'reference_number' => $paymentLine->referenceNumber,
                        'issuer_label' => $paymentLine->issuerLabel,
                        'card_last4' => $paymentLine->cardLast4,
                        'recorded_by_user_id' => $actor->id,
                        'paid_at' => $correctedOccurredAt,
                    ]);
                }

                $stockPosted = false;
                $deferredIssueType = null;

                if ($hasStock) {
                    $movementActor = $cashier ?? $actor;

                    try {
                        $this->assertStockBalancesCanBeDeducted($stockTotals, $lockedOutlet);

                        DB::transaction(function () use ($stockTotals, $order, $lockedOutlet, $movementActor): void {
                            foreach ($stockTotals as $rawMaterialId => $qty) {
                                $this->inventory->processStockMovement(
                                    new StockMovementData(
                                        rawMaterialId: (int) $rawMaterialId,
                                        movementType: 'SALE_OUT',
                                        quantity: null,
                                        reason: "Order sale {$order->order_number}",
                                        referenceId: OrderStockReference::forOrder((int) $order->id),
                                        inputQty: $qty,
                                    ),
                                    $movementActor,
                                    OrderStockReference::saleIdempotencyKey((int) $order->id, (int) $rawMaterialId),
                                    $lockedOutlet,
                                );
                            }
                        });

                        $order->update(['inventory_deduction_status' => 'posted']);
                        $stockPosted = true;
                    } catch (InventoryBaselineConflictException $exception) {
                        $deferredIssueType = OfflineSyncIssue::TYPE_BASELINE_BLOCKED_DEFERRED;
                        $issues[] = [
                            'issue_type' => OfflineSyncIssue::TYPE_BASELINE_BLOCKED_DEFERRED,
                            'details' => [
                                'error_code' => $exception->errorCode,
                                'detail' => $exception->detail,
                                'raw_material_ids' => array_map('intval', array_keys($stockTotals)),
                            ],
                        ];
                    } catch (InsufficientStockException $exception) {
                        $deferredIssueType = OfflineSyncIssue::TYPE_STOCK_SHORTAGE_DEFERRED;
                        $issues[] = [
                            'issue_type' => OfflineSyncIssue::TYPE_STOCK_SHORTAGE_DEFERRED,
                            'details' => [
                                'message' => $exception->getMessage(),
                                'raw_material_ids' => array_map('intval', array_keys($stockTotals)),
                            ],
                        ];
                    }
                }

                $createdIssues = [];
                $hasNeedsReview = false;

                foreach ($issues as $issueDescriptor) {
                    $issueType = (string) $issueDescriptor['issue_type'];
                    $severity = OfflineSyncIssue::severityForType($issueType);
                    $hasNeedsReview = $hasNeedsReview || $severity === OfflineSyncIssue::SEVERITY_NEEDS_REVIEW;

                    $createdIssues[] = OfflineSyncIssue::query()->create([
                        'outlet_id' => $lockedOutlet->id,
                        'order_id' => $order->id,
                        'pos_device_id' => $device->id,
                        'severity' => $severity,
                        'issue_type' => $issueType,
                        'status' => OfflineSyncIssue::STATUS_OPEN,
                        'details' => $issueDescriptor['details'],
                    ]);
                }

                if ($hasNeedsReview) {
                    $order->update(['sync_review_status' => 'needs_review']);
                }

                if (! $suppressKds) {
                    $this->kds->createTicketsForDirectOrder($order, $actor);
                }

                $deferredIssue = $createdIssues === []
                    ? null
                    : collect($createdIssues)->first(
                        static fn (OfflineSyncIssue $issue): bool => in_array($issue->issue_type, OfflineSyncIssue::DEFERRED_TYPES, true),
                    );

                $this->recordEvent(
                    (int) $lockedOutlet->id,
                    (int) $order->id,
                    null,
                    OfflineSyncEvent::EVENT_ORDER_SYNCED,
                    $actor,
                    [
                        'client_order_uuid' => $uuid,
                        'offline_ref_number' => $order->offline_ref_number,
                        'order_number' => $order->order_number,
                        'device_uuid' => $device->device_uuid,
                        'inventory_deduction_status' => $order->inventory_deduction_status,
                        'sync_review_status' => $order->sync_review_status,
                        'issue_types' => array_map(static fn (OfflineSyncIssue $issue): string => $issue->issue_type, $createdIssues),
                    ],
                );

                if ($adminOverride) {
                    $this->recordEvent(
                        (int) $lockedOutlet->id,
                        (int) $order->id,
                        null,
                        OfflineSyncEvent::EVENT_ADMIN_OVERRIDE_SYNCED,
                        $actor,
                        [
                            'override_reason' => $overrideReason,
                            'outlet_inactive' => ! $lockedOutlet->is_active,
                            'device_inactive' => ! $device->is_active,
                            'cashier_inactive' => $cashierInactive,
                        ],
                    );
                }

                if ($hasStock) {
                    if ($stockPosted) {
                        $this->recordEvent(
                            (int) $lockedOutlet->id,
                            (int) $order->id,
                            null,
                            OfflineSyncEvent::EVENT_STOCK_DEDUCTION_POSTED,
                            $actor,
                            ['raw_material_ids' => array_map('intval', array_keys($stockTotals))],
                        );
                    } elseif ($deferredIssueType !== null) {
                        $this->recordEvent(
                            (int) $lockedOutlet->id,
                            (int) $order->id,
                            $deferredIssue?->id,
                            OfflineSyncEvent::EVENT_STOCK_DEDUCTION_DEFERRED,
                            $actor,
                            [
                                'issue_type' => $deferredIssueType,
                                'raw_material_ids' => array_map('intval', array_keys($stockTotals)),
                            ],
                        );
                    }
                }

                $freshOrder = $order->fresh();

                return [
                    'client_order_uuid' => $uuid,
                    'status' => $hasNeedsReview ? 'synced_with_review' : 'synced',
                    'order_id' => (int) $freshOrder->id,
                    'order_number' => (string) $freshOrder->order_number,
                    'offline_ref_number' => (string) $freshOrder->offline_ref_number,
                    'inventory_deduction_status' => (string) $freshOrder->inventory_deduction_status,
                    'sync_review_status' => (string) $freshOrder->sync_review_status,
                    'issues' => array_map(static fn (OfflineSyncIssue $issue): array => self::issuePayload($issue), $createdIssues),
                ];
            });
        } catch (ValidationException $exception) {
            return $this->rejectedResult($uuid, $exception->errors());
        } catch (PaymentValidationException $exception) {
            return $this->rejectedResult($uuid, ['payments' => [$exception->getMessage()]], $exception->code());
        } catch (IdempotencyConflictException $exception) {
            return $this->rejectedResult($uuid, ['client_order_uuid' => [$exception->getMessage()]], IdempotencyConflictException::CODE);
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if ($sqlState === '23505') {
                if ($this->isOrderIdempotencyConflict($exception)) {
                    return $this->conflictResult($uuid);
                }

                return $this->rejectedResult(
                    $uuid,
                    ['offline_ref_number' => ['The offline reference number has already been used for another order at this outlet.']],
                    'duplicate_offline_ref',
                );
            }

            throw $exception;
        }
    }

    /**
     * Financial fields that must agree before an online timeout fallback may
     * reuse the original order. Timestamps are intentionally excluded: the
     * online and offline payloads format them at different moments.
     *
     * @param  array<string, mixed>  $validated
     */
    private function onlineReplayMatches(
        Order $existing,
        CashierShift $shift,
        User $actor,
        array $validated,
    ): bool {
        if ((int) $existing->cashier_shift_id !== (int) $shift->id) {
            return false;
        }

        if ($actor->roleValue() === 'cashier'
            && (string) $existing->cashier_user_id !== (string) $actor->id) {
            return false;
        }

        if (bccomp(
            $this->money((string) $existing->grand_total),
            $this->money((string) $validated['grand_total']),
            BcMath::MONEY_SCALE,
        ) !== 0) {
            return false;
        }

        $existingItems = [];

        /** @var OrderItem $item */
        foreach (OrderItem::query()->where('order_id', $existing->id)->get(['product_variant_id', 'quantity']) as $item) {
            $existingItems[] = [(int) $item->product_variant_id, (int) $item->quantity];
        }

        $payloadItems = [];

        foreach ((array) $validated['items'] as $item) {
            $payloadItems[] = [(int) $item['variant_id'], (int) $item['quantity']];
        }

        sort($existingItems);
        sort($payloadItems);

        if ($existingItems !== $payloadItems) {
            return false;
        }

        $existingMethods = [];

        foreach (OrderPayment::query()->where('order_id', $existing->id)->pluck('payment_method') as $method) {
            $existingMethods[] = strtolower(trim((string) $method));
        }

        $payloadMethods = [];

        foreach ((array) $validated['payments'] as $payment) {
            $payloadMethods[] = strtolower(trim((string) $payment['payment_method']));
        }

        sort($existingMethods);
        sort($payloadMethods);

        return $existingMethods === $payloadMethods;
    }

    /**
     * Generic conflict without any existing order metadata.
     *
     * @return array{client_order_uuid: string, status: string, error_code: string, message: string}
     */
    private function conflictResult(string $uuid): array
    {
        return [
            'client_order_uuid' => $uuid,
            'status' => 'idempotency_conflict',
            'error_code' => IdempotencyConflictException::CODE,
            'message' => 'The client order UUID was already used by an incompatible order.',
        ];
    }

    private function isOrderIdempotencyConflict(QueryException $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'orders_idempotency_key_unique')
            || str_contains($message, 'orders_client_order_uuid_unique');
    }

    /**
     * @return array<string, mixed>
     */
    private function resultFromExistingOrder(
        Order $order,
        array $issues,
        string $uuid,
        int $outletId,
    ): array {
        if ((int) $order->outlet_id !== $outletId) {
            return $this->conflictResult($uuid);
        }

        return [
            'client_order_uuid' => (string) ($order->client_order_uuid ?? $uuid),
            'status' => 'already_synced',
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'offline_ref_number' => (string) $order->offline_ref_number,
            'inventory_deduction_status' => (string) $order->inventory_deduction_status,
            'sync_review_status' => (string) $order->sync_review_status,
            'issues' => array_map(
                static fn (OfflineSyncIssue $issue): array => self::issuePayload($issue),
                $issues,
            ),
        ];
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @return array<string, mixed>
     */
    private function rejectedResult(?string $uuid, array $errors, ?string $code = null): array
    {
        return array_filter([
            'client_order_uuid' => $uuid,
            'status' => 'rejected_validation',
            'code' => $code,
            'message' => 'Offline order validation failed.',
            'errors' => $errors,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private static function issuePayload(OfflineSyncIssue $issue): array
    {
        return [
            'id' => (int) $issue->id,
            'issue_type' => (string) $issue->issue_type,
            'severity' => (string) $issue->severity,
            'status' => (string) $issue->status,
            'details' => $issue->details ?? [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $prepared
     * @return array<int, string>
     */
    private function stockTotalsFromPrepared(array $prepared): array
    {
        $totals = [];

        foreach ($prepared as $preparedItem) {
            $resolved = $preparedItem['resolved_recipe'];

            if ($resolved === null || $resolved->stockMode === 'none') {
                continue;
            }

            $quantity = (string) $preparedItem['quantity'];

            foreach ($resolved->components as $component) {
                $lineQty = bcmul($component->grossQtyBase, $quantity, BcMath::SCALE);
                $totals[$component->rawMaterialId] = bcadd(
                    $totals[$component->rawMaterialId] ?? '0',
                    $lineQty,
                    BcMath::SCALE,
                );
            }
        }

        ksort($totals, SORT_NUMERIC);
        $normalized = [];

        foreach ($totals as $rawMaterialId => $qty) {
            $rounded = BcMath::round((string) $qty, BcMath::STORAGE_SCALE);

            if (! BcMath::isZero($rounded)) {
                $normalized[(int) $rawMaterialId] = $rounded;
            }
        }

        return $normalized;
    }

    /**
     * SALE_OUT must not silently consume legacy unvalued stock. Locks follow
     * the PRD order: raw_materials (id ASC, withTrashed) then
     * outlet_ingredients (outlet_id ASC, raw_material_id ASC).
     *
     * @param  array<int, string>  $totals
     */
    private function assertStockBalancesCanBeDeducted(array $totals, Outlet $outlet): void
    {
        if ($totals === []) {
            return;
        }

        $materialIds = array_map('intval', array_keys($totals));
        sort($materialIds, SORT_NUMERIC);

        $materials = RawMaterial::withTrashed()
            ->whereIn('id', $materialIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $balances = OutletIngredient::query()
            ->where('outlet_id', $outlet->id)
            ->whereIn('raw_material_id', $materialIds)
            ->orderBy('raw_material_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('raw_material_id');

        foreach ($materialIds as $rawMaterialId) {
            /** @var OutletIngredient|null $balance */
            $balance = $balances->get($rawMaterialId);

            if ($balance === null) {
                continue;
            }

            $stock = BcMath::round((string) $balance->stock_qty);
            $wac = BcMath::round((string) $balance->wac_unit_cost);

            if (bccomp($stock, '0', BcMath::STORAGE_SCALE) > 0
                && ((bool) $balance->needs_cost_baseline || bccomp($wac, '0', BcMath::STORAGE_SCALE) <= 0)) {
                /** @var RawMaterial|null $material */
                $material = $materials->get($rawMaterialId);

                throw InventoryBaselineConflictException::targetNeedsCostBaseline([
                    'outlet_id' => (int) $outlet->id,
                    'raw_material_id' => $rawMaterialId,
                    'sku' => $material instanceof RawMaterial ? (string) $material->sku : '',
                    'stock_qty' => $stock,
                ]);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function stockTotalsForOrder(Order $order): array
    {
        $items = OrderItem::query()
            ->where('order_id', $order->id)
            ->with('modifiers')
            ->orderBy('id')
            ->get();

        $prepared = [];

        foreach ($items as $item) {
            if ($item->product_variant_id === null) {
                continue;
            }

            $variant = ProductVariant::withTrashed()
                ->with(['product' => fn ($query) => $query->withTrashed()])
                ->find((int) $item->product_variant_id);

            if (! $variant instanceof ProductVariant || $variant->product === null) {
                continue;
            }

            $options = $item->modifiers
                ->pluck('modifier_option_id')
                ->unique()
                ->map(static fn ($id) => ModifierOption::withTrashed()->find((int) $id))
                ->filter()
                ->values()
                ->all();

            $resolved = $this->lineCosts->resolveRecipe(
                $variant,
                $options,
                (string) $variant->product->stock_mode,
            );

            $prepared[] = [
                'quantity' => (int) $item->quantity,
                'resolved_recipe' => $resolved,
            ];
        }

        return $this->stockTotalsFromPrepared($prepared);
    }

    private function assertMoneyMatches(string $field, string $clientValue, string $serverValue): void
    {
        if (preg_match(self::SNAPSHOT_MONEY_PATTERN, trim($clientValue)) !== 1
            || bccomp($this->money($clientValue), $this->money($serverValue), BcMath::MONEY_SCALE) !== 0) {
            throw ValidationException::withMessages([
                $field => ["The snapshot {$field} does not match the server-computed total."],
            ]);
        }
    }

    private function assertRate(string $value, string $field): void
    {
        if (preg_match(self::MONEY_PATTERN, trim($value)) !== 1 || bccomp($value, '100', BcMath::SCALE) > 0) {
            throw ValidationException::withMessages([
                $field => ['The rate must be a percentage between 0 and 100 with at most two decimals.'],
            ]);
        }
    }

    private function money(string $value): string
    {
        return BcMath::round(trim($value), BcMath::MONEY_SCALE);
    }

    private function recordEvent(
        int $outletId,
        ?int $orderId,
        ?int $issueId,
        string $eventType,
        User $actor,
        array $payload,
    ): void {
        OfflineSyncEvent::query()->create([
            'outlet_id' => $outletId,
            'order_id' => $orderId,
            'issue_id' => $issueId,
            'event_type' => $eventType,
            'actor_id' => $actor->id,
            'payload' => $payload,
            'created_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function orderRules(): array
    {
        return [
            'client_order_uuid' => ['required', 'uuid'],
            'offline_ref_number' => ['required', 'string', 'max:50'],
            'cashier_shift_id' => ['required', 'integer', 'min:1'],
            'cashier_user_id' => ['nullable', 'uuid'],
            'channel_id' => ['required', 'integer', 'min:1'],
            'tax_config' => ['required', 'array'],
            'tax_config.tax_rate_percent' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'tax_config.service_charge_rate_percent' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'tax_config.tax_inclusive' => ['required', 'boolean'],
            'tax_config.service_charge_taxable' => ['required', 'boolean'],
            'rounding_mode' => ['required', 'string', 'in:none,nearest_100,nearest_500,down_100,down_500'],
            'subtotal_amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'service_charge_amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'item_tax_amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'service_charge_tax_amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'tax_amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'rounding_amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'grand_total' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'device_occurred_at' => ['required', 'date'],
            'occurred_at' => ['required', 'date'],
            'catalog_version' => ['required', 'string', 'max:64'],
            'customer_note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['required', 'array'],
            'items.*.variant_id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY],
            'items.*.product_name' => ['required', 'string', 'max:100'],
            'items.*.variant_name' => ['required', 'string', 'max:100'],
            'items.*.sku' => ['required', 'string', 'max:50'],
            'items.*.unit_base_price' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'items.*.unit_modifiers_total' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'items.*.unit_price' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'items.*.line_subtotal' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'items.*.is_taxable' => ['required', 'boolean'],
            'items.*.is_service_chargeable' => ['required', 'boolean'],
            'items.*.selected_option_ids' => ['nullable', 'array'],
            'items.*.selected_option_ids.*' => ['integer', 'min:1'],
            'items.*.modifiers' => ['nullable', 'array'],
            'items.*.modifiers.*.modifier_option_id' => ['required', 'integer', 'min:1'],
            'items.*.modifiers.*.group_name' => ['required', 'string', 'max:100'],
            'items.*.modifiers.*.option_name' => ['required', 'string', 'max:100'],
            'items.*.modifiers.*.price_delta' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'items.*.notes' => ['nullable', 'string', 'max:200'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.payment_method' => ['required', 'string', 'in:cash,edc_debit,edc_credit'],
            'payments.*.amount' => ['required', 'string', 'regex:'.self::MONEY_PATTERN],
            'payments.*.cash_received' => ['nullable', 'string', 'regex:'.self::MONEY_PATTERN],
            'payments.*.reference_number' => ['nullable', 'string', 'max:64'],
            'payments.*.issuer_label' => ['nullable', 'string', 'max:32'],
            'payments.*.card_last4' => ['nullable', 'string', 'regex:/^[0-9]{4}$/'],
            'payments.*.external_reference' => ['prohibited'],
            'payments.*.provider' => ['prohibited'],
            'payments.*.external_payment_id' => ['prohibited'],
        ];
    }
}
