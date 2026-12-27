<?php

declare(strict_types=1);

namespace App\DTOs\Order;

use App\Models\Order;

/**
 * Outcome of a checkout: the persisted order and whether it was replayed
 * from an existing Idempotency-Key.
 */
final readonly class CheckoutOrderResult
{
    public function __construct(
        public Order $order,
        public bool $replayed = false,
        public bool $openDrawer = false,
        public bool $partiallyPaid = false,
    ) {}
}
