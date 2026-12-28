<?php

declare(strict_types=1);

namespace App\Services\Kds;

use App\Exceptions\KdsConflictException;
use App\Models\DiningTable;
use App\Models\KdsStation;
use App\Models\KdsStationRoute;
use App\Models\KdsTicket;
use App\Models\KdsTicketEvent;
use App\Models\KdsTicketItem;
use App\Models\KdsTicketItemVoid;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintStationRoute;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * KDS ticket lifecycle, lifecycle hooks and zero-money read projections
 * (PRD-SR-KDS-001 v1.1).
 *
 * Lock order for KDS mutations: kds_tickets (id ASC) -> kds_ticket_items
 * (id ASC). Never locks raw_materials, outlet_ingredients, open_bills or
 * orders for write.
 */
final class KdsTicketService
{
    /**
     * Create one ticket per resolved station for a newly fired Open Bill round.
     *
     * @return list<KdsTicket>
     */
    public function createTicketsForOpenBillRound(OpenBill $bill, int $roundNo, User $actor): array
    {
        $items = OpenBillItem::query()
            ->where('open_bill_id', $bill->id)
            ->where('status', OpenBillItem::STATUS_FIRED)
            ->where('round_no', $roundNo)
            ->with('modifiers')
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        $outletId = (int) $bill->outlet_id;
        $resolver = $this->buildRoutingContext($outletId);

        if ($resolver === null) {
            return [];
        }

        $productIds = $items
            ->map(static fn (OpenBillItem $item): int => (int) $item->product_id)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $categories = $this->productCategoryMap($productIds);

        $groups = [];
        foreach ($items as $item) {
            $productId = (int) $item->product_id;
            $categoryId = $categories[$productId] ?? null;
            $station = $this->resolveStation($resolver, $productId > 0 ? $productId : null, $categoryId);

            if (! $station instanceof KdsStation) {
                continue;
            }

            $groups[$station->id]['station'] = $station;
            $groups[$station->id]['items'][] = $item;
        }

        if ($groups === []) {
            return [];
        }

        ksort($groups, SORT_NUMERIC);
        $diningTable = $bill->diningTable;
        $tableLabel = $diningTable instanceof DiningTable
            ? ($diningTable->name ?? $diningTable->code)
            : null;
        $sourceGroupKey = "open_bill:{$bill->id}:r:{$roundNo}";
        $ticketNumber = mb_substr((string) $bill->bill_number, 0, 40);
        $created = [];

        foreach ($groups as $stationId => $group) {
            /** @var KdsStation $station */
            $station = $group['station'];
            /** @var list<OpenBillItem> $groupItems */
            $groupItems = $group['items'];
            $key = "open_bill:{$bill->id}:r:{$roundNo}:st:{$stationId}";

            if (KdsTicket::query()->where('idempotency_key', $key)->exists()) {
                continue;
            }

            $ticket = KdsTicket::query()->create([
                'outlet_id' => $outletId,
                'station_id' => $station->id,
                'idempotency_key' => $key,
                'source_group_key' => $sourceGroupKey,
                'source_type' => KdsTicket::SOURCE_OPEN_BILL_ROUND,
                'is_self_order' => collect($groupItems)->contains(fn (OpenBillItem $item): bool => $item->self_order_request_id !== null),
                'open_bill_id' => $bill->id,
                'order_id' => null,
                'round_no' => $roundNo,
                'ticket_number' => $ticketNumber,
                'table_label' => $tableLabel !== null ? mb_substr((string) $tableLabel, 0, 80) : null,
                'guest_label' => $bill->guest_label !== null ? mb_substr((string) $bill->guest_label, 0, 80) : null,
                'channel_name' => mb_substr((string) $bill->channel_name_snapshot, 0, 60),
                'status' => KdsTicket::STATUS_NEW,
                'version' => 1,
            ]);

            foreach ($groupItems as $item) {
                $this->createTicketItem($ticket, [
                    'open_bill_item_id' => $item->id,
                    'order_item_id' => null,
                    'product_name_snapshot' => $item->product_name_snapshot,
                    'variant_snapshot' => $item->variant_name_snapshot,
                    'modifiers_snapshot' => $item->modifiers->map(fn ($modifier): array => [
                        'name' => (string) $modifier->option_name_snapshot,
                        'quantity' => 1,
                    ])->values()->all(),
                    'quantity' => (int) $item->quantity,
                    'notes' => $item->notes,
                ]);
            }

            $this->recordEvent($ticket, KdsTicketEvent::EVENT_TICKET_CREATED, $actor, [
                'source_type' => KdsTicket::SOURCE_OPEN_BILL_ROUND,
                'round_no' => $roundNo,
                'item_ids' => array_map(static fn (OpenBillItem $item): int => (int) $item->id, $groupItems),
            ]);

            $created[] = $ticket;
        }

        return $created;
    }

