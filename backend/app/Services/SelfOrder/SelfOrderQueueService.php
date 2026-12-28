<?php

declare(strict_types=1);

namespace App\Services\SelfOrder;

use App\Models\OutletSelfOrderSetting;
use App\Models\SelfOrderRequest;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Read projections for the POS cashier queue and the Back Office history.
 */
final class SelfOrderQueueService
{
    public function __construct(
        private readonly SelfOrderService $selfOrders,
    ) {}

    public function isEnabledForOutlet(int $outletId): bool
    {
        if (! (bool) config('self_order.enabled', false)) {
            return false;
        }

        $setting = OutletSelfOrderSetting::query()->where('outlet_id', $outletId)->first();

        return $setting !== null && (bool) $setting->self_order_enabled;
    }

    /**
     * @return array{enabled: bool, data: list<array<string, mixed>>, pending_count: int}
     */
    public function posQueue(int $outletId): array
    {
        if (! $this->isEnabledForOutlet($outletId)) {
            return ['enabled' => false, 'data' => [], 'pending_count' => 0];
        }

        $this->expireOverdueForOutlet($outletId);

        $requests = SelfOrderRequest::query()
            ->with(['items', 'table'])
            ->where('outlet_id', $outletId)
            ->where('status', SelfOrderRequest::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit(100)
            ->get();

        $count = SelfOrderRequest::query()
            ->where('outlet_id', $outletId)
            ->where('status', SelfOrderRequest::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->count();

        return [
            'enabled' => true,
            'data' => $requests->map(fn (SelfOrderRequest $request): array => $this->posItem($request))->values()->all(),
            'pending_count' => $count,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForOutlet(int $outletId, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $this->expireOverdueForOutlet($outletId);

        $query = SelfOrderRequest::query()
            ->with(['items', 'table', 'reviewedBy'])
            ->where('outlet_id', $outletId)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['table_id'])) {
            $query->where('dining_table_id', (int) $filters['table_id']);
        }
        if (! empty($filters['search'])) {
            $search = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $filters['search'])).'%';
            $query->where(function ($inner) use ($search): void {
                $inner->where('request_code', 'ilike', $search)
                    ->orWhere('guest_name', 'ilike', $search);
            });
        }

        return $query->paginate($perPage)->through(fn (SelfOrderRequest $request): array => $this->adminItem($request));
    }

    /**
     * Expire overdue pending requests across all outlets.
     */
    public function expireOverduePending(): int
    {
        $expired = 0;
        $dueIds = SelfOrderRequest::query()
            ->where('status', SelfOrderRequest::STATUS_PENDING)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->pluck('id');

        foreach ($dueIds as $id) {
            if ($this->selfOrders->expirePendingRequest((int) $id)) {
                $expired++;
            }
        }

        return $expired;
    }

    public function expireOverdueForOutlet(int $outletId): void
    {
        $overdue = SelfOrderRequest::query()
            ->where('outlet_id', $outletId)
            ->where('status', SelfOrderRequest::STATUS_PENDING)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->get();

        foreach ($overdue as $request) {
            $this->selfOrders->lazyExpire($request);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function posItem(SelfOrderRequest $request): array
    {
        return [
            'id' => (int) $request->id,
            'request_code' => $request->request_code,
            'status' => $request->status,
            'table_id' => (int) $request->dining_table_id,
            'table_label' => $request->table !== null ? $request->table->name : null,
            'guest_name' => $request->guest_name,
            'order_note' => $request->order_note,
            'subtotal' => (string) $request->subtotal,
            'service_charge_amount' => (string) $request->service_charge_amount,
            'tax_amount' => (string) $request->tax_amount,
            'estimated_total' => (string) $request->estimated_total,
            'expires_at' => $request->expires_at->toIso8601String(),
            'created_at' => $request->created_at?->toIso8601String(),
            'items' => $request->items->map(fn ($item): array => [
                'name' => $item->item_name_snapshot,
                'variant_name' => $item->variant_name_snapshot,
                'qty' => (int) $item->qty,
                'unit_price' => (string) $item->unit_price_snapshot,
                'modifiers' => collect($item->modifiers_snapshot ?? [])->pluck('name')->filter()->values()->all(),
                'modifiers_total' => (string) $item->modifiers_total_snapshot,
                'line_total' => (string) $item->line_total,
                'item_note' => $item->item_note,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function adminItem(SelfOrderRequest $request): array
    {
        $payload = $this->selfOrders->serialize($request);

        return [
            'id' => (int) $request->id,
            ...$payload,
            'table_id' => (int) $request->dining_table_id,
            'open_bill_id' => $request->open_bill_id !== null ? (int) $request->open_bill_id : null,
            'open_bill_round_no' => $request->open_bill_round_no,
            'reject_reason' => $request->reject_reason,
            'reviewed_by' => $request->reviewedBy?->username,
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }
}
