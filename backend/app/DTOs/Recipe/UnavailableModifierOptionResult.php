<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * A selected option that is allowed in a simulation but flagged because the
 * active outlet marks it unavailable. The simulation still costs and prices
 * it so a manager can see the impact before restocking.
 */
final readonly class UnavailableModifierOptionResult
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $reason,
    ) {}
}