    /**
     * Create one ticket per resolved station for a completed direct order.
     * Open Bill settlements and equal-split shares are deliberately ignored.
     *
     * @return list<KdsTicket>
     */
    public function createTicketsForDirectOrder(Order $order, User $actor): array
    {
        if ($order->status !== Order::STATUS_COMPLETED) {
            return [];
        }

        if (OpenBill::query()->where('settled_order_id', $order->id)->exists()) {
            return [];
        }

        if ($order->getAttribute('equal_split_parent_bill_id') !== null) {
            return [];
        }

        $items = OrderItem::query()
            ->where('order_id', $order->id)
            ->where('is_equal_split_synthetic', false)
            ->with('modifiers')
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        $outletId = (int) $order->outlet_id;
        $resolver = $this->buildRoutingContext($outletId);

        if ($resolver === null) {
            return [];
        }

        $variantProductIds = ProductVariant::query()
            ->whereIn('id', $items->pluck('product_variant_id')->filter()->unique()->values()->all())
            ->pluck('product_id', 'id')
            ->all();
        $productIds = $items->map(function (OrderItem $item) use ($variantProductIds): ?int {
            if ($item->product_id !== null) {
                return (int) $item->product_id;
            }

            $variantId = $item->product_variant_id;
            $mapped = $variantId !== null ? ($variantProductIds[(int) $variantId] ?? null) : null;

            return $mapped !== null ? (int) $mapped : null;
        })->filter()->unique()->values()->all();
        $categories = $this->productCategoryMap($productIds);

        $groups = [];
        foreach ($items as $item) {
            $productId = $item->product_id !== null
                ? (int) $item->product_id
                : ($variantProductIds[(int) $item->product_variant_id] ?? null);
            $categoryId = $productId !== null ? ($categories[(int) $productId] ?? null) : null;
            $station = $this->resolveStation($resolver, $productId !== null ? (int) $productId : null, $categoryId);

            if (! $station instanceof KdsStation) {
                continue;
            }

            $groups[$station->id]['station'] = $station;
            $groups[$station->id]['items'][] = $item;
        }

        if ($groups === []) {
            return [];
        }

        ksort($groups, SORT_NUMERIC);
        $sourceGroupKey = "order:{$order->id}";
        $ticketNumber = mb_substr((string) $order->order_number, 0, 40);
        $created = [];

        foreach ($groups as $stationId => $group) {
            /** @var KdsStation $station */
            $station = $group['station'];
            /** @var list<OrderItem> $groupItems */
            $groupItems = $group['items'];
            $key = "order:{$order->id}:st:{$stationId}";

            if (KdsTicket::query()->where('idempotency_key', $key)->exists()) {
                continue;
            }

            $ticket = KdsTicket::query()->create([
                'outlet_id' => $outletId,
                'station_id' => $station->id,
                'idempotency_key' => $key,
                'source_group_key' => $sourceGroupKey,
                'source_type' => KdsTicket::SOURCE_DIRECT_ORDER,
                'open_bill_id' => null,
                'order_id' => $order->id,
                'round_no' => null,
                'ticket_number' => $ticketNumber,
                'table_label' => null,
                'guest_label' => null,
                'channel_name' => mb_substr((string) $order->channel_name_snapshot, 0, 60),
                'status' => KdsTicket::STATUS_NEW,
                'version' => 1,
            ]);

            foreach ($groupItems as $item) {
                $this->createTicketItem($ticket, [
                    'open_bill_item_id' => null,
                    'order_item_id' => $item->id,
                    'product_name_snapshot' => $item->product_name_snapshot,
                    'variant_snapshot' => $item->variant_name_snapshot,
                    'modifiers_snapshot' => $item->modifiers->map(fn ($modifier): array => [
                        'name' => (string) $modifier->option_name_snapshot,
                        'quantity' => 1,
                    ])->values()->all(),
                    'quantity' => (int) $item->quantity,
                    'notes' => $item->notes,
                ]);
            }

            $this->recordEvent($ticket, KdsTicketEvent::EVENT_TICKET_CREATED, $actor, [
                'source_type' => KdsTicket::SOURCE_DIRECT_ORDER,
                'item_ids' => array_map(static fn (OrderItem $item): int => (int) $item->id, $groupItems),
            ]);

            $created[] = $ticket;
        }

        return $created;
    }

