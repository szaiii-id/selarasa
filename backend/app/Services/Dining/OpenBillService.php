<?php

declare(strict_types=1);

namespace App\Services\Dining;

use App\DTOs\Order\OrderPricingResult;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\OrderCatalogChangedException;
use App\Exceptions\PaymentIntentConflictException;
use App\Exceptions\ShiftNotOpenException;
use App\Exceptions\ShiftVersionConflictException;
use App\Models\CashierShift;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\OpenBillItemModifier;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletDiningSetting;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentIntent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\User;
use App\Services\Kds\KdsTicketService;
use App\Services\Order\OrderPricingService;
use App\Services\Payment\PaymentIntentBlockerService;
use App\Services\Shift\ShiftOvertimeGuard;
use App\Services\Shift\SupervisorPinVerifier;
use App\Support\BcMath;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Open Bill lifecycle (PRD-SR-OBL-001): open, draft lines, fire rounds with
 * material reservations, void/cancel with supervisor PIN, move, merge,
 * proforma and quote.
 *
 * Lock order: cashier_shifts -> dining_tables (id ASC) ->
 * open_bill_groups (id ASC) -> open_bills (id ASC) -> catalog ->
 * raw_materials -> outlet_ingredients.
 */
final class OpenBillService
{
    public function __construct(
        private readonly DiningReservationService $reservations,
        private readonly ShiftOvertimeGuard $overtime,
        private readonly SupervisorPinVerifier $supervisorPins,
        private readonly OrderPricingService $orderPricing,
        private readonly OpenBillGroupService $groups,
        private readonly PaymentIntentBlockerService $paymentIntents,
        private readonly EqualSplitAllocationService $equalSplit,
        private readonly KdsTicketService $kds,
    ) {}

