<?php

declare(strict_types=1);

namespace App\DTOs\Order;

use App\Models\Order;

/**
 * Outcome of a void: the voided order and whether the call was an idempotent
 * replay of an earlier void.
 */
final readonly class VoidOrderResult
{
    public function __construct(
        public Order $order,
        public bool $replayed = false,
    ) {}
}