    /**
     * Notify KDS when a fired Open Bill line is voided. Split-bill children
     * are traced back to the original root line through split_from_item_id.
     */
    public function notifyOpenBillItemVoided(OpenBillItem $item, string $reason, User $actor): void
    {
        $rootItemId = $this->resolveRootOpenBillItemId((int) $item->id);

        if ($rootItemId === null) {
            return;
        }

        $candidates = KdsTicketItem::query()
            ->where('open_bill_item_id', $rootItemId)
            ->get();

        if ($candidates->isEmpty()) {
            return;
        }

        $ticketIds = $candidates->pluck('kds_ticket_id')->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
        $tickets = KdsTicket::query()
            ->whereIn('id', $ticketIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        $activeTickets = $tickets->filter(fn (KdsTicket $ticket): bool => in_array($ticket->status, KdsTicket::ACTIVE_STATUSES, true));

        if ($activeTickets->isEmpty()) {
            return;
        }

        $kdsItems = KdsTicketItem::query()
            ->whereIn('kds_ticket_id', $activeTickets->keys()->all())
            ->where('open_bill_item_id', $rootItemId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($kdsItems as $kdsItem) {
            /** @var KdsTicket $ticket */
            $ticket = $activeTickets->get($kdsItem->kds_ticket_id);
            $this->applyVoid(
                $ticket,
                $kdsItem,
                "open_bill_item:{$item->id}",
                (int) $item->quantity,
                $reason,
                $actor,
                ['open_bill_item_id' => $item->id, 'root_open_bill_item_id' => $rootItemId],
            );
        }
    }

    /**
     * Mark every active (not bumped/cancelled) ticket item for a cancelled
     * Open Bill as voided and awaiting acknowledgment.
     */
    public function markOpenBillCancelled(OpenBill $bill, string $reason, User $actor): void
    {
        $this->markTicketsVoided(
            KdsTicket::query()->where('outlet_id', $bill->outlet_id)->where('open_bill_id', $bill->id),
            "open_bill_cancel:{$bill->id}",
            $reason,
            $actor,
        );
    }

    /**
     * Mark active ticket items of a fully voided direct order as voided.
     */
    public function markDirectOrderVoided(Order $order, string $reason, User $actor): void
    {
        $this->markTicketsVoided(
            KdsTicket::query()->where('outlet_id', $order->outlet_id)->where('order_id', $order->id),
            "order_void:{$order->id}",
            $reason,
            $actor,
        );
    }

    /**
     * @param  list<int>  $billIds
     */
    public function updateTableLabelsForOpenBills(array $billIds, ?int $targetTableId, User $actor): void
    {
        if ($billIds === []) {
            return;
        }

        $targetLabel = null;
        if ($targetTableId !== null) {
            $table = DiningTable::query()->find($targetTableId);
            $targetLabel = $table->name ?? $table->code;
        }

        $tickets = KdsTicket::query()
            ->whereIn('open_bill_id', $billIds)
            ->whereIn('status', KdsTicket::ACTIVE_STATUSES)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($tickets as $ticket) {
            $previous = $ticket->table_label;
            $next = $targetLabel !== null ? mb_substr((string) $targetLabel, 0, 80) : null;

            if ($previous === $next) {
                continue;
            }

            $ticket->update([
                'table_label' => $next,
                'version' => (int) $ticket->version + 1,
            ]);

            $this->recordEvent($ticket, KdsTicketEvent::EVENT_TABLE_UPDATED, $actor, [
                'from_table_label' => $previous,
                'to_table_label' => $next,
                'to_table_id' => $targetTableId,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{server_time:string, full_sync:bool, tickets:EloquentCollection<int, KdsTicket>, removed_ticket_ids:list<int>, all_day_counts:list<array<string, mixed>>}
     */
    public function tickets(int $outletId, array $filters = []): array
    {
        $scope = (string) ($filters['scope'] ?? 'active');

        if (! in_array($scope, ['active', 'history'], true)) {
            throw ValidationException::withMessages(['scope' => ['The scope must be active or history.']]);
        }

        $statuses = $scope === 'active' ? KdsTicket::ACTIVE_STATUSES : KdsTicket::HISTORY_STATUSES;
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 100)));
        $stationId = isset($filters['station_id']) && $filters['station_id'] !== ''
            ? (int) $filters['station_id']
            : null;

        if ($stationId !== null) {
            $this->assertStationInOutlet($outletId, $stationId);
        }

        $updatedAfter = $filters['updated_after'] ?? null;
        $since = null;

        if (is_string($updatedAfter) && trim($updatedAfter) !== '') {
            try {
                $since = Carbon::parse($updatedAfter)->utc();
            } catch (Throwable) {
                throw ValidationException::withMessages(['updated_after' => ['The updated_after value must be an ISO 8601 timestamp.']]);
            }
        }

        $query = KdsTicket::query()
            ->where('outlet_id', $outletId)
            ->when($stationId !== null, fn ($q) => $q->where('station_id', $stationId))
            ->with(['station', 'items' => fn ($items) => $items->orderBy('id')]);

        if ($since === null) {
            $tickets = (clone $query)
                ->whereIn('status', $statuses)
                ->when(
                    $scope === 'history',
                    fn ($q) => $q->orderByDesc('updated_at')->orderByDesc('id'),
                    fn ($q) => $q->orderBy('created_at')->orderBy('id'),
                )
                ->limit($limit)
                ->get();
            $removedIds = [];
        } else {
            $tickets = (clone $query)
                ->where('updated_at', '>=', $since)
                ->whereIn('status', $statuses)
                ->orderBy('updated_at')
                ->orderBy('id')
                ->limit($limit)
                ->get();
            $removedIds = KdsTicket::query()
                ->where('outlet_id', $outletId)
                ->when($stationId !== null, fn ($q) => $q->where('station_id', $stationId))
                ->where('updated_at', '>=', $since)
                ->whereNotIn('status', $statuses)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();
        }

        return [
            'server_time' => $this->serverTime(),
            'full_sync' => $since === null,
            'tickets' => $tickets,
            'removed_ticket_ids' => $removedIds,
            'all_day_counts' => $this->allDayCounts($outletId),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{server_time:string, groups:list<array<string, mixed>>}
     */
    public function expo(int $outletId, array $filters = []): array
    {
        $scope = (string) ($filters['scope'] ?? 'active');

        if (! in_array($scope, ['active', 'history'], true)) {
            throw ValidationException::withMessages(['scope' => ['The scope must be active or history.']]);
        }

        $statuses = $scope === 'active' ? KdsTicket::ACTIVE_STATUSES : KdsTicket::HISTORY_STATUSES;
        $tickets = KdsTicket::query()
            ->where('outlet_id', $outletId)
            ->whereIn('status', $statuses)
            ->with(['station', 'items' => fn ($items) => $items->orderBy('id')])
            ->orderBy('source_group_key')
            ->orderBy('id')
            ->get();

        $groups = [];
        foreach ($tickets->groupBy('source_group_key') as $sourceGroupKey => $groupTickets) {
            $first = $groupTickets->first();
            $stations = [];
            $hasPending = false;
            $latestNumber = null;
            $groupStatuses = $groupTickets->pluck('status')->all();

            foreach ($groupTickets as $ticket) {
                $pending = $ticket->items->contains(fn (KdsTicketItem $item): bool => $item->hasPendingVoid());
                $hasPending = $hasPending || $pending;
                $activeItems = $ticket->items->filter(fn (KdsTicketItem $item): bool => $item->status !== KdsTicketItem::STATUS_CANCELLED);
                $readyCount = $activeItems->where('status', KdsTicketItem::STATUS_READY)->count();

                $stations[] = [
                    'station_id' => (int) $ticket->station_id,
                    'station_name' => $ticket->station?->name,
                    'role' => $ticket->station?->role,
                    'ticket_id' => (int) $ticket->id,
                    'status' => $ticket->status,
                    'ticket_version' => (int) $ticket->version,
                    'item_count' => $activeItems->count(),
                    'ready_count' => $readyCount,
                    'has_void_pending_ack' => $pending,
                ];
                $latestNumber = $ticket->ticket_number ?? $latestNumber;
            }

            if ($scope === 'active') {
                if ($groupStatuses !== [] && collect($groupStatuses)->every(fn (string $status): bool => $status === KdsTicket::STATUS_READY)) {
                    $overallStatus = KdsTicket::STATUS_READY;
                } elseif (collect($groupStatuses)->contains(fn (string $status): bool => in_array($status, [KdsTicket::STATUS_IN_PROGRESS, KdsTicket::STATUS_READY], true))) {
                    $overallStatus = KdsTicket::STATUS_IN_PROGRESS;
                } else {
                    $overallStatus = KdsTicket::STATUS_NEW;
                }
            } else {
                $overallStatus = collect($groupStatuses)->every(fn (string $status): bool => $status === KdsTicket::STATUS_CANCELLED)
                    ? KdsTicket::STATUS_CANCELLED
                    : KdsTicket::STATUS_BUMPED;
            }

            if ($hasPending) {
                $overallStatus = 'void_pending_ack';
            }

            $groups[] = [
                'source_group_key' => (string) $sourceGroupKey,
                'source_type' => $first->source_type,
                'open_bill_id' => $first->open_bill_id !== null ? (int) $first->open_bill_id : null,
                'order_id' => $first->order_id !== null ? (int) $first->order_id : null,
                'round_no' => $first->round_no !== null ? (int) $first->round_no : null,
                'table_label' => $groupTickets->pluck('table_label')->first(fn ($label): bool => $label !== null),
                'guest_label' => $groupTickets->pluck('guest_label')->first(fn ($label): bool => $label !== null),
                'channel_name' => $first->channel_name,
                'latest_ticket_number' => $latestNumber,
                'overall_status' => $overallStatus,
                'has_void_pending_ack' => $hasPending,
                'stations' => $stations,
                'tickets' => $groupTickets->values(),
            ];
        }

        return [
            'server_time' => $this->serverTime(),
            'groups' => $groups,
        ];
    }

    public function updateItemStatus(
        KdsTicket $ticket,
        int $itemId,
        string $status,
        int $expectedVersion,
        User $actor,
    ): KdsTicket {
        if (! in_array($status, [KdsTicketItem::STATUS_IN_PROGRESS, KdsTicketItem::STATUS_READY], true)) {
            throw ValidationException::withMessages(['status' => ['The item status must be in_progress or ready.']]);
        }

        return DB::transaction(function () use ($ticket, $itemId, $status, $expectedVersion, $actor): KdsTicket {
            [$locked, $items] = $this->lockTicketAndItems((int) $ticket->id);
            $this->assertExpectedVersion($locked, $expectedVersion);
            $this->assertTicketActive($locked);

            /** @var KdsTicketItem|null $item */
            $item = $items->firstWhere('id', $itemId);

            if (! $item instanceof KdsTicketItem) {
                throw (new ModelNotFoundException)->setModel(KdsTicketItem::class, [$itemId]);
            }

            if ($item->status === KdsTicketItem::STATUS_CANCELLED) {
                throw KdsConflictException::invalidState('Cancelled items cannot change cooking status.');
            }

            if ($item->status === $status) {
                return $this->loadTicket((int) $locked->id);
            }

            $allowed = $item->status === KdsTicketItem::STATUS_NEW
                ? [KdsTicketItem::STATUS_IN_PROGRESS, KdsTicketItem::STATUS_READY]
                : [KdsTicketItem::STATUS_READY];

            if (! in_array($status, $allowed, true)) {
                throw KdsConflictException::invalidState("Item cannot transition from {$item->status} to {$status}.");
            }

            $now = now();
            $updates = ['status' => $status];

            if ($status === KdsTicketItem::STATUS_IN_PROGRESS) {
                $updates['started_at'] = $item->started_at ?? $now;
            } else {
                $updates['started_at'] = $item->started_at ?? $now;
                $updates['ready_at'] = $now;
            }

            $item->update($updates);
            $this->refreshTicketStatus($locked, $items->map(fn (KdsTicketItem $row): KdsTicketItem => $row->id === $item->id ? $item : $row), $actor);
            $this->recordEvent(
                $locked,
                $status === KdsTicketItem::STATUS_READY ? KdsTicketEvent::EVENT_ITEM_READY : KdsTicketEvent::EVENT_ITEM_STARTED,
                $actor,
                ['item_id' => (int) $item->id, 'status' => $status],
            );

            return $this->loadTicket((int) $locked->id);
        });
    }

    public function ticketAction(KdsTicket $ticket, string $action, int $expectedVersion, User $actor): KdsTicket
    {
        if (! in_array($action, ['start_all', 'ready_all', 'bump', 'recall'], true)) {
            throw ValidationException::withMessages(['action' => ['The action must be start_all, ready_all, bump or recall.']]);
        }

        return DB::transaction(function () use ($ticket, $action, $expectedVersion, $actor): KdsTicket {
            [$locked, $items] = $this->lockTicketAndItems((int) $ticket->id);

            // A pending void takes precedence over version staleness for bump
            // so a concurrent void winner always returns void_ack_required.
            if ($action === 'bump' && $items->contains(fn (KdsTicketItem $item): bool => $item->hasPendingVoid())) {
                throw KdsConflictException::voidAckRequired();
            }

            $this->assertExpectedVersion($locked, $expectedVersion);

            if ($action === 'recall') {
                return $this->recallTicket($locked, $items, $actor);
            }

            $this->assertTicketActive($locked);

            if ($action === 'start_all') {
                $now = now();
                $changedIds = [];
                foreach ($items as $item) {
                    if ($item->status === KdsTicketItem::STATUS_NEW) {
                        $item->update([
                            'status' => KdsTicketItem::STATUS_IN_PROGRESS,
                            'started_at' => $item->started_at ?? $now,
                        ]);
                        $changedIds[] = (int) $item->id;
                    }
                }

                if ($changedIds === []) {
                    return $this->loadTicket((int) $locked->id);
                }

                $locked->started_at = $locked->started_at ?? $now;
                $this->refreshTicketStatus($locked, $items, $actor);
                $this->recordEvent($locked, KdsTicketEvent::EVENT_TICKET_STARTED, $actor, ['item_ids' => $changedIds]);

                return $this->loadTicket((int) $locked->id);
            }

            if ($action === 'ready_all') {
                $activeItems = $items->filter(fn (KdsTicketItem $item): bool => $item->status !== KdsTicketItem::STATUS_CANCELLED);

                if ($activeItems->isEmpty()) {
                    throw KdsConflictException::invalidState('There are no active items to mark ready.');
                }

                $now = now();
                $changedIds = [];
                foreach ($activeItems as $item) {
                    if ($item->status !== KdsTicketItem::STATUS_READY) {
                        $item->update([
                            'status' => KdsTicketItem::STATUS_READY,
                            'started_at' => $item->started_at ?? $now,
                            'ready_at' => $now,
                        ]);
                        $changedIds[] = (int) $item->id;
                    }
                }

                if ($changedIds === []) {
                    return $this->loadTicket((int) $locked->id);
                }

                $locked->started_at = $locked->started_at ?? $now;
                $locked->ready_at = $now;
                $locked->status = KdsTicket::STATUS_READY;
                $locked->version = (int) $locked->version + 1;
                $locked->save();
                $this->recordEvent($locked, KdsTicketEvent::EVENT_TICKET_READY, $actor, ['item_ids' => $changedIds]);

                return $this->loadTicket((int) $locked->id);
            }

            // bump
            $pendingVoid = $items->contains(fn (KdsTicketItem $item): bool => $item->hasPendingVoid());

            if ($pendingVoid) {
                throw KdsConflictException::voidAckRequired();
            }

            $activeItems = $items->filter(fn (KdsTicketItem $item): bool => $item->status !== KdsTicketItem::STATUS_CANCELLED);

            if ($activeItems->isEmpty() || $activeItems->contains(fn (KdsTicketItem $item): bool => $item->status !== KdsTicketItem::STATUS_READY)) {
                throw KdsConflictException::itemsNotReady();
            }

            $locked->update([
                'status' => KdsTicket::STATUS_BUMPED,
                'bumped_at' => now(),
                'bumped_by' => $actor->id,
                'version' => (int) $locked->version + 1,
            ]);
            $this->recordEvent($locked, KdsTicketEvent::EVENT_TICKET_BUMPED, $actor, [
                'item_ids' => $activeItems->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            ]);

            return $this->loadTicket((int) $locked->id);
        });
    }

    public function ackVoid(KdsTicket $ticket, int $itemId, int $expectedVersion, User $actor): KdsTicket
    {
        return DB::transaction(function () use ($ticket, $itemId, $expectedVersion, $actor): KdsTicket {
            [$locked, $items] = $this->lockTicketAndItems((int) $ticket->id);
            $this->assertExpectedVersion($locked, $expectedVersion);
            $this->assertTicketActive($locked);

            /** @var KdsTicketItem|null $item */
            $item = $items->firstWhere('id', $itemId);

            if (! $item instanceof KdsTicketItem) {
                throw (new ModelNotFoundException)->setModel(KdsTicketItem::class, [$itemId]);
            }

            if (! $item->hasPendingVoid()) {
                throw KdsConflictException::invalidState('There is no pending void to acknowledge on this item.');
            }

            $item->update(['acked_void_qty' => $item->voided_qty]);
            $this->recordEvent($locked, KdsTicketEvent::EVENT_VOID_ACKED, $actor, [
                'item_id' => (int) $item->id,
                'acked_void_qty' => (int) $item->voided_qty,
            ]);

            $allCancelled = $items->every(fn (KdsTicketItem $row): bool => $row->status === KdsTicketItem::STATUS_CANCELLED);

            if ($allCancelled) {
                $locked->update([
                    'status' => KdsTicket::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'version' => (int) $locked->version + 1,
                ]);
                $this->recordEvent($locked, KdsTicketEvent::EVENT_TICKET_CANCELLED, $actor, [
                    'reason' => 'all_items_voided',
                ]);
            } else {
                $updatedItems = $items->map(fn (KdsTicketItem $row): KdsTicketItem => $row->id === $item->id ? $item : $row);
                $this->refreshTicketStatus($locked, $updatedItems, $actor);
            }

            return $this->loadTicket((int) $locked->id);
        });
    }

    /**
     * @param  array<int|string, int|string>  $expectedVersions
     * @return list<KdsTicket>
     */
    public function bumpGroup(int $outletId, string $sourceGroupKey, array $expectedVersions, User $actor): array
    {
        return DB::transaction(function () use ($outletId, $sourceGroupKey, $expectedVersions, $actor): array {
            $tickets = KdsTicket::query()
                ->where('outlet_id', $outletId)
                ->where('source_group_key', $sourceGroupKey)
                ->whereIn('status', KdsTicket::ACTIVE_STATUSES)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($tickets->isEmpty()) {
                throw (new ModelNotFoundException)->setModel(KdsTicket::class, [$sourceGroupKey]);
            }

            $ticketIds = $tickets->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $items = KdsTicketItem::query()
                ->whereIn('kds_ticket_id', $ticketIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->groupBy('kds_ticket_id');

            foreach ($tickets as $ticket) {
                $expected = (int) ($expectedVersions[(string) $ticket->id] ?? $expectedVersions[$ticket->id] ?? 0);
                $ticketItems = $items->get($ticket->id, collect());

                if ($ticketItems->contains(fn (KdsTicketItem $item): bool => $item->hasPendingVoid())) {
                    throw KdsConflictException::voidAckRequired();
                }

                if ($expected !== (int) $ticket->version) {
                    throw KdsConflictException::versionConflict($expected, (int) $ticket->version, 'KDS ticket');
                }

                $activeItems = $ticketItems->filter(fn (KdsTicketItem $item): bool => $item->status !== KdsTicketItem::STATUS_CANCELLED);

                if ($activeItems->isEmpty() || $activeItems->contains(fn (KdsTicketItem $item): bool => $item->status !== KdsTicketItem::STATUS_READY)) {
                    throw KdsConflictException::itemsNotReady();
                }
            }

            $now = now();
            foreach ($tickets as $ticket) {
                $ticket->update([
                    'status' => KdsTicket::STATUS_BUMPED,
                    'bumped_at' => $now,
                    'bumped_by' => $actor->id,
                    'version' => (int) $ticket->version + 1,
                ]);
                $this->recordEvent($ticket, KdsTicketEvent::EVENT_TICKET_BUMPED, $actor, [
                    'group_bump' => true,
                    'source_group_key' => $sourceGroupKey,
                ]);
            }

            return KdsTicket::query()
                ->whereIn('id', $ticketIds)
                ->with(['station', 'items' => fn ($query) => $query->orderBy('id')])
                ->orderBy('id')
                ->get()
                ->all();
        });
    }

    public function findTicketForOutlet(int $outletId, int $ticketId): KdsTicket
    {
        return KdsTicket::query()
            ->where('outlet_id', $outletId)
            ->with(['station', 'items' => fn ($items) => $items->orderBy('id')])
            ->findOrFail($ticketId);
    }

    private function buildRoutingContext(int $outletId): ?array
    {
        $stations = KdsStation::query()
            ->where('outlet_id', $outletId)
            ->where('is_active', true)
            ->whereIn('role', KdsStation::PRODUCTION_ROLES)
            ->with('linkedPrinter')
            ->orderBy('id')
            ->get();

        if ($stations->isEmpty()) {
            return null;
        }

        $this->assertSingleLinkedPrinter($outletId, $stations);

        $routes = KdsStationRoute::query()->where('outlet_id', $outletId)->get();
        $printRoutes = PrintStationRoute::query()
            ->where('outlet_id', $outletId)
            ->where('document_type', PrintStationRoute::DOCUMENT_KOT)
            ->where('is_active', true)
            ->whereHas('printer', fn ($query) => $query->where('is_active', true))
            ->orderBy('id')
            ->get();

        return [
            'stations' => $stations,
            'stations_by_id' => $stations->keyBy('id'),
            'routes_product' => $routes->where('scope_type', KdsStationRoute::SCOPE_PRODUCT)->keyBy('product_id'),
            'routes_category' => $routes->where('scope_type', KdsStationRoute::SCOPE_CATEGORY)->keyBy('category_id'),
            'linked_by_printer' => $stations->whereNotNull('linked_printer_id')->keyBy('linked_printer_id'),
            'print_category' => $printRoutes->whereNotNull('product_category_id')->keyBy('product_category_id'),
            'print_default' => $printRoutes->firstWhere('product_category_id', null),
            'default_kitchen' => $stations->first(fn (KdsStation $station): bool => $station->role === KdsStation::ROLE_KITCHEN && $station->is_default_for_role)
                ?? $stations->first(fn (KdsStation $station): bool => $station->role === KdsStation::ROLE_KITCHEN),
        ];
    }

    /**
     * @param  EloquentCollection<int, KdsStation>  $stations
     */
    private function assertSingleLinkedPrinter(int $outletId, EloquentCollection $stations): void
    {
        $seen = [];
        foreach ($stations as $station) {
            if ($station->linked_printer_id === null) {
                continue;
            }

            if (isset($seen[$station->linked_printer_id])) {
                throw KdsConflictException::invalidState('More than one active KDS station is linked to the same printer.');
            }
            $seen[$station->linked_printer_id] = true;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveStation(array $context, ?int $productId, ?int $categoryId): ?KdsStation
    {
        $stationsById = $context['stations_by_id'];

        if ($productId !== null) {
            $route = $context['routes_product']->get($productId);
            $station = $route !== null ? $stationsById->get($route->station_id) : null;
            if ($station instanceof KdsStation) {
                return $station;
            }
        }

        if ($categoryId !== null) {
            $route = $context['routes_category']->get($categoryId);
            $station = $route !== null ? $stationsById->get($route->station_id) : null;
            if ($station instanceof KdsStation) {
                return $station;
            }
        }

        $printRoute = $categoryId !== null
            ? ($context['print_category']->get($categoryId) ?? $context['print_default'])
            : $context['print_default'];

        if ($printRoute instanceof PrintStationRoute) {
            $station = $context['linked_by_printer']->get($printRoute->printer_id);
            if ($station instanceof KdsStation) {
                return $station;
            }
        }

        $default = $context['default_kitchen'];

        return $default instanceof KdsStation ? $default : null;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    private function productCategoryMap(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $map = [];
        Product::withTrashed()
            ->whereIn('id', $productIds)
            ->get(['id', 'category_id'])
            ->each(function (Product $product) use (&$map): void {
                $map[(int) $product->id] = (int) $product->category_id;
            });

        return $map;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createTicketItem(KdsTicket $ticket, array $attributes): KdsTicketItem
    {
        return KdsTicketItem::query()->create([
            ...$attributes,
            'kds_ticket_id' => $ticket->id,
            'status' => KdsTicketItem::STATUS_NEW,
            'voided_qty' => 0,
            'acked_void_qty' => 0,
        ]);
    }

    /**
     * @return array{0: KdsTicket, 1: EloquentCollection<int, KdsTicketItem>}
     */
    private function lockTicketAndItems(int $ticketId): array
    {
        $ticket = KdsTicket::query()->whereKey($ticketId)->lockForUpdate()->firstOrFail();
        $items = KdsTicketItem::query()
            ->where('kds_ticket_id', $ticket->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return [$ticket, $items];
    }

    private function assertExpectedVersion(KdsTicket $ticket, int $expected): void
    {
        if ($expected !== (int) $ticket->version) {
            throw KdsConflictException::versionConflict($expected, (int) $ticket->version, 'KDS ticket');
        }
    }

    private function assertTicketActive(KdsTicket $ticket): void
    {
        if (! in_array($ticket->status, KdsTicket::ACTIVE_STATUSES, true)) {
            throw KdsConflictException::invalidState('Only active KDS tickets can be modified.');
        }
    }

    private function refreshTicketStatus(KdsTicket $ticket, Collection $items, User $actor): void
    {
        $activeItems = $items->filter(fn (KdsTicketItem $item): bool => $item->status !== KdsTicketItem::STATUS_CANCELLED);

        if ($activeItems->isEmpty()) {
            // Keep an all-voided ticket on the active board until Ack Void.
            $ticket->version = (int) $ticket->version + 1;
            $ticket->save();

            return;
        }

        if ($activeItems->every(fn (KdsTicketItem $item): bool => $item->status === KdsTicketItem::STATUS_READY)) {
            $status = KdsTicket::STATUS_READY;
        } elseif ($activeItems->every(fn (KdsTicketItem $item): bool => $item->status === KdsTicketItem::STATUS_NEW)) {
            $status = KdsTicket::STATUS_NEW;
        } else {
            $status = KdsTicket::STATUS_IN_PROGRESS;
        }

        $ticket->status = $status;
        if ($status === KdsTicket::STATUS_IN_PROGRESS) {
            $ticket->started_at = $ticket->started_at ?? now();
        }
        if ($status === KdsTicket::STATUS_READY) {
            $ticket->ready_at = $ticket->ready_at ?? now();
        }
        $ticket->version = (int) $ticket->version + 1;
        $ticket->save();
    }

    private function recallTicket(KdsTicket $ticket, Collection $items, User $actor): KdsTicket
    {
        if ($ticket->status !== KdsTicket::STATUS_BUMPED) {
            throw KdsConflictException::invalidState('Only bumped KDS tickets can be recalled.');
        }

        $station = $ticket->station()->first();
        $windowMinutes = $station instanceof KdsStation ? (int) $station->recall_window_minutes : 120;
        $bumpedAt = $ticket->bumped_at;

        if ($bumpedAt === null || now()->greaterThan($bumpedAt->copy()->addMinutes($windowMinutes))) {
            throw KdsConflictException::recallWindowExpired();
        }

        $activeItems = $items->filter(fn (KdsTicketItem $item): bool => $item->status !== KdsTicketItem::STATUS_CANCELLED);
        $allReady = $activeItems->isNotEmpty()
            && $activeItems->every(fn (KdsTicketItem $item): bool => $item->status === KdsTicketItem::STATUS_READY);

        $ticket->update([
            'status' => $allReady ? KdsTicket::STATUS_READY : KdsTicket::STATUS_IN_PROGRESS,
            'ready_at' => $allReady ? ($ticket->ready_at ?? now()) : null,
            'bumped_at' => null,
            'bumped_by' => null,
            'recalled_at' => now(),
            'recalled_count' => (int) $ticket->recalled_count + 1,
            'version' => (int) $ticket->version + 1,
        ]);
        $this->recordEvent($ticket, KdsTicketEvent::EVENT_TICKET_RECALLED, $actor, [
            'recalled_count' => (int) $ticket->recalled_count,
        ]);

        return $this->loadTicket((int) $ticket->id);
    }

    private function applyVoid(
        KdsTicket $ticket,
        KdsTicketItem $item,
        string $sourceKey,
        int $requestedQty,
        string $reason,
        User $actor,
        array $eventPayload = [],
    ): void {
        if (in_array($ticket->status, [KdsTicket::STATUS_BUMPED, KdsTicket::STATUS_CANCELLED], true)) {
            return;
        }

        $existing = KdsTicketItemVoid::query()->where('source_key', $sourceKey)->first();

        if ($existing instanceof KdsTicketItemVoid) {
            return;
        }

        $remaining = max(0, (int) $item->quantity - (int) $item->voided_qty);
        $voidQty = min($remaining, max(1, $requestedQty));

        if ($voidQty <= 0) {
            return;
        }

        KdsTicketItemVoid::query()->create([
            'kds_ticket_item_id' => $item->id,
            'source_key' => $sourceKey,
            'voided_qty' => $voidQty,
            'reason' => mb_substr(trim($reason), 0, 255),
            'voided_by_name' => mb_substr((string) $actor->name, 0, 120),
        ]);

        $newVoided = min((int) $item->quantity, (int) $item->voided_qty + $voidQty);
        $item->update([
            'voided_qty' => $newVoided,
            'status' => $newVoided >= (int) $item->quantity ? KdsTicketItem::STATUS_CANCELLED : $item->status,
            'last_void_reason' => mb_substr(trim($reason), 0, 255),
            'last_void_by_name' => mb_substr((string) $actor->name, 0, 120),
            'last_void_at' => now(),
        ]);

        $items = KdsTicketItem::query()->where('kds_ticket_id', $ticket->id)->orderBy('id')->get();
        $this->refreshTicketStatus($ticket, $items, $actor);
        $this->recordEvent($ticket, KdsTicketEvent::EVENT_VOID_NOTIFIED, $actor, [
            ...$eventPayload,
            'kds_ticket_item_id' => (int) $item->id,
            'voided_qty' => $newVoided,
            'reason' => mb_substr(trim($reason), 0, 255),
        ]);
    }

    private function markTicketsVoided($ticketQuery, string $sourcePrefix, string $reason, User $actor): void
    {
        $ids = (clone $ticketQuery)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($ids === []) {
            return;
        }

        $tickets = KdsTicket::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

        foreach ($tickets as $ticket) {
            if (! in_array($ticket->status, KdsTicket::ACTIVE_STATUSES, true)) {
                continue;
            }

            $items = KdsTicketItem::query()
                ->where('kds_ticket_id', $ticket->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($items as $item) {
                if ($item->status === KdsTicketItem::STATUS_CANCELLED && $item->voided_qty >= $item->quantity) {
                    continue;
                }

                $this->applyVoid(
                    $ticket,
                    $item,
                    "{$sourcePrefix}:{$item->id}",
                    max(1, (int) $item->quantity - (int) $item->voided_qty),
                    $reason,
                    $actor,
                );
            }
        }
    }

    private function resolveRootOpenBillItemId(int $itemId): ?int
    {
        $currentId = $itemId;
        $seen = [];

        for ($step = 0; $step < 25; $step++) {
            if (isset($seen[$currentId])) {
                return null;
            }
            $seen[$currentId] = true;

            $row = DB::table('open_bill_items')
                ->where('id', $currentId)
                ->first(['id', 'split_from_item_id']);

            if ($row === null) {
                return null;
            }

            if ($row->split_from_item_id === null) {
                return (int) $row->id;
            }

            $currentId = (int) $row->split_from_item_id;
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allDayCounts(int $outletId): array
    {
        $rows = DB::table('kds_ticket_items as items')
            ->join('kds_tickets as tickets', 'tickets.id', '=', 'items.kds_ticket_id')
            ->where('tickets.outlet_id', $outletId)
            ->whereIn('tickets.status', KdsTicket::ACTIVE_STATUSES)
            ->whereIn('items.status', [KdsTicketItem::STATUS_NEW, KdsTicketItem::STATUS_IN_PROGRESS])
            ->whereRaw('items.quantity - items.voided_qty > 0')
            ->orderBy('items.id')
            ->get([
                'items.kds_ticket_id',
                'items.product_name_snapshot',
                'items.variant_snapshot',
                'items.quantity',
                'items.voided_qty',
            ]);

        $grouped = [];
        foreach ($rows as $row) {
            $key = $row->product_name_snapshot."\0".(string) ($row->variant_snapshot ?? '');
            $activeQty = (int) $row->quantity - (int) $row->voided_qty;

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'product_name' => (string) $row->product_name_snapshot,
                    'variant_name' => $row->variant_snapshot !== null ? (string) $row->variant_snapshot : null,
                    'active_qty' => 0,
                    'ticket_ids' => [],
                ];
            }

            $grouped[$key]['active_qty'] += $activeQty;
            $grouped[$key]['ticket_ids'][(int) $row->kds_ticket_id] = true;
        }

        $result = [];
        foreach ($grouped as $group) {
            $group['ticket_ids'] = array_map('intval', array_keys($group['ticket_ids']));
            sort($group['ticket_ids']);
            if ($group['active_qty'] > 0) {
                $result[] = $group;
            }
        }

        usort($result, static fn (array $a, array $b): int => [$a['product_name'], (string) $a['variant_name']]
            <=> [$b['product_name'], (string) $b['variant_name']]);

        return $result;
    }

    private function assertStationInOutlet(int $outletId, int $stationId): void
    {
        if (! KdsStation::query()->where('outlet_id', $outletId)->whereKey($stationId)->exists()) {
            throw ValidationException::withMessages(['station_id' => ['The selected KDS station is invalid for this outlet.']]);
        }
    }

    private function recordEvent(KdsTicket $ticket, string $eventType, ?User $actor, array $payload = []): void
    {
        KdsTicketEvent::query()->create([
            'kds_ticket_id' => $ticket->id,
            'event_type' => $eventType,
            'actor_id' => $actor?->id,
            'payload' => $payload,
        ]);
    }

    private function loadTicket(int $id): KdsTicket
    {
        return KdsTicket::query()
            ->with(['station', 'items' => fn ($items) => $items->orderBy('id')])
            ->findOrFail($id);
    }

    private function serverTime(): string
    {
        return now()->utc()->startOfSecond()->toIso8601String();
    }
}