    /**
     * POS table grid with dynamic status from open bills.
     *
     * @return list<array<string, mixed>>
     */
    public function areasWithTables(int $outletId): array
    {
        $areas = DiningArea::query()
            ->where('outlet_id', $outletId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $tables = DiningTable::query()
            ->where('outlet_id', $outletId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $bills = OpenBill::query()
            ->where('outlet_id', $outletId)
            ->where('status', OpenBill::STATUS_OPEN)
            ->orderBy('id')
            ->get();

        $subtotals = $bills->isEmpty()
            ? collect()
            : OpenBillItem::query()
                ->whereIn('open_bill_id', $bills->pluck('id'))
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->groupBy('open_bill_id')
                ->selectRaw('open_bill_id, COALESCE(SUM(line_subtotal_snapshot), 0) as total')
                ->pluck('total', 'open_bill_id');

        $billsByTable = $bills->groupBy('dining_table_id');

        return $areas->map(fn (DiningArea $area): array => [
            'id' => $area->id,
            'name' => $area->name,
            'tables' => $tables
                ->where('dining_area_id', $area->id)
                ->values()
                ->map(function (DiningTable $table) use ($billsByTable, $subtotals): array {
                    $tableBills = $billsByTable->get($table->id, collect())->values();

                    if ($tableBills->isEmpty()) {
                        return [
                            'id' => $table->id,
                            'code' => $table->code,
                            'name' => $table->name,
                            'capacity' => $table->capacity,
                            'status' => 'available',
                            'active_bill_id' => null,
                            'guest_label' => null,
                            'running_subtotal' => '0.00',
                            'opened_at' => null,
                            'active_bills_count' => 0,
                            'has_split_bills' => false,
                            'active_bills' => [],
                        ];
                    }

                    $primary = $tableBills->first();
                    $runningSubtotal = '0';
                    $printed = false;
                    $activeBills = [];

                    foreach ($tableBills as $bill) {
                        $subtotal = $bill->equal_split_parent_bill_id !== null
                            ? BcMath::round((string) $bill->equal_split_allocated_subtotal, BcMath::MONEY_SCALE)
                            : BcMath::round(
                                (string) ($subtotals[$bill->id] ?? '0'),
                                BcMath::MONEY_SCALE,
                            );
                        $runningSubtotal = bcadd($runningSubtotal, $subtotal, BcMath::SCALE);
                        $printed = $printed || $bill->bill_printed_at !== null;
                        $activeBills[] = [
                            'id' => (int) $bill->id,
                            'bill_number' => (string) $bill->bill_number,
                            'status' => (string) $bill->status,
                            'bill_printed_at' => $bill->bill_printed_at?->toIso8601String(),
                            'running_subtotal' => $subtotal,
                            'equal_split_index' => $bill->equal_split_index !== null ? (int) $bill->equal_split_index : null,
                            'equal_split_count' => $bill->equal_split_count !== null ? (int) $bill->equal_split_count : null,
                            'is_equal_split_share' => $bill->equal_split_parent_bill_id !== null,
                        ];
                    }

                    return [
                        'id' => $table->id,
                        'code' => $table->code,
                        'name' => $table->name,
                        'capacity' => $table->capacity,
                        'status' => $printed ? 'bill_printed' : 'occupied',
                        'active_bill_id' => (int) $primary->id,
                        'guest_label' => $primary->guest_label,
                        'running_subtotal' => BcMath::round($runningSubtotal, BcMath::MONEY_SCALE),
                        'opened_at' => $primary->opened_at?->toIso8601String(),
                        'active_bills_count' => count($tableBills),
                        'has_split_bills' => count($tableBills) > 1,
                        'active_bills' => $activeBills,
                    ];
                })
                ->all(),
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateOpen(int $outletId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $paginator = OpenBill::query()
            ->with(['diningTable:id,code,name', 'openedBy:id,name,username'])
            ->withCount('items')
            ->where('outlet_id', $outletId)
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['dining_area_id']) && $filters['dining_area_id'],
                fn ($query) => $query->whereHas(
                    'diningTable',
                    fn ($table) => $table->where('dining_area_id', (int) $filters['dining_area_id']),
                ),
            )
            ->when(
                ! empty($filters['only_printed']),
                fn ($query) => $query->whereNotNull('bill_printed_at'),
            )
            ->when(
                ! empty($filters['date_from']),
                fn ($query) => $query->whereDate('opened_at', '>=', $filters['date_from']),
            )
            ->when(
                ! empty($filters['date_to']),
                fn ($query) => $query->whereDate('opened_at', '<=', $filters['date_to']),
            )
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $this->hydrateSplitContext($paginator->items());

        return $paginator;
    }

    public function find(int $billId, int $outletId): OpenBill
    {
        $bill = OpenBill::query()
            ->with([
                'diningTable:id,code,name,dining_area_id',
                'items' => fn ($query) => $query->orderBy('fired_at')->orderBy('round_no')->orderBy('id'),
                'items.modifiers',
                'items.originBill:id,bill_number',
                'events' => fn ($query) => $query->orderBy('occurred_at')->orderBy('id'),
                'events.actor:id,name,username',
                'events.approvedBy:id,name,username',
            ])
            ->where('outlet_id', $outletId)
            ->find($billId);

        if ($bill === null) {
            throw (new ModelNotFoundException)->setModel(OpenBill::class, [$billId]);
        }

        $this->hydrateSplitContext([$bill]);

        return $bill;
    }

    /**
     * Attach the latest blocking QRIS intent summary to each bill.
     *
     * @param  Collection<int, OpenBill>  $bills
     */
    private function hydratePaymentIntentContext(Collection $bills): void
    {
        $ids = $bills->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();

        if ($ids === []) {
            return;
        }

        $intents = PaymentIntent::query()
            ->whereIn('open_bill_id', $ids)
            ->whereIn('status', [
                PaymentIntent::STATUS_PENDING,
                PaymentIntent::STATUS_CAPTURED,
                PaymentIntent::STATUS_CAPTURED_UNSETTLED,
            ])
            ->orderByDesc('id')
            ->get();

        foreach ($bills as $bill) {
            $active = $intents
                ->where('open_bill_id', $bill->id)
                ->first(function (PaymentIntent $intent): bool {
                    if ($intent->status !== PaymentIntent::STATUS_CAPTURED_UNSETTLED) {
                        return true;
                    }

                    return $intent->unsettled_resolved_at === null;
                });

            if (! $active instanceof PaymentIntent) {
                $bill->setPaymentIntentContext(null);

                continue;
            }

            $bill->setPaymentIntentContext([
                'uuid' => $active->uuid,
                'status' => $active->status,
                'amount' => $active->amount,
                'captured_amount' => $active->captured_amount,
                'expires_at' => $active->expires_at->toIso8601String(),
                'unsettled_reason' => $active->unsettled_reason,
            ]);
        }
    }

    /**
     * Attach the active sibling summary used by OpenBillResource without
     * per-bill queries. Batches sibling subtotals by open bill id.
     *
     * @param  iterable<OpenBill>  $bills
     */
    public function hydrateSplitContext(iterable $bills): void
    {
        $collection = collect($bills)->values();

        if ($collection->isEmpty()) {
            return;
        }

        $this->hydratePaymentIntentContext($collection);

        $groupIds = $collection
            ->pluck('split_group_id')
            ->filter(fn ($id): bool => $id !== null)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($groupIds === []) {
            return;
        }

        $members = OpenBill::query()
            ->whereIn('split_group_id', $groupIds)
            ->where('status', OpenBill::STATUS_OPEN)
            ->orderBy('id')
            ->get([
                'id', 'split_group_id', 'bill_number', 'status', 'bill_printed_at',
                'equal_split_parent_bill_id', 'equal_split_index', 'equal_split_count',
                'equal_split_allocated_subtotal',
            ]);

        $regularMemberIds = $members->whereNull('equal_split_parent_bill_id')->pluck('id')->all();
        $subtotals = $regularMemberIds === []
            ? collect()
            : OpenBillItem::query()
                ->whereIn('open_bill_id', $regularMemberIds)
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->groupBy('open_bill_id')
                ->selectRaw('open_bill_id, COALESCE(SUM(line_subtotal_snapshot), 0) as total')
                ->pluck('total', 'open_bill_id');

        $membersByGroup = $members->groupBy('split_group_id');
        $groupVersions = OpenBillGroup::query()
            ->whereIn('id', $groupIds)
            ->pluck('version', 'id');

        foreach ($collection as $bill) {
            $siblings = $membersByGroup
                ->get((int) $bill->split_group_id, collect())
                ->reject(fn ($member): bool => (int) $member->id === (int) $bill->id)
                ->map(fn ($member): array => [
                    'id' => (int) $member->id,
                    'bill_number' => (string) $member->bill_number,
                    'status' => (string) $member->status,
                    'bill_printed_at' => $member->bill_printed_at?->toIso8601String(),
                    'equal_split_index' => $member->equal_split_index !== null ? (int) $member->equal_split_index : null,
                    'equal_split_count' => $member->equal_split_count !== null ? (int) $member->equal_split_count : null,
                    'is_equal_split_share' => $member->equal_split_parent_bill_id !== null,
                    'running_subtotal' => BcMath::round(
                        $member->equal_split_parent_bill_id !== null
                            ? (string) $member->equal_split_allocated_subtotal
                            : (string) ($subtotals[$member->id] ?? '0'),
                        BcMath::MONEY_SCALE,
                    ),
                ])
                ->values()
                ->all();

            $bill->setSplitContext([
                'is_split_group' => $siblings !== [],
                'active_siblings_count' => count($siblings),
                'sibling_bills' => $siblings,
                'group_version' => (int) ($groupVersions[(int) $bill->split_group_id] ?? 0),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function open(CashierShift $shift, array $data, User $actor): OpenBill
    {
        return DB::transaction(function () use ($shift, $data, $actor): OpenBill {
            $lockedShift = $this->lockShift($shift);
            $outlet = $lockedShift->outlet;
            $this->assertNotOvertime($lockedShift, $outlet);

            $tableId = ! empty($data['dining_table_id']) ? (int) $data['dining_table_id'] : null;

            $table = $this->lockTable($tableId, (int) $outlet->id);
            $settings = $this->settings((int) $outlet->id);

            if ($tableId === null && ! $settings->allow_hold_without_table) {
                throw ValidationException::withMessages([
                    'dining_table_id' => ['A table is required for this outlet.'],
                ]);
            }

            if ($table !== null) {
                $tableOccupied = OpenBill::query()
                    ->where('dining_table_id', $table->id)
                    ->where('status', OpenBill::STATUS_OPEN)
                    ->exists()
                    || $this->groups->hasActiveForTable((int) $table->id);

                if ($tableOccupied) {
                    throw OpenBillConflictException::tableOccupied();
                }
            }

            $group = $this->groups->create((int) $outlet->id, $tableId);

            $channel = SalesChannel::query()->whereKey((int) $data['channel_id'])->lockForUpdate()->first();

            if ($channel === null || ! $channel->is_active) {
                throw ValidationException::withMessages(['channel_id' => ['The selected channel is invalid.']]);
            }

            if ($channel->channel_type === SalesChannel::TYPE_AGGREGATOR) {
                throw ValidationException::withMessages(['channel_id' => ['Open bill is not available for aggregator channels.']]);
            }

            $config = OutletSalesChannel::query()
                ->where('outlet_id', $outlet->id)
                ->where('sales_channel_id', $channel->id)
                ->lockForUpdate()
                ->first();

            if ($config === null || ! $config->is_active) {
                throw ValidationException::withMessages(['channel_id' => ['The selected channel is inactive for this outlet.']]);
            }

            $bill = OpenBill::query()->create([
                'outlet_id' => $outlet->id,
                'dining_table_id' => $tableId,
                'split_group_id' => $group->id,
                'sales_channel_id' => $channel->id,
                'channel_code_snapshot' => $channel->code,
                'channel_name_snapshot' => $channel->name,
                'channel_type_snapshot' => $channel->channel_type,
                'tax_percent_snapshot' => $config->tax_rate_percent,
                'service_charge_percent_snapshot' => $config->service_charge_rate_percent,
                'commission_percent_snapshot' => $config->commission_percent,
                'tax_inclusive_snapshot' => (bool) $config->tax_inclusive,
                'service_charge_taxable_snapshot' => (bool) $config->service_charge_taxable,
                'bill_number' => $this->nextBillNumber($outlet),
                'guest_label' => $data['guest_label'] ?? null,
                'status' => OpenBill::STATUS_OPEN,
                'current_round_no' => 0,
                'proforma_print_count' => 0,
                'proforma_needs_reprint' => false,
                'opened_by_user_id' => $actor->id,
                'opened_by_shift_id' => $lockedShift->id,
                'version' => 0,
                'opened_at' => now(),
            ]);

            $this->recordEvent($bill, OpenBillEvent::BILL_OPENED, $actor, null, null, [
                'dining_table_id' => $tableId,
                'channel_code' => $channel->code,
            ], $data['idempotency_key'] ?? null, $data['request_fingerprint'] ?? null);

            return $this->find($bill->id, (int) $outlet->id);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addItem(CashierShift $shift, OpenBill $bill, array $data, User $actor): OpenBillItem
    {
        return DB::transaction(function () use ($shift, $bill, $data): OpenBillItem {
            $lockedShift = $this->lockShift($shift);
            $lockedBill = $this->lockBill($bill->id, (int) $lockedShift->outlet_id);
            $this->assertVersion($lockedBill, (int) $data['expected_version']);
            $this->assertNotEqualSplitShare($lockedBill);
            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $line = $this->resolveLine($lockedBill, (int) $data['variant_id'], (array) ($data['selected_option_ids'] ?? []));

            $item = OpenBillItem::query()->create([
                'open_bill_id' => $lockedBill->id,
                'self_order_request_id' => isset($data['self_order_request_id']) ? (int) $data['self_order_request_id'] : null,
                'origin_bill_id' => $lockedBill->id,
                'product_id' => $line['product']->id,
                'product_variant_id' => $line['variant']->id,
                'product_name_snapshot' => (string) $line['product']->name,
                'variant_name_snapshot' => (string) $line['variant']->name,
                'sku_snapshot' => (string) $line['variant']->sku,
                'quantity' => (int) $data['quantity'],
                'unit_price_snapshot' => $line['unit_price'],
                'modifiers_unit_total_snapshot' => $line['modifiers_total'],
                'line_subtotal_snapshot' => BcMath::round(
                    bcmul(bcadd($line['unit_price'], $line['modifiers_total'], 8), (string) $data['quantity'], 8),
                    2,
                ),
                'notes' => $data['notes'] ?? null,
                'status' => OpenBillItem::STATUS_DRAFT,
            ]);

            foreach ($line['modifiers'] as $modifier) {
                OpenBillItemModifier::query()->create([
                    'open_bill_item_id' => $item->id,
                    'modifier_group_id' => $modifier['group_id'],
                    'modifier_option_id' => $modifier['option_id'],
                    'group_name_snapshot' => $modifier['group_name'],
                    'option_name_snapshot' => $modifier['option_name'],
                    'price_delta_snapshot' => $modifier['price_delta'],
                ]);
            }

            $this->touchBill($lockedBill);

            return $item->load('modifiers');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateItem(CashierShift $shift, OpenBill $bill, OpenBillItem $item, array $data, User $actor): OpenBillItem
    {
        return DB::transaction(function () use ($shift, $bill, $item, $data): OpenBillItem {
            $lockedShift = $this->lockShift($shift);
            $lockedBill = $this->lockBill($bill->id, (int) $lockedShift->outlet_id);
            $this->assertVersion($lockedBill, (int) $data['expected_version']);

            $this->assertNotEqualSplitShare($lockedBill);
            $locked = OpenBillItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($locked->open_bill_id !== $lockedBill->id) {
                throw (new ModelNotFoundException)->setModel(OpenBillItem::class, [$item->id]);
            }

            if (! $locked->isDraft()) {
                throw OpenBillConflictException::itemAlreadyFired();
            }

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $locked->update([
                'quantity' => (int) $data['quantity'],
                'notes' => $data['notes'] ?? null,
                'line_subtotal_snapshot' => BcMath::round(
                    bcmul(
                        bcadd((string) $locked->unit_price_snapshot, (string) $locked->modifiers_unit_total_snapshot, 8),
                        (string) $data['quantity'],
                        8,
                    ),
                    2,
                ),
            ]);

            $this->touchBill($lockedBill);

            return $locked->fresh('modifiers');
        });
    }

    public function removeItem(CashierShift $shift, OpenBill $bill, OpenBillItem $item, int $expectedVersion): void
    {
        DB::transaction(function () use ($shift, $bill, $item, $expectedVersion): void {
            $lockedShift = $this->lockShift($shift);
            $lockedBill = $this->lockBill($bill->id, (int) $lockedShift->outlet_id);
            $this->assertVersion($lockedBill, $expectedVersion);

            $this->assertNotEqualSplitShare($lockedBill);
            $locked = OpenBillItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($locked->open_bill_id !== $lockedBill->id) {
                throw (new ModelNotFoundException)->setModel(OpenBillItem::class, [$item->id]);
            }

            if (! $locked->isDraft()) {
                throw OpenBillConflictException::itemAlreadyFired();
            }

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            // Modifiers have a RESTRICT FK: delete them before the draft item.
            OpenBillItemModifier::query()->where('open_bill_item_id', $locked->id)->delete();
            $locked->delete();

            $this->touchBill($lockedBill);
        });
    }

    /**
     * Fire every draft line of the bill: lock price, reserve materials, KOT.
     *
     * @return array<string, mixed>
     */
    /**
     * @param  list<int>|null  $onlyItemIds  When set, only these draft lines are fired
     *                                       (used by self-order confirmation so cashier
     *                                       drafts on the same bill stay untouched).
     */
    public function fire(CashierShift $shift, OpenBill $bill, int $expectedVersion, string $idempotencyKey, User $actor, ?array $onlyItemIds = null): array
    {
        return DB::transaction(function () use ($shift, $bill, $expectedVersion, $idempotencyKey, $actor, $onlyItemIds): array {
            $lockedShift = $this->lockShift($shift);
            $outlet = $lockedShift->outlet;
            $this->assertNotOvertime($lockedShift, $outlet);
            $lockedBill = $this->lockBill($bill->id, (int) $outlet->id);
            $this->assertNotEqualSplitShare($lockedBill);

            $fingerprint = RequestFingerprint::make([
                'open_bill_id' => (int) $lockedBill->id,
                'expected_version' => $expectedVersion,
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return ['bill_id' => $lockedBill->id, 'bill_number' => $lockedBill->bill_number, 'round_no' => (int) ($existing->metadata['round_no'] ?? 0), 'replayed' => true, 'kot_ticket' => $existing->metadata['kot_ticket'] ?? []];
            }

            $this->assertVersion($lockedBill, $expectedVersion);

            $drafts = OpenBillItem::query()
                ->with('modifiers')
                ->where('open_bill_id', $lockedBill->id)
                ->where('status', OpenBillItem::STATUS_DRAFT)
                ->when($onlyItemIds !== null, fn ($query) => $query->whereIn('id', $onlyItemIds))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($drafts->isEmpty()) {
                throw ValidationException::withMessages(['items' => ['There are no draft items to fire.']]);
            }

            $variantIds = $drafts->pluck('product_variant_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
            $optionIds = $drafts->flatMap(fn (OpenBillItem $item): array => $item->modifiers->pluck('modifier_option_id')->all())->map(fn ($id): int => (int) $id)->unique()->values()->all();
            $this->lockCatalog($variantIds, $optionIds);
            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $variants = ProductVariant::query()->with('product')->whereIn('id', $variantIds)->get()->keyBy('id');

            $required = [];
            $changes = [];

            foreach ($drafts as $item) {
                $variant = $variants->get((int) $item->product_variant_id) ?? throw ValidationException::withMessages(['items' => ['A variant is no longer available.']]);
                $options = $item->modifiers->map(fn ($modifier) => ModifierOption::query()->findOrFail($modifier->modifier_option_id))->all();
                $line = $this->resolveLine($lockedBill, (int) $variant->id, array_map(fn (ModifierOption $option): int => (int) $option->id, $options));

                $currentUnit = $line['unit_price'];
                $currentModifier = $line['modifiers_total'];

                if (bccomp((string) $item->unit_price_snapshot, $currentUnit, 2) !== 0
                    || bccomp((string) $item->modifiers_unit_total_snapshot, $currentModifier, 2) !== 0) {
                    $changes[] = [
                        'item_id' => $item->id,
                        'type' => 'price_changed',
                        'expected_unit_price' => (string) $item->unit_price_snapshot,
                        'current_unit_price' => $currentUnit,
                    ];

                    continue;
                }

                foreach ($this->reservations->resolveMaterials($variant, $options) as $materialId => $qty) {
                    $required[$materialId] = bcadd($required[$materialId] ?? '0', bcmul($qty, (string) $item->quantity, 8), 8);
                }
            }

            if ($changes !== []) {
                throw OrderCatalogChangedException::withChanges($changes);
            }

            ksort($required, SORT_NUMERIC);
            $required = array_map(fn (string $qty): string => BcMath::round($qty, 4), $required);

            $settings = $this->settings((int) $outlet->id);

            if ($settings->enforce_stock_soft_check) {
                $this->reservations->assertAvailable((int) $outlet->id, $required);
            }

            $round = (int) $lockedBill->current_round_no + 1;
            $payload = [];

            foreach ($drafts as $item) {
                $item->update([
                    'status' => OpenBillItem::STATUS_FIRED,
                    'round_no' => $round,
                    'fired_at' => now(),
                    'fired_by_user_id' => $actor->id,
                ]);

                $variant = $variants->get((int) $item->product_variant_id);
                $options = $item->modifiers->map(fn ($modifier) => ModifierOption::query()->findOrFail($modifier->modifier_option_id))->all();
                $materials = $this->reservations->resolveMaterials($variant, $options);
                $this->reservations->snapshot($item, (int) $outlet->id, $materials);

                $payload[] = [
                    'item_id' => $item->id,
                    'product_name' => $item->product_name_snapshot,
                    'variant_name' => $item->variant_name_snapshot,
                    'quantity' => $item->quantity,
                    'modifiers' => $item->modifiers->map(fn ($modifier): string => (string) $modifier->option_name_snapshot)->all(),
                    'notes' => $item->notes,
                ];
            }

            $kot = [
                'bill_number' => $lockedBill->bill_number,
                'round_no' => $round,
                'table_label' => $lockedBill->diningTable?->name,
                'channel_name' => $lockedBill->channel_name_snapshot,
                'cashier_username' => $actor->username,
                'items' => $payload,
            ];

            $metadata = ['round_no' => $round, 'item_ids' => array_column($payload, 'item_id'), 'kot_ticket' => $kot];

            $lockedBill->update([
                'current_round_no' => $round,
                'version' => (int) $lockedBill->version + 1,
                'proforma_needs_reprint' => $lockedBill->bill_printed_at !== null ? true : $lockedBill->proforma_needs_reprint,
            ]);

            $this->recordEvent($lockedBill, OpenBillEvent::ROUND_FIRED, $actor, null, null, $metadata, $idempotencyKey, $fingerprint);

            $this->kds->createTicketsForOpenBillRound($lockedBill, $round, $actor);

            return [
                'bill_id' => $lockedBill->id,
                'bill_number' => $lockedBill->bill_number,
                'version' => (int) $lockedBill->fresh()->version,
                'round_no' => $round,
                'fired_at' => now()->toIso8601String(),
                'kot_ticket' => $kot,
                'bill_subtotal' => $this->billSubtotal($lockedBill),
            ];
        });
    }

    /**
     * Split fired lines into a new sibling bill in the same flat group.
     *
     * Whole lines keep the v1 transfer behavior; a per-line `qty` smaller than
     * `item.quantity` performs an append-only partial-qty split by marking the
     * original line `split`, cloning the moved/remaining fired lines, and
     * reallocating material reservations proportionally.
     *
     * @param  array<string, mixed>  $data
     * @return array{source_bill: OpenBill, child_bill: OpenBill, replayed: bool}
     */
    public function split(
        CashierShift $shift,
        OpenBill $bill,
        array $data,
        string $idempotencyKey,
        User $actor,
    ): array {
        return DB::transaction(function () use ($shift, $bill, $data, $idempotencyKey, $actor): array {
            $lockedShift = $this->lockShift($shift);
            $outletId = (int) $lockedShift->outlet_id;
            $group = $this->groups->lock((int) $bill->split_group_id);

            $lockedBill = OpenBill::query()
                ->where('outlet_id', $outletId)
                ->whereKey($bill->id)
                ->lockForUpdate()
                ->first();

            if ($lockedBill === null) {
                throw (new ModelNotFoundException)->setModel(OpenBill::class, [$bill->id]);
            }

            $this->assertNotEqualSplitShare($lockedBill);

            $items = OpenBillItem::query()
                ->where('open_bill_id', $lockedBill->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $this->groups->assertBillMatchesGroup($group, $lockedBill);

            $expectedVersion = (int) $data['expected_version'];
            $specs = $this->normalizeSplitSpecs($data);

            $rawReason = $data['reason'] ?? null;
            $reason = is_string($rawReason) && trim($rawReason) !== '' ? trim($rawReason) : null;

            $fingerprint = RequestFingerprint::make([
                'source_bill_id' => (int) $lockedBill->id,
                'expected_version' => $expectedVersion,
                'items' => $specs,
                'reason' => $reason,
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if ($existing->event_type !== OpenBillEvent::BILL_SPLIT_IN
                    || ! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                $sourceBillId = (int) ($existing->metadata['source_bill_id'] ?? 0);
                $childBillId = (int) $existing->open_bill_id;

                if ($sourceBillId < 1 || $childBillId < 1) {
                    throw IdempotencyConflictException::keyReused();
                }

                return [
                    'source_bill' => $this->find($sourceBillId, $outletId),
                    'child_bill' => $this->find($childBillId, $outletId),
                    'replayed' => true,
                ];
            }

            if (! $lockedBill->isOpen()) {
                throw OpenBillConflictException::notOpen();
            }

            $this->assertVersion($lockedBill, $expectedVersion);

            if ($items->contains(fn (OpenBillItem $item): bool => $item->status === OpenBillItem::STATUS_DRAFT)) {
                throw OpenBillConflictException::hasDraftItems();
            }

            $itemsById = $items->keyBy('id');
            $selected = [];
            $selectedById = [];

            foreach ($specs as $spec) {
                $item = $itemsById->get($spec['item_id']);

                if (! $item instanceof OpenBillItem) {
                    throw ValidationException::withMessages([
                        'item_ids' => ['One or more selected items do not belong to this bill.'],
                    ]);
                }

                if ($item->status !== OpenBillItem::STATUS_FIRED) {
                    throw OpenBillConflictException::itemNotFired();
                }

                $qty = $spec['qty'] ?? (int) $item->quantity;

                if ($qty < 1 || $qty > (int) $item->quantity) {
                    throw ValidationException::withMessages([
                        'items' => ['Requested split quantity must be between 1 and the item quantity.'],
                    ]);
                }

                $entry = [
                    'item' => $item,
                    'qty' => $qty,
                    'remainder' => (int) $item->quantity - $qty,
                ];
                $selected[] = $entry;
                $selectedById[(int) $item->id] = $entry;
            }

            $remainingFiredUnits = 0;

            foreach ($items as $item) {
                if ($item->status !== OpenBillItem::STATUS_FIRED) {
                    continue;
                }

                $remainingFiredUnits += isset($selectedById[(int) $item->id])
                    ? $selectedById[(int) $item->id]['remainder']
                    : (int) $item->quantity;
            }

            if ($remainingFiredUnits < 1) {
                throw OpenBillConflictException::splitLeavesNoFiredItem();
            }

            // Check payment-intent blocker before allocating a child bill
            // number so a rejected split never burns a sequence value.
            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $isPrinted = $lockedBill->bill_printed_at !== null;

            if ($reason !== null && mb_strlen($reason) > 255) {
                throw ValidationException::withMessages([
                    'reason' => ['The reason field must not be greater than 255 characters.'],
                ]);
            }

            if ($isPrinted && ($reason === null || mb_strlen($reason) < 5 || mb_strlen($reason) > 255)) {
                throw ValidationException::withMessages([
                    'reason' => ['The reason field is required and must be between 5 and 255 characters when splitting a printed bill.'],
                ]);
            }

            $approver = $isPrinted
                ? $this->supervisorFor(
                    $actor,
                    $data['approval_username'] ?? null,
                    $data['approval_pin'] ?? null,
                    $outletId,
                )
                : null;

            $childRoundNo = 0;
            foreach ($selected as $entry) {
                $childRoundNo = max($childRoundNo, (int) $entry['item']->round_no);
            }

            $child = OpenBill::query()->create([
                'outlet_id' => $outletId,
                'dining_table_id' => $group->dining_table_id,
                'split_group_id' => $group->id,
                'sales_channel_id' => $lockedBill->sales_channel_id,
                'channel_code_snapshot' => $lockedBill->channel_code_snapshot,
                'channel_name_snapshot' => $lockedBill->channel_name_snapshot,
                'channel_type_snapshot' => $lockedBill->channel_type_snapshot,
                'tax_percent_snapshot' => $lockedBill->tax_percent_snapshot,
                'service_charge_percent_snapshot' => $lockedBill->service_charge_percent_snapshot,
                'commission_percent_snapshot' => $lockedBill->commission_percent_snapshot,
                'tax_inclusive_snapshot' => (bool) $lockedBill->tax_inclusive_snapshot,
                'service_charge_taxable_snapshot' => (bool) $lockedBill->service_charge_taxable_snapshot,
                'bill_number' => $this->nextBillNumber($lockedShift->outlet),
                'guest_label' => $lockedBill->guest_label,
                'status' => OpenBill::STATUS_OPEN,
                'current_round_no' => $childRoundNo,
                'bill_printed_at' => null,
                'proforma_print_count' => 0,
                'proforma_needs_reprint' => false,
                'opened_by_user_id' => $actor->id,
                'opened_by_shift_id' => $lockedShift->id,
                'version' => 0,
                'opened_at' => now(),
            ]);

            $selectedOriginalIds = [];
            $movedItemIds = [];
            $partialMetadata = [];

            foreach ($selected as $entry) {
                /** @var OpenBillItem $item */
                $item = $entry['item'];
                $qty = (int) $entry['qty'];
                $remainder = (int) $entry['remainder'];
                $selectedOriginalIds[] = (int) $item->id;

                if ($remainder === 0) {
                    $item->update(['open_bill_id' => $child->id]);
                    $movedItemIds[] = (int) $item->id;

                    continue;
                }

                DB::table('open_bill_items')->where('id', $item->id)->update([
                    'status' => OpenBillItem::STATUS_SPLIT,
                    'updated_at' => now(),
                ]);

                $remainderItem = $this->cloneSplitItem($item, (int) $lockedBill->id, $remainder, (int) $item->id);
                $movedItem = $this->cloneSplitItem($item, (int) $child->id, $qty, (int) $item->id);
                $this->cloneSplitModifiers((int) $item->id, $remainderItem);
                $this->cloneSplitModifiers((int) $item->id, $movedItem);
                $this->splitItemReservations($item, $remainderItem, $movedItem);

                $movedItemIds[] = (int) $movedItem->id;
                $partialMetadata[] = [
                    'original_item_id' => (int) $item->id,
                    'moved_item_id' => (int) $movedItem->id,
                    'remaining_item_id' => (int) $remainderItem->id,
                    'moved_qty' => $qty,
                    'remaining_qty' => $remainder,
                ];
            }

            $lockedBill->update([
                'version' => (int) $lockedBill->version + 1,
                'proforma_needs_reprint' => $isPrinted ? true : (bool) $lockedBill->proforma_needs_reprint,
            ]);

            $metadata = [
                'source_bill_id' => (int) $lockedBill->id,
                'source_bill_number' => $lockedBill->bill_number,
                'child_bill_id' => (int) $child->id,
                'child_bill_number' => $child->bill_number,
                'moved_item_ids' => $movedItemIds,
                'moved_item_count' => count($movedItemIds),
                'source_item_ids' => $selectedOriginalIds,
                'partial_splits' => $partialMetadata,
                'is_partial_qty' => $partialMetadata !== [],
                'reason' => $reason,
                'approved_by_user_id' => $approver?->id,
            ];

            $this->recordEvent($lockedBill, OpenBillEvent::BILL_SPLIT_OUT, $actor, $approver, $reason, $metadata, null, null);
            $this->recordEvent($child, OpenBillEvent::BILL_SPLIT_IN, $actor, $approver, $reason, $metadata, $idempotencyKey, $fingerprint);

            return [
                'source_bill' => $this->find($lockedBill->id, $outletId),
                'child_bill' => $this->find($child->id, $outletId),
                'replayed' => false,
            ];
        });
    }

    public function voidItem(
        CashierShift $shift,
        OpenBill $bill,
        OpenBillItem $item,
        int $expectedVersion,
        string $reason,
        string $idempotencyKey,
        User $actor,
        ?string $approvalUsername = null,
        ?string $approvalPin = null,
    ): OpenBillItem {
        return DB::transaction(function () use ($shift, $bill, $item, $expectedVersion, $reason, $idempotencyKey, $actor, $approvalUsername, $approvalPin): OpenBillItem {
            $lockedShift = $this->lockShift($shift);
            $lockedBill = $this->lockBill($bill->id, (int) $lockedShift->outlet_id);
            $this->assertNotEqualSplitShare($lockedBill);
            $this->assertVersion($lockedBill, $expectedVersion);

            $fingerprint = RequestFingerprint::make([
                'open_bill_id' => (int) $lockedBill->id,
                'item_id' => (int) $item->id,
                'reason' => trim($reason),
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return OpenBillItem::query()->findOrFail($item->id);
            }

            $locked = OpenBillItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($locked->open_bill_id !== $lockedBill->id) {
                throw (new ModelNotFoundException)->setModel(OpenBillItem::class, [$item->id]);
            }

            if ($locked->status !== OpenBillItem::STATUS_FIRED) {
                throw OpenBillConflictException::itemAlreadyFired();
            }

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $approver = $this->supervisorFor($actor, $approvalUsername, $approvalPin, (int) $lockedBill->outlet_id);

            $locked->update([
                'status' => OpenBillItem::STATUS_VOIDED,
                'voided_at' => now(),
                'voided_by_user_id' => $actor->id,
                'void_approved_by_user_id' => $approver?->id,
                'void_reason' => trim($reason),
            ]);

            $this->reservations->releaseForItems([$locked->id], OpenBillItemMaterial::RELEASE_ITEM_VOIDED);
            $this->touchBill($lockedBill);
            $this->recordEvent($lockedBill, OpenBillEvent::ITEM_VOIDED, $actor, $approver, trim($reason), [
                'item_id' => $locked->id,
                'round_no' => $locked->round_no,
            ], $idempotencyKey, $fingerprint);

            $this->kds->notifyOpenBillItemVoided($locked, trim($reason), $actor);

            return $locked->fresh(['modifiers']);
        });
    }

    public function moveTable(
        CashierShift $shift,
        OpenBill $bill,
        ?int $targetTableId,
        int $expectedVersion,
        string $idempotencyKey,
        User $actor,
    ): OpenBill {
        return DB::transaction(function () use ($shift, $bill, $targetTableId, $expectedVersion, $idempotencyKey, $actor): OpenBill {
            $lockedShift = $this->lockShift($shift);
            $outletId = (int) $lockedShift->outlet_id;

            $tableIds = array_values(array_filter([$bill->dining_table_id, $targetTableId]));
            sort($tableIds, SORT_NUMERIC);

            if ($tableIds !== []) {
                DiningTable::query()->whereIn('id', $tableIds)->orderBy('id')->lockForUpdate()->get();
            }

            $group = $this->groups->lock((int) $bill->split_group_id);

            $lockedBill = $this->lockBill($bill->id, $outletId);
            $this->assertNotEqualSplitShare($lockedBill);
            $this->assertVersion($lockedBill, $expectedVersion);
            $this->groups->assertBillMatchesGroup($group, $lockedBill);

            $fingerprint = RequestFingerprint::make([
                'open_bill_id' => (int) $lockedBill->id,
                'target_table_id' => $targetTableId,
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return $this->find($lockedBill->id, $outletId);
            }

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $openGroupBills = OpenBill::query()
                ->where('split_group_id', $group->id)
                ->where('status', OpenBill::STATUS_OPEN)
                ->count();

            if ($openGroupBills > 1) {
                throw OpenBillConflictException::cannotMoveSplitBill();
            }

            if ($targetTableId !== null) {
                $target = DiningTable::query()->where('outlet_id', $outletId)->find($targetTableId);

                if ($target === null || ! $target->is_active) {
                    throw ValidationException::withMessages(['target_dining_table_id' => ['The target table is invalid.']]);
                }

                if (OpenBill::query()->where('dining_table_id', $target->id)->where('status', OpenBill::STATUS_OPEN)->exists()
                    || $this->groups->hasActiveForTable((int) $target->id, (int) $group->id)) {
                    throw OpenBillConflictException::tableOccupied();
                }
            } elseif (! $this->settings($outletId)->allow_hold_without_table) {
                throw ValidationException::withMessages(['target_dining_table_id' => ['A table is required for this outlet.']]);
            }

            $previous = $lockedBill->dining_table_id;

            $this->groups->moveToTable($group, $targetTableId);

            $lockedBill->update([
                'dining_table_id' => $targetTableId,
                'version' => (int) $lockedBill->version + 1,
            ]);

            $this->recordEvent($lockedBill, OpenBillEvent::TABLE_MOVED, $actor, null, null, [
                'from_table_id' => $previous,
                'to_table_id' => $targetTableId,
            ], $idempotencyKey, $fingerprint);

            $this->kds->updateTableLabelsForOpenBills([(int) $lockedBill->id], $targetTableId, $actor);

            return $this->find($lockedBill->id, $outletId);
        });
    }

    public function merge(
        CashierShift $shift,
        OpenBill $target,
        OpenBill $source,
        int $targetExpectedVersion,
        int $sourceExpectedVersion,
        string $idempotencyKey,
        User $actor,
        ?string $approvalUsername = null,
        ?string $approvalPin = null,
    ): OpenBill {
        return DB::transaction(function () use ($shift, $target, $source, $targetExpectedVersion, $sourceExpectedVersion, $idempotencyKey, $actor, $approvalUsername, $approvalPin): OpenBill {
            $lockedShift = $this->lockShift($shift);
            $outletId = (int) $lockedShift->outlet_id;

            $tableIds = array_values(array_filter([$target->dining_table_id, $source->dining_table_id]));
            sort($tableIds, SORT_NUMERIC);

            if ($tableIds !== []) {
                DiningTable::query()->whereIn('id', $tableIds)->orderBy('id')->lockForUpdate()->get();
            }

            $groupIds = array_values(array_unique([(int) $target->split_group_id, (int) $source->split_group_id]));
            sort($groupIds, SORT_NUMERIC);
            $lockedGroups = $this->groups->lockMany($groupIds)->keyBy('id');

            $ids = [$target->id, $source->id];
            sort($ids, SORT_NUMERIC);
            $locked = OpenBill::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $lockedTarget = $locked->get($target->id);
            $lockedSource = $locked->get($source->id);

            if ($lockedTarget === null || $lockedSource === null || $lockedTarget->id === $lockedSource->id) {
                throw ValidationException::withMessages(['source_bill_id' => ['The source bill is invalid.']]);
            }

            $targetGroupId = (int) $lockedTarget->split_group_id;
            $sourceGroupId = (int) $lockedSource->split_group_id;

            if (! $lockedGroups->has($targetGroupId) || ! $lockedGroups->has($sourceGroupId)) {
                throw (new ModelNotFoundException)->setModel(OpenBillGroup::class, [$targetGroupId, $sourceGroupId]);
            }

            $this->groups->assertBillMatchesGroup($lockedGroups->get($targetGroupId), $lockedTarget);
            $this->groups->assertBillMatchesGroup($lockedGroups->get($sourceGroupId), $lockedSource);

            if (! $lockedTarget->isOpen() || ! $lockedSource->isOpen()) {
                throw OpenBillConflictException::notOpen();
            }

            $this->assertVersion($lockedTarget, $targetExpectedVersion);
            $this->assertVersion($lockedSource, $sourceExpectedVersion);
            $this->assertNotEqualSplitShare($lockedTarget);
            $this->assertNotEqualSplitShare($lockedSource);

            if ((int) $lockedTarget->outlet_id !== $outletId || (int) $lockedSource->outlet_id !== $outletId) {
                throw (new ModelNotFoundException)->setModel(OpenBill::class, [$source->id]);
            }

            if ((int) $lockedTarget->sales_channel_id !== (int) $lockedSource->sales_channel_id) {
                throw ValidationException::withMessages(['source_bill_id' => ['Both bills must use the same sales channel.']]);
            }

            if (OpenBillItem::query()->where('open_bill_id', $lockedSource->id)->where('status', OpenBillItem::STATUS_DRAFT)->exists()) {
                throw OpenBillConflictException::hasDraftItems();
            }

            $fingerprint = RequestFingerprint::make([
                'target_bill_id' => (int) $lockedTarget->id,
                'source_bill_id' => (int) $lockedSource->id,
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return $this->find($lockedTarget->id, $outletId);
            }

            $this->paymentIntents->assertOpenBillsClear([$lockedTarget, $lockedSource]);

            $approver = null;

            if ($lockedTarget->bill_printed_at !== null || $lockedSource->bill_printed_at !== null) {
                $approver = $this->supervisorFor($actor, $approvalUsername, $approvalPin, (int) $lockedTarget->outlet_id);
            }

            // Items move with their modifiers and material reservations.
            OpenBillItem::query()->where('open_bill_id', $lockedSource->id)->orderBy('id')->update([
                'open_bill_id' => $lockedTarget->id,
            ]);

            $lockedSource->update([
                'status' => OpenBill::STATUS_MERGED,
                'merged_into_bill_id' => $lockedTarget->id,
                'version' => (int) $lockedSource->version + 1,
            ]);

            $lockedTarget->update([
                'version' => (int) $lockedTarget->version + 1,
                'proforma_needs_reprint' => $lockedTarget->bill_printed_at !== null
                    ? true
                    : $lockedTarget->proforma_needs_reprint,
            ]);

            $this->recordEvent($lockedSource, OpenBillEvent::BILL_MERGED_OUT, $actor, $approver, null, [
                'merged_into_bill_id' => $lockedTarget->id,
            ], null, null);

            $this->recordEvent($lockedTarget, OpenBillEvent::BILL_MERGED_IN, $actor, $approver, null, [
                'source_bill_id' => $lockedSource->id,
            ], $idempotencyKey, $fingerprint);

            $groupIdsToClose = array_values(array_unique([$sourceGroupId, $targetGroupId]));
            sort($groupIdsToClose, SORT_NUMERIC);

            foreach ($groupIdsToClose as $groupId) {
                $this->groups->closeIfNoOpenBills($groupId);
            }

            return $this->find($lockedTarget->id, $outletId);
        });
    }

    public function printProforma(CashierShift $shift, OpenBill $bill, User $actor, ?string $approvalUsername = null, ?string $approvalPin = null): OpenBill
    {
        return DB::transaction(function () use ($shift, $bill, $actor, $approvalUsername, $approvalPin): OpenBill {
            $lockedShift = $this->lockShift($shift);
            $lockedBill = $this->lockBill($bill->id, (int) $lockedShift->outlet_id);

            if (OpenBillItem::query()->where('open_bill_id', $lockedBill->id)->where('status', OpenBillItem::STATUS_DRAFT)->exists()) {
                throw OpenBillConflictException::hasDraftItems();
            }

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $isReprint = $lockedBill->bill_printed_at !== null;
            $approver = null;
            $settings = $this->settings((int) $lockedShift->outlet_id);

            if ($isReprint && $settings->require_pin_for_reprint) {
                $approver = $this->supervisorFor($actor, $approvalUsername, $approvalPin, (int) $lockedShift->outlet_id, force: true);
            }

            $lockedBill->update([
                'bill_printed_at' => $lockedBill->bill_printed_at ?? now(),
                'proforma_print_count' => (int) $lockedBill->proforma_print_count + 1,
                'proforma_needs_reprint' => false,
                'version' => (int) $lockedBill->version + 1,
            ]);

            $this->recordEvent(
                $lockedBill,
                $isReprint ? OpenBillEvent::PROFORMA_REPRINTED : OpenBillEvent::PROFORMA_PRINTED,
                $actor,
                $approver,
                null,
                ['print_count' => (int) $lockedBill->proforma_print_count],
            );

            return $this->find($lockedBill->id, (int) $lockedShift->outlet_id);
        });
    }

    public function cancel(
        CashierShift $shift,
        OpenBill $bill,
        int $expectedVersion,
        string $reason,
        string $idempotencyKey,
        User $actor,
        ?string $approvalUsername = null,
        ?string $approvalPin = null,
    ): OpenBill {
        return DB::transaction(function () use ($shift, $bill, $expectedVersion, $reason, $idempotencyKey, $actor, $approvalUsername, $approvalPin): OpenBill {
            $lockedShift = $this->lockShift($shift);
            $outletId = (int) $lockedShift->outlet_id;
            $group = $this->groups->lock((int) $bill->split_group_id);
            $lockedBill = $this->lockBill($bill->id, $outletId);

            if ($lockedBill->equal_split_parent_bill_id !== null) {
                return $this->cancelEqualSplitShare(
                    $lockedBill,
                    $expectedVersion,
                    $reason,
                    $idempotencyKey,
                    $actor,
                    $approvalUsername,
                    $approvalPin,
                    false,
                );
            }

            $this->assertVersion($lockedBill, $expectedVersion);

            $this->groups->assertBillMatchesGroup($group, $lockedBill);

            $fingerprint = RequestFingerprint::make([
                'open_bill_id' => (int) $lockedBill->id,
                'reason' => trim($reason),
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return $this->find($lockedBill->id, $outletId);
            }

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $hasFired = OpenBillItem::query()
                ->where('open_bill_id', $lockedBill->id)
                ->whereIn('status', [OpenBillItem::STATUS_FIRED, OpenBillItem::STATUS_VOIDED])
                ->exists();

            $approver = ($hasFired || $lockedBill->bill_printed_at !== null)
                ? $this->supervisorFor($actor, $approvalUsername, $approvalPin, $outletId)
                : null;

            $this->reservations->releaseForBill($lockedBill, OpenBillItemMaterial::RELEASE_BILL_CANCELLED);

            $lockedBill->update([
                'status' => OpenBill::STATUS_CANCELLED,
                'cancelled_by_user_id' => $actor->id,
                'cancelled_approved_by_user_id' => $approver?->id,
                'cancelled_reason' => trim($reason),
                'cancelled_at' => now(),
                'version' => (int) $lockedBill->version + 1,
            ]);

            $this->recordEvent($lockedBill, OpenBillEvent::BILL_CANCELLED, $actor, $approver, trim($reason), [], $idempotencyKey, $fingerprint);
            $this->groups->closeIfNoOpenBills((int) $lockedBill->split_group_id);
            $this->kds->markOpenBillCancelled($lockedBill, trim($reason), $actor);

            return $this->find($lockedBill->id, $outletId);
        });
    }

    /**
     * Server bill totals from locked prices/rates.
     */
    public function quote(OpenBill $bill, int $outletId): OrderPricingResult
    {
        $bill = $this->find($bill->id, $outletId);

        return $this->priceBill($bill);
    }

    public function priceBill(OpenBill $bill): OrderPricingResult
    {
        if ($bill->equal_split_parent_bill_id !== null) {
            $parent = OpenBill::query()->findOrFail((int) $bill->equal_split_parent_bill_id);

            return $this->equalSplit->priceShare($bill, $parent);
        }

        $lines = OpenBillItem::query()
            ->where('open_bill_id', $bill->id)
            ->where('status', OpenBillItem::STATUS_FIRED)
            ->orderBy('id')
            ->get()
            ->map(fn (OpenBillItem $item): array => [
                'unit_price' => BcMath::round(
                    bcadd((string) $item->unit_price_snapshot, (string) $item->modifiers_unit_total_snapshot, 8),
                    2,
                ),
                'quantity' => (int) $item->quantity,
                'is_taxable' => true,
                'is_service_chargeable' => true,
                'unit_hpp' => null,
                'hpp_status' => 'not_applicable',
            ])
            ->all();

        return $this->orderPricing->price($lines, $this->lockedChannelConfig($bill));
    }

    public function lockedChannelConfig(OpenBill $bill): OutletSalesChannel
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

    /**
     * Back Office force cancel: no shift context, releases table and
     * reservations, keeps the bill row for audit.
     */
    public function forceCancel(OpenBill $bill, int $expectedVersion, string $reason, string $idempotencyKey, User $actor): OpenBill
    {
        return DB::transaction(function () use ($bill, $expectedVersion, $reason, $idempotencyKey, $actor): OpenBill {
            $group = $this->groups->lock((int) $bill->split_group_id);
            $lockedBill = OpenBill::query()->whereKey($bill->id)->lockForUpdate()->firstOrFail();

            $this->groups->assertBillMatchesGroup($group, $lockedBill);

            if ($lockedBill->equal_split_parent_bill_id !== null) {
                return $this->cancelEqualSplitShare(
                    $lockedBill,
                    $expectedVersion,
                    $reason,
                    $idempotencyKey,
                    $actor,
                    null,
                    null,
                    true,
                );
            }

            if (! $lockedBill->isOpen()) {
                throw OpenBillConflictException::notOpen();
            }

            $this->assertVersion($lockedBill, $expectedVersion);

            $fingerprint = RequestFingerprint::make([
                'open_bill_id' => (int) $lockedBill->id,
                'reason' => trim($reason),
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return $this->find($lockedBill->id, (int) $lockedBill->outlet_id);
            }

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $this->reservations->releaseForBill($lockedBill, OpenBillItemMaterial::RELEASE_BILL_FORCE_CANCELLED);

            $lockedBill->update([
                'status' => OpenBill::STATUS_CANCELLED,
                'cancelled_by_user_id' => $actor->id,
                'cancelled_reason' => trim($reason),
                'cancelled_at' => now(),
                'version' => (int) $lockedBill->version + 1,
            ]);

            $this->recordEvent($lockedBill, OpenBillEvent::BILL_FORCE_CANCELLED, $actor, null, trim($reason), [], $idempotencyKey, $fingerprint);
            $this->groups->closeIfNoOpenBills((int) $lockedBill->split_group_id);
            $this->kds->markOpenBillCancelled($lockedBill, trim($reason), $actor);

            return $this->find($lockedBill->id, (int) $lockedBill->outlet_id);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateEvents(int $outletId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return OpenBillEvent::query()
            ->with(['openBill:id,bill_number', 'actor:id,name,username', 'approvedBy:id,name,username'])
            ->where('outlet_id', $outletId)
            ->when(
                isset($filters['event_type']) && $filters['event_type'] !== '',
                fn ($query) => $query->where('event_type', $filters['event_type']),
            )
            ->when(
                ! empty($filters['date_from']),
                fn ($query) => $query->where('occurred_at', '>=', $filters['date_from']),
            )
            ->when(
                ! empty($filters['date_to']),
                fn ($query) => $query->where('occurred_at', '<=', $filters['date_to'].' 23:59:59'),
            )
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    // ==========================================
    // HELPERS
    // ==========================================

    private function lockShift(CashierShift $shift): CashierShift
    {
        $locked = CashierShift::query()->whereKey($shift->id)->lockForUpdate()->first();

        if ($locked === null) {
            throw (new ModelNotFoundException)->setModel(CashierShift::class, [$shift->id]);
        }

        if ($locked->status !== CashierShift::STATUS_OPEN) {
            throw new ShiftNotOpenException;
        }

        return $locked->loadMissing('shift', 'outlet');
    }

    private function lockBill(int $billId, int $outletId): OpenBill
    {
        $bill = OpenBill::query()
            ->where('outlet_id', $outletId)
            ->whereKey($billId)
            ->lockForUpdate()
            ->first();

        if ($bill === null) {
            throw (new ModelNotFoundException)->setModel(OpenBill::class, [$billId]);
        }

        if (! $bill->isOpen()) {
            throw OpenBillConflictException::notOpen();
        }

        if (Order::query()
            ->where('open_bill_id', $bill->id)
            ->where('status', Order::STATUS_PARTIALLY_PAID)
            ->exists()) {
            throw PaymentIntentConflictException::orderPartiallyPaid();
        }

        return $bill;
    }

    private function lockTable(?int $tableId, int $outletId): ?DiningTable
    {
        if ($tableId === null) {
            return null;
        }

        $table = DiningTable::query()
            ->where('outlet_id', $outletId)
            ->whereKey($tableId)
            ->lockForUpdate()
            ->first();

        if ($table === null || ! $table->is_active) {
            throw ValidationException::withMessages(['dining_table_id' => ['The selected table is invalid.']]);
        }

        return $table;
    }

    private function settings(int $outletId): OutletDiningSetting
    {
        return OutletDiningSetting::query()->firstOrCreate(
            ['outlet_id' => $outletId],
            [
                'enforce_stock_soft_check' => true,
                'require_pin_for_reprint' => false,
                'allow_hold_without_table' => true,
                'version' => 0,
            ],
        );
    }

    private function assertNotOvertime(CashierShift $shift, Outlet $outlet): void
    {
        if ($this->overtime->isOvertime($shift, $outlet)) {
            throw OpenBillConflictException::overtimeLocked();
        }
    }

    private function assertVersion(OpenBill $bill, int $expected): void
    {
        if ((int) $bill->version !== $expected) {
            throw ShiftVersionConflictException::make($expected, (int) $bill->version);
        }
    }

    private function touchBill(OpenBill $bill): void
    {
        $bill->update(['version' => (int) $bill->version + 1]);
    }

    private function billSubtotal(OpenBill $bill): string
    {
        return BcMath::round(
            (string) OpenBillItem::query()
                ->where('open_bill_id', $bill->id)
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->sum('line_subtotal_snapshot'),
            2,
        );
    }

    private function nextBillNumber(Outlet $outlet): string
    {
        $localNow = now($outlet->timezone);
        $row = DB::selectOne(
            'INSERT INTO outlet_open_bill_sequences (outlet_id, business_date, last_sequence, created_at, updated_at)
             VALUES (?, ?, 1, now(), now())
             ON CONFLICT (outlet_id, business_date)
             DO UPDATE SET last_sequence = outlet_open_bill_sequences.last_sequence + 1, updated_at = now()
             RETURNING last_sequence',
            [$outlet->id, $localNow->format('Y-m-d')],
        );

        return sprintf('BILL-%s-%s-%04d', $outlet->code, $localNow->format('Ymd'), (int) $row->last_sequence);
    }

    /**
     * @param  list<int>  $optionIds
     * @return array{variant: ProductVariant, product: Product, unit_price: string, modifiers_total: string, modifiers: list<array<string, mixed>>}
     */
    private function resolveLine(OpenBill $bill, int $variantId, array $optionIds): array
    {
        $variant = ProductVariant::query()->with('product')->find($variantId);

        if ($variant === null || ! $variant->is_active || $variant->product === null || ! $variant->product->is_active) {
            throw ValidationException::withMessages(['variant_id' => ['The selected variant is unavailable.']]);
        }

        $channelPrice = OutletVariantChannelPrice::query()
            ->where('outlet_id', $bill->outlet_id)
            ->where('product_variant_id', $variant->id)
            ->where('sales_channel_id', $bill->sales_channel_id)
            ->first();

        if ($channelPrice === null) {
            throw ValidationException::withMessages(['variant_id' => ['The selected variant has no price on this channel.']]);
        }

        $optionIds = array_values(array_unique(array_map('intval', $optionIds)));
        sort($optionIds, SORT_NUMERIC);

        $modifiers = [];
        $modifiersTotal = '0';

        foreach ($optionIds as $optionId) {
            $option = ModifierOption::query()->with('modifierGroup')->find($optionId);

            if ($option === null || ! $option->is_active || $option->modifierGroup === null || ! $option->modifierGroup->is_active) {
                throw ValidationException::withMessages(['selected_option_ids' => ['A selected modifier is unavailable.']]);
            }

            $attached = DB::table('product_modifier_groups')
                ->where('product_id', $variant->product_id)
                ->where('modifier_group_id', $option->modifier_group_id)
                ->exists();

            if (! $attached) {
                throw ValidationException::withMessages(['selected_option_ids' => ['A selected modifier is not attached to this product.']]);
            }

            $outletOption = OutletModifierOption::query()->where('outlet_id', $bill->outlet_id)->where('modifier_option_id', $option->id)->first();
            $channelOption = OutletModifierChannelPrice::query()->where('outlet_id', $bill->outlet_id)->where('modifier_option_id', $option->id)->where('sales_channel_id', $bill->sales_channel_id)->first();

            if ($outletOption === null || ! $outletOption->is_available || $channelOption === null || ! $channelOption->is_available_on_channel) {
                throw ValidationException::withMessages(['selected_option_ids' => ['A selected modifier is unavailable on this channel.']]);
            }

            $delta = BcMath::round((string) $channelOption->price_delta, 2);
            $modifiersTotal = bcadd($modifiersTotal, $delta, 8);
            $modifiers[] = [
                'group_id' => (int) $option->modifier_group_id,
                'option_id' => (int) $option->id,
                'group_name' => (string) $option->modifierGroup->name,
                'option_name' => (string) $option->name,
                'price_delta' => $delta,
            ];
        }

        return [
            'variant' => $variant,
            'product' => $variant->product,
            'unit_price' => BcMath::round((string) $channelPrice->price, 2),
            'modifiers_total' => BcMath::round($modifiersTotal, 2),
            'modifiers' => $modifiers,
        ];
    }

    /**
     * Lock catalog rows in the global order for the variants/options used.
     *
     * @param  list<int>  $variantIds
     * @param  list<int>  $optionIds
     */
    private function lockCatalog(array $variantIds, array $optionIds): void
    {
        $productIds = $variantIds === []
            ? []
            : ProductVariant::query()->whereIn('id', $variantIds)->pluck('product_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        sort($productIds, SORT_NUMERIC);

        $groupIds = $optionIds === []
            ? []
            : ModifierOption::query()->whereIn('id', $optionIds)->pluck('modifier_group_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        sort($groupIds, SORT_NUMERIC);

        if ($groupIds !== []) {
            ModifierGroup::query()->whereIn('id', $groupIds)->orderBy('id')->lockForUpdate()->get();
            ModifierOption::query()->whereIn('modifier_group_id', $groupIds)->orderBy('id')->lockForUpdate()->get();
        }

        if ($productIds !== []) {
            Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get();
        }

        if ($variantIds !== []) {
            ProductVariant::query()->whereIn('id', $variantIds)->orderBy('id')->lockForUpdate()->get();
        }
    }

    public function equalSplit(
        CashierShift $shift,
        OpenBill $bill,
        array $data,
        string $idempotencyKey,
        User $actor,
    ): array {
        return DB::transaction(function () use ($shift, $bill, $data, $idempotencyKey, $actor): array {
            $lockedShift = $this->lockShift($shift);
            $outletId = (int) $lockedShift->outlet_id;
            $outlet = $lockedShift->outlet;
            $group = $this->groups->lock((int) $bill->split_group_id);

            $lockedBill = OpenBill::query()
                ->where('outlet_id', $outletId)
                ->whereKey($bill->id)
                ->lockForUpdate()
                ->first();

            if ($lockedBill === null) {
                throw (new ModelNotFoundException)->setModel(OpenBill::class, [$bill->id]);
            }

            $this->assertNotEqualSplitShare($lockedBill);
            $this->groups->assertBillMatchesGroup($group, $lockedBill);

            $expectedVersion = (int) $data['expected_version'];
            $parts = (int) ($data['parts'] ?? 0);
            $rawReason = $data['reason'] ?? null;
            $reason = is_string($rawReason) && trim($rawReason) !== '' ? trim($rawReason) : null;

            $fingerprint = RequestFingerprint::make([
                'action' => 'equal_split',
                'open_bill_id' => (int) $lockedBill->id,
                'expected_version' => $expectedVersion,
                'parts' => $parts,
                'reason' => $reason,
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if ($existing->event_type !== OpenBillEvent::BILL_SPLIT_OUT
                    || ($existing->metadata['split_type'] ?? null) !== 'equal'
                    || ! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                $parentId = (int) $existing->open_bill_id;
                $shares = OpenBill::query()
                    ->where('equal_split_parent_bill_id', $parentId)
                    ->orderBy('equal_split_index')
                    ->orderBy('id')
                    ->get()
                    ->map(fn (OpenBill $share): OpenBill => $this->find((int) $share->id, $outletId))
                    ->all();
                $parent = $this->find($parentId, $outletId);

                return [
                    'source_bill' => $parent,
                    'parent_bill' => $parent,
                    'share_bills' => $shares,
                    'replayed' => true,
                ];
            }

            if (! $lockedBill->isOpen()) {
                throw OpenBillConflictException::notOpen();
            }

            $this->assertVersion($lockedBill, $expectedVersion);

            if ($parts < 2 || $parts > 20) {
                throw ValidationException::withMessages([
                    'parts' => ['The number of equal split parts must be between 2 and 20.'],
                ]);
            }

            $items = OpenBillItem::query()
                ->where('open_bill_id', $lockedBill->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($items->contains(fn (OpenBillItem $item): bool => $item->status === OpenBillItem::STATUS_DRAFT)) {
                throw OpenBillConflictException::hasDraftItems();
            }

            $fired = $items->where('status', OpenBillItem::STATUS_FIRED)->values();

            if ($fired->isEmpty()) {
                throw OpenBillConflictException::emptyBill();
            }

            $pricing = $this->priceBill($lockedBill);

            if (bccomp($pricing->grandTotal, (string) $parts, BcMath::MONEY_SCALE) < 0) {
                throw ValidationException::withMessages([
                    'parts' => ['The bill grand total is too small for the requested number of parts.'],
                ]);
            }

            $this->paymentIntents->assertOpenBillClear($lockedBill);

            $isPrinted = $lockedBill->bill_printed_at !== null;

            if ($reason !== null && mb_strlen($reason) > 255) {
                throw ValidationException::withMessages([
                    'reason' => ['The reason field must not be greater than 255 characters.'],
                ]);
            }

            if ($isPrinted && ($reason === null || mb_strlen($reason) < 5 || mb_strlen($reason) > 255)) {
                throw ValidationException::withMessages([
                    'reason' => ['The reason field is required and must be between 5 and 255 characters when splitting a printed bill.'],
                ]);
            }

            $approver = $isPrinted
                ? $this->supervisorFor(
                    $actor,
                    $data['approval_username'] ?? null,
                    $data['approval_pin'] ?? null,
                    $outletId,
                )
                : null;

            $allocations = $this->equalSplit->allocateComponents($lockedBill, $pricing, $parts);

            $lockedBill->update([
                'status' => OpenBill::STATUS_SPLIT,
                'equal_split_count' => $parts,
                'version' => (int) $lockedBill->version + 1,
                'proforma_needs_reprint' => $isPrinted ? true : (bool) $lockedBill->proforma_needs_reprint,
            ]);

            $shares = [];
            $shareIds = [];

            foreach ($allocations as $allocation) {
                $share = OpenBill::query()->create([
                    'outlet_id' => $outletId,
                    'dining_table_id' => $group->dining_table_id,
                    'split_group_id' => $group->id,
                    'equal_split_parent_bill_id' => $lockedBill->id,
                    'equal_split_index' => $allocation['index'],
                    'equal_split_count' => $parts,
                    'equal_split_allocated_subtotal' => $allocation['subtotal'],
                    'equal_split_allocated_service_charge' => $allocation['service_charge'],
                    'equal_split_allocated_item_tax' => $allocation['item_tax'],
                    'equal_split_allocated_service_charge_tax' => $allocation['service_charge_tax'],
                    'equal_split_allocated_tax' => $allocation['tax'],
                    'equal_split_allocated_rounding' => $allocation['rounding'],
                    'equal_split_allocated_grand_total' => $allocation['grand_total'],
                    'sales_channel_id' => $lockedBill->sales_channel_id,
                    'channel_code_snapshot' => $lockedBill->channel_code_snapshot,
                    'channel_name_snapshot' => $lockedBill->channel_name_snapshot,
                    'channel_type_snapshot' => $lockedBill->channel_type_snapshot,
                    'tax_percent_snapshot' => $lockedBill->tax_percent_snapshot,
                    'service_charge_percent_snapshot' => $lockedBill->service_charge_percent_snapshot,
                    'commission_percent_snapshot' => $lockedBill->commission_percent_snapshot,
                    'tax_inclusive_snapshot' => (bool) $lockedBill->tax_inclusive_snapshot,
                    'service_charge_taxable_snapshot' => (bool) $lockedBill->service_charge_taxable_snapshot,
                    'bill_number' => $this->nextBillNumber($outlet),
                    'guest_label' => $lockedBill->guest_label,
                    'status' => OpenBill::STATUS_OPEN,
                    'current_round_no' => (int) $lockedBill->current_round_no,
                    'bill_printed_at' => null,
                    'proforma_print_count' => 0,
                    'proforma_needs_reprint' => false,
                    'opened_by_user_id' => $actor->id,
                    'opened_by_shift_id' => $lockedShift->id,
                    'version' => 0,
                    'opened_at' => now(),
                ]);
                $shares[] = $share;
                $shareIds[] = (int) $share->id;
            }

            $metadata = [
                'split_type' => 'equal',
                'parent_bill_id' => (int) $lockedBill->id,
                'parent_bill_number' => $lockedBill->bill_number,
                'parts' => $parts,
                'share_bill_ids' => $shareIds,
                'allocations' => $allocations,
                'reason' => $reason,
                'approved_by_user_id' => $approver?->id,
            ];

            $this->recordEvent($lockedBill, OpenBillEvent::BILL_SPLIT_OUT, $actor, $approver, $reason, $metadata, $idempotencyKey, $fingerprint);

            foreach ($shares as $share) {
                $this->recordEvent($share, OpenBillEvent::BILL_SPLIT_IN, $actor, $approver, $reason, [
                    ...$metadata,
                    'share_bill_id' => (int) $share->id,
                    'share_index' => (int) $share->equal_split_index,
                ]);
            }

            return [
                'source_bill' => $this->find($lockedBill->id, $outletId),
                'parent_bill' => $this->find($lockedBill->id, $outletId),
                'share_bills' => array_map(fn (OpenBill $share): OpenBill => $this->find((int) $share->id, $outletId), $shares),
                'replayed' => false,
            ];
        });
    }

    public function moveGroup(
        CashierShift $shift,
        OpenBill $bill,
        ?int $targetTableId,
        int $expectedGroupVersion,
        int $expectedBillVersion,
        string $idempotencyKey,
        User $actor,
        ?string $reason = null,
    ): OpenBill {
        return DB::transaction(function () use ($shift, $bill, $targetTableId, $expectedGroupVersion, $expectedBillVersion, $idempotencyKey, $actor, $reason): OpenBill {
            $lockedShift = $this->lockShift($shift);
            $outletId = (int) $lockedShift->outlet_id;
            $tableIds = array_values(array_filter([$bill->dining_table_id, $targetTableId]));
            sort($tableIds, SORT_NUMERIC);

            if ($tableIds !== []) {
                DiningTable::query()->whereIn('id', $tableIds)->orderBy('id')->lockForUpdate()->get();
            }

            $group = $this->groups->lock((int) $bill->split_group_id);

            // Lock every bill in the group in ascending id order after the
            // group row, before validating the target or touching payment
            // intents (group move lock order contract).
            $groupBills = OpenBill::query()
                ->where('split_group_id', $group->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedBill = $groupBills->firstWhere('id', (int) $bill->id);

            if (! $lockedBill instanceof OpenBill || (int) $lockedBill->outlet_id !== $outletId) {
                throw (new ModelNotFoundException)->setModel(OpenBill::class, [$bill->id]);
            }

            $this->groups->assertBillMatchesGroup($group, $lockedBill);

            $fingerprint = RequestFingerprint::make([
                'action' => 'move_group',
                'group_id' => (int) $group->id,
                'bill_id' => (int) $lockedBill->id,
                'target_table_id' => $targetTableId,
                'expected_group_version' => $expectedGroupVersion,
                'expected_bill_version' => $expectedBillVersion,
                'reason' => $reason !== null ? trim($reason) : null,
                'actor_user_id' => (string) $actor->id,
            ]);

            $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw IdempotencyConflictException::keyReused();
                }

                return $this->find((int) $lockedBill->id, $outletId);
            }

            if (! $lockedBill->isOpen()) {
                throw OpenBillConflictException::notOpen();
            }

            $this->assertVersion($lockedBill, $expectedBillVersion);

            if ((int) $group->version !== $expectedGroupVersion) {
                throw ShiftVersionConflictException::make($expectedGroupVersion, (int) $group->version);
            }

            $openBills = $groupBills->where('status', OpenBill::STATUS_OPEN)->values();

            if ($openBills->isEmpty()) {
                throw OpenBillConflictException::notOpen();
            }

            $this->paymentIntents->assertOpenBillsClear($openBills);

            if ($targetTableId !== null) {
                $target = DiningTable::query()->where('outlet_id', $outletId)->find($targetTableId);

                if ($target === null || ! $target->is_active) {
                    throw ValidationException::withMessages([
                        'target_dining_table_id' => ['The target table is invalid.'],
                    ]);
                }

                if (OpenBill::query()->where('dining_table_id', $target->id)->where('status', OpenBill::STATUS_OPEN)->exists()
                    || $this->groups->hasActiveForTable((int) $target->id, (int) $group->id)) {
                    throw OpenBillConflictException::tableOccupied();
                }
            } elseif (! $this->settings($outletId)->allow_hold_without_table) {
                throw ValidationException::withMessages([
                    'target_dining_table_id' => ['A table is required for this outlet.'],
                ]);
            }

            $previous = $group->dining_table_id;
            $this->groups->moveToTable($group, $targetTableId);

            foreach ($openBills as $openBill) {
                $openBill->update([
                    'dining_table_id' => $targetTableId,
                    'version' => (int) $openBill->version + 1,
                ]);
            }

            $metadata = [
                'group_move' => true,
                'group_id' => (int) $group->id,
                'from_table_id' => $previous,
                'to_table_id' => $targetTableId,
                'moved_bill_ids' => $openBills->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'primary_bill_id' => (int) $lockedBill->id,
                'reason' => $reason !== null ? trim($reason) : null,
            ];

            $this->recordEvent($lockedBill, OpenBillEvent::TABLE_MOVED, $actor, null, $reason, $metadata, $idempotencyKey, $fingerprint);

            foreach ($openBills as $openBill) {
                if ((int) $openBill->id === (int) $lockedBill->id) {
                    continue;
                }

                $this->recordEvent($openBill, OpenBillEvent::TABLE_MOVED, $actor, null, $reason, $metadata);
            }

            $this->kds->updateTableLabelsForOpenBills(
                $openBills->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                $targetTableId,
                $actor,
            );

            return $this->find((int) $lockedBill->id, $outletId);
        });
    }

    private function cancelEqualSplitShare(
        OpenBill $bill,
        int $expectedVersion,
        string $reason,
        string $idempotencyKey,
        User $actor,
        ?string $approvalUsername,
        ?string $approvalPin,
        bool $force,
    ): OpenBill {
        $outletId = (int) $bill->outlet_id;
        $parent = OpenBill::query()->whereKey((int) $bill->equal_split_parent_bill_id)->lockForUpdate()->firstOrFail();
        $shares = OpenBill::query()->where('equal_split_parent_bill_id', $parent->id)->orderBy('id')->lockForUpdate()->get();
        $current = $shares->firstWhere('id', (int) $bill->id);

        if (! $current instanceof OpenBill || ! $current->isOpen()) {
            throw OpenBillConflictException::notOpen();
        }

        $fingerprint = RequestFingerprint::make([
            'action' => $force ? 'force_cancel_equal_split' : 'cancel_equal_split',
            'open_bill_id' => (int) $current->id,
            'expected_version' => $expectedVersion,
            'reason' => trim($reason),
            'actor_user_id' => (string) $actor->id,
        ]);

        $existing = OpenBillEvent::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            if (! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                throw IdempotencyConflictException::keyReused();
            }

            return $this->find((int) $current->id, $outletId);
        }

        if ((int) $current->version !== $expectedVersion) {
            throw ShiftVersionConflictException::make($expectedVersion, (int) $current->version);
        }

        if ($shares->contains(fn (OpenBill $share): bool => $share->status === OpenBill::STATUS_SETTLED || $share->settled_order_id !== null)) {
            throw OpenBillConflictException::equalSplitPartiallySettled();
        }

        $openShares = $shares->where('status', OpenBill::STATUS_OPEN)->values();
        $this->paymentIntents->assertOpenBillsClear($openShares);

        $hasFired = OpenBillItem::query()
            ->where('open_bill_id', $parent->id)
            ->whereIn('status', [OpenBillItem::STATUS_FIRED, OpenBillItem::STATUS_VOIDED])
            ->exists();

        $approver = ! $force && ($hasFired || $parent->bill_printed_at !== null)
            ? $this->supervisorFor($actor, $approvalUsername, $approvalPin, $outletId)
            : null;
        $now = now();
        $eventType = $force ? OpenBillEvent::BILL_FORCE_CANCELLED : OpenBillEvent::BILL_CANCELLED;

        foreach ($openShares as $index => $share) {
            $share->update([
                'status' => OpenBill::STATUS_CANCELLED,
                'cancelled_by_user_id' => $actor->id,
                'cancelled_approved_by_user_id' => $approver?->id,
                'cancelled_reason' => trim($reason),
                'cancelled_at' => $now,
                'version' => (int) $share->version + 1,
            ]);

            $this->recordEvent(
                $share,
                $eventType,
                $actor,
                $approver,
                trim($reason),
                [
                    'equal_split_parent_bill_id' => (int) $parent->id,
                    'cancelled_share_ids' => $openShares->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                ],
                $index === 0 ? $idempotencyKey : null,
                $index === 0 ? $fingerprint : null,
            );
        }

        $this->reservations->releaseForBill(
            $parent,
            $force ? OpenBillItemMaterial::RELEASE_BILL_FORCE_CANCELLED : OpenBillItemMaterial::RELEASE_BILL_CANCELLED,
        );
        $this->groups->closeIfNoOpenBills((int) $parent->split_group_id);

        return $this->find((int) $current->id, $outletId);
    }

    private function assertNotEqualSplitShare(OpenBill $bill): void
    {
        if ($bill->equal_split_parent_bill_id !== null) {
            throw OpenBillConflictException::cannotModifyEqualSplitShare();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{item_id: int, qty: ?int}>
     */
    private function normalizeSplitSpecs(array $data): array
    {
        $map = [];

        foreach ((array) ($data['items'] ?? []) as $index => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages(["items.{$index}" => ['Each split item must be an object.']]);
            }

            $id = (int) ($row['open_bill_item_id'] ?? $row['item_id'] ?? $row['id'] ?? 0);

            if ($id < 1) {
                throw ValidationException::withMessages(["items.{$index}.open_bill_item_id" => ['The split item id is required.']]);
            }

            if (array_key_exists($id, $map)) {
                throw ValidationException::withMessages(['items' => ['Select unique items to split.']]);
            }

            $rawQty = $row['qty'] ?? null;
            $qty = null;

            if ($rawQty !== null && $rawQty !== '') {
                if (filter_var($rawQty, FILTER_VALIDATE_INT) === false) {
                    throw ValidationException::withMessages(["items.{$index}.qty" => ['The split quantity must be an integer.']]);
                }

                $qty = (int) $rawQty;
            }

            $map[$id] = $qty;
        }

        foreach ((array) ($data['item_ids'] ?? []) as $idRaw) {
            $id = (int) $idRaw;

            if ($id < 1) {
                continue;
            }

            if (array_key_exists($id, $map)) {
                throw ValidationException::withMessages(['item_ids' => ['Select unique items to split.']]);
            }

            $map[$id] = null;
        }

        if ($map === []) {
            throw ValidationException::withMessages([
                'item_ids' => ['Select at least one unique item to split.'],
            ]);
        }

        ksort($map, SORT_NUMERIC);
        $specs = [];

        foreach ($map as $id => $qty) {
            $specs[] = ['item_id' => (int) $id, 'qty' => $qty];
        }

        return $specs;
    }

    private function cloneSplitItem(OpenBillItem $source, int $billId, int $quantity, int $splitFromItemId): OpenBillItem
    {
        $unitCombined = bcadd((string) $source->unit_price_snapshot, (string) $source->modifiers_unit_total_snapshot, BcMath::SCALE);
        $lineSubtotal = BcMath::round(bcmul($unitCombined, (string) $quantity, BcMath::SCALE), BcMath::MONEY_SCALE);

        return OpenBillItem::query()->create([
            'open_bill_id' => $billId,
            'origin_bill_id' => (int) ($source->origin_bill_id ?: $source->open_bill_id),
            'split_from_item_id' => $splitFromItemId,
            'product_id' => $source->product_id,
            'product_variant_id' => $source->product_variant_id,
            'product_name_snapshot' => $source->product_name_snapshot,
            'variant_name_snapshot' => $source->variant_name_snapshot,
            'sku_snapshot' => $source->sku_snapshot,
            'quantity' => $quantity,
            'unit_price_snapshot' => $source->unit_price_snapshot,
            'modifiers_unit_total_snapshot' => $source->modifiers_unit_total_snapshot,
            'line_subtotal_snapshot' => $lineSubtotal,
            'notes' => $source->notes,
            'status' => OpenBillItem::STATUS_FIRED,
            'round_no' => $source->round_no,
            'fired_at' => $source->fired_at,
            'fired_by_user_id' => $source->fired_by_user_id,
        ]);
    }

    private function cloneSplitModifiers(int $sourceItemId, OpenBillItem $target): void
    {
        $modifiers = OpenBillItemModifier::query()
            ->where('open_bill_item_id', $sourceItemId)
            ->orderBy('id')
            ->get();

        foreach ($modifiers as $modifier) {
            OpenBillItemModifier::query()->create([
                'open_bill_item_id' => $target->id,
                'modifier_group_id' => $modifier->modifier_group_id,
                'modifier_option_id' => $modifier->modifier_option_id,
                'group_name_snapshot' => $modifier->group_name_snapshot,
                'option_name_snapshot' => $modifier->option_name_snapshot,
                'price_delta_snapshot' => $modifier->price_delta_snapshot,
            ]);
        }
    }

    private function splitItemReservations(
        OpenBillItem $source,
        OpenBillItem $remainderItem,
        OpenBillItem $movedItem,
    ): void {
        $originalQty = (string) (int) $source->quantity;
        $movedQty = (string) (int) $movedItem->quantity;

        $rows = OpenBillItemMaterial::query()
            ->where('open_bill_item_id', $source->id)
            ->whereNull('released_at')
            ->orderBy('raw_material_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $reserved = BcMath::round((string) $row->reserved_qty);
            $movedReserved = bccomp($reserved, '0', BcMath::STORAGE_SCALE) > 0
                ? bcdiv(bcmul($reserved, $movedQty, BcMath::SCALE), $originalQty, BcMath::STORAGE_SCALE)
                : '0.0000';
            $movedReserved = BcMath::round($movedReserved);
            $remainderReserved = BcMath::round(bcsub($reserved, $movedReserved, BcMath::SCALE));

            if (bccomp($movedReserved, $reserved, BcMath::STORAGE_SCALE) > 0) {
                $movedReserved = $reserved;
                $remainderReserved = '0.0000';
            }

            $row->update([
                'released_at' => now(),
                'release_reason' => OpenBillItemMaterial::RELEASE_ITEM_SPLIT,
            ]);

            if (bccomp($movedReserved, '0', BcMath::STORAGE_SCALE) > 0) {
                OpenBillItemMaterial::query()->create([
                    'open_bill_item_id' => $movedItem->id,
                    'outlet_id' => $row->outlet_id,
                    'raw_material_id' => $row->raw_material_id,
                    'reserved_qty' => $movedReserved,
                    'released_at' => null,
                    'release_reason' => null,
                ]);
            }

            if (bccomp($remainderReserved, '0', BcMath::STORAGE_SCALE) > 0) {
                OpenBillItemMaterial::query()->create([
                    'open_bill_item_id' => $remainderItem->id,
                    'outlet_id' => $row->outlet_id,
                    'raw_material_id' => $row->raw_material_id,
                    'reserved_qty' => $remainderReserved,
                    'released_at' => null,
                    'release_reason' => null,
                ]);
            }
        }
    }

    private function supervisorFor(User $actor, ?string $username, ?string $pin, int $outletId, bool $force = false): ?User
    {
        if ($actor->roleValue() !== 'cashier' && ! $force) {
            return null;
        }

        return $this->supervisorPins->verify($username, $pin, $outletId);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function recordEvent(
        OpenBill $bill,
        string $type,
        User $actor,
        ?User $approvedBy = null,
        ?string $reason = null,
        array $metadata = [],
        ?string $idempotencyKey = null,
        ?string $fingerprint = null,
    ): OpenBillEvent {
        return OpenBillEvent::query()->create([
            'outlet_id' => $bill->outlet_id,
            'open_bill_id' => $bill->id,
            'event_type' => $type,
            'actor_user_id' => $actor->id,
            'approved_by_user_id' => $approvedBy?->id,
            'reason' => $reason,
            'metadata' => $metadata === [] ? null : $metadata,
            'idempotency_key' => $idempotencyKey,
            'request_fingerprint' => $fingerprint,
            'occurred_at' => now(),
        ]);
    }
}
