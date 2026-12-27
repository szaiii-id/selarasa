<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class OrderRepository implements OrderRepositoryInterface
{
    public function findByIdempotencyKey(string $idempotencyKey): ?Order
    {
        return Order::query()->where('idempotency_key', $idempotencyKey)->first();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForShift(int $cashierShiftId, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->filtered($filters)
            ->where('cashier_shift_id', $cashierShiftId)
            ->with(['salesChannel', 'payments'])
            ->withCount('items')
            ->paginate($perPage);
    }

    public function findForShift(int $orderId, int $cashierShiftId): ?Order
    {
        return Order::query()
            ->whereKey($orderId)
            ->where('cashier_shift_id', $cashierShiftId)
            ->with($this->detailRelations())
            ->first();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForBackOffice(array $filters, int $perPage, ?int $outletId = null): LengthAwarePaginator
    {
        return $this->filtered($filters)
            ->when($outletId !== null, fn (Builder $query) => $query->where('outlet_id', $outletId))
            ->with(['salesChannel', 'payments', 'cashier', 'outlet', 'cashierShift.shift'])
            ->withCount('items')
            ->paginate($perPage);
    }

    public function findForBackOffice(int $orderId, ?int $outletId = null): ?Order
    {
        return Order::query()
            ->whereKey($orderId)
            ->when($outletId !== null, fn (Builder $query) => $query->where('outlet_id', $outletId))
            ->with([
                ...$this->detailRelations(),
                'cashier',
                'outlet',
                'cashierShift.shift',
            ])
            ->first();
    }

    /**
     * @return list<string>
     */
    private function detailRelations(): array
    {
        return [
            'items.modifiers',
            'payments',
            'salesChannel',
        ];
    }

    /**
     * Shared filters for POS history and Back Office monitoring.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<Order>
     */
    private function filtered(array $filters): Builder
    {
        return Order::query()
            ->when(
                isset($filters['search']) && $filters['search'] !== '',
                fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                    ->where('order_number', 'ilike', '%'.$filters['search'].'%')
                    ->orWhereHas('payments', fn (Builder $payment) => $payment
                        ->where('external_reference', 'ilike', '%'.$filters['search'].'%')))
            )
            ->when(
                isset($filters['channel_id']),
                fn (Builder $query) => $query->where('sales_channel_id', (int) $filters['channel_id'])
            )
            ->when(
                isset($filters['status']) && $filters['status'] !== '',
                fn (Builder $query) => $query->where('status', $filters['status'])
            )
            ->when(
                isset($filters['cashier_user_id']) && $filters['cashier_user_id'] !== '',
                fn (Builder $query) => $query->where('cashier_user_id', $filters['cashier_user_id'])
            )
            ->when(
                array_key_exists('is_remote_order', $filters) && $filters['is_remote_order'] !== null,
                fn (Builder $query) => $query->where('is_remote_order', filter_var($filters['is_remote_order'], FILTER_VALIDATE_BOOLEAN))
            )
            ->when(
                isset($filters['date_from']) && $filters['date_from'] !== '',
                fn (Builder $query) => $query->whereDate('completed_at', '>=', $filters['date_from'])
            )
            ->when(
                isset($filters['date_to']) && $filters['date_to'] !== '',
                fn (Builder $query) => $query->whereDate('completed_at', '<=', $filters['date_to'])
            )
            ->orderByDesc('completed_at')
            ->orderByDesc('id');
    }
}
