<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Exceptions\NoOpenShiftException;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\StockMovement;
use App\Support\OrderStockReference;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Read-side of the order engine: POS history is always scoped to the user's
 * open shift, Back Office reads are outlet-wide.
 */
final class OrderQueryService
{
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly CashierShiftRepositoryInterface $cashierShifts,
        private readonly ?OutletContext $outletContext = null,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForUser(string $userId, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->orders->paginateForShift((int) $this->openShift($userId)->id, $filters, $perPage);
    }

    public function findForUser(string $userId, int $orderId): Order
    {
        $order = $this->orders->findForShift($orderId, (int) $this->openShift($userId)->id);

        if ($order === null) {
            throw (new ModelNotFoundException)->setModel(Order::class, [$orderId]);
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginateForBackOffice(array $filters, int $perPage): LengthAwarePaginator
    {
        $outletId = $this->outletContext?->id();

        return $this->orders->paginateForBackOffice($filters, $perPage, $outletId);
    }

    public function findForBackOffice(int $orderId): Order
    {
        $outletId = $this->outletContext?->id();
        $order = $this->orders->findForBackOffice($orderId, $outletId);

        if ($order === null) {
            throw (new ModelNotFoundException)->setModel(Order::class, [$orderId]);
        }

        return $order;
    }

    /**
     * SALE_OUT / SALE_REVERSAL rows of one order, oldest first.
     *
     * @return Collection<int, StockMovement>
     */
    public function stockMovementsFor(Order $order): Collection
    {
        return StockMovement::query()
            ->with('rawMaterial')
            ->where('reference_id', OrderStockReference::forOrder((int) $order->id))
            ->orderBy('id')
            ->get();
    }

    private function openShift(string $userId): CashierShift
    {
        $shift = $this->cashierShifts->findOpenShiftByUser($userId);

        if ($shift === null) {
            throw new NoOpenShiftException;
        }

        return $shift;
    }
}
