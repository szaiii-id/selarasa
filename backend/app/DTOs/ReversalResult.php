<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Models\StockMovement;

/**
 * Outcome of reversing a stock movement: the new REVERSAL row plus whether
 * the WAC had to be recalculated because later movements changed the balance.
 */
final readonly class ReversalResult
{
    public function __construct(
        public StockMovement $movement,
        public bool $wacRecalculated = false,
        public bool $replayed = false,
    ) {}
}
