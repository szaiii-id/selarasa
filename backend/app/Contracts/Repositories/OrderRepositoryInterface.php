<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\Order;
use Illuminate\Pagination\LengthAwarePaginator;

interface OrderRepositoryInterface
{
    /**
     * Idempotency lookup used by checkout (plain read: a concurrent duplicate
     * is resolved by the unique key, never by a row lock).
     */
    public function findByIdempotencyKey(string $idempotencyKey): ?Order;

    /**
     * Paginate the orders of one cashier shift (POS history).
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateForShift(int $cashierShiftId, array $filters, int $perPage): LengthAwarePaginator;

    /**
     * Find one order only when it belongs to the given shift.
     */
    public function findForShift(int $orderId, int $cashierShiftId): ?Order;

    /**
     * Paginate all orders (Back Office monitoring).
     *
     * @param  array<string, mixed>  $filters
     */
    public function paginateForBackOffice(array $filters, int $perPage, ?int $outletId = null): LengthAwarePaginator;

    /**
     * Find one order with its full Back Office detail.
     */
    public function findForBackOffice(int $orderId, ?int $outletId = null): ?Order;
}
