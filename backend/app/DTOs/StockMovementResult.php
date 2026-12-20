<?php

declare(strict_types=1);

namespace App\DTOs;

use App\Models\StockMovement;
use App\Models\StockMovementRequest;

/**
 * Outcome of submitting a stock movement: either the recorded movement or a
 * pending approval request (anomalous purchase from the inventory role).
 */
final readonly class StockMovementResult
{
    public function __construct(
        public ?StockMovement $movement = null,
        public ?StockMovementRequest $pendingRequest = null,
        public bool $replayed = false,
    ) {}

    public static function movement(StockMovement $movement, bool $replayed = false): self
    {
        return new self(movement: $movement, replayed: $replayed);
    }

    public static function pending(StockMovementRequest $request, bool $replayed = false): self
    {
        return new self(pendingRequest: $request, replayed: $replayed);
    }

    public function isPending(): bool
    {
        return $this->pendingRequest !== null;
    }
}
