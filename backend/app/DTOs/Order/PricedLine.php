<?php

declare(strict_types=1);

namespace App\DTOs\Order;

/**
 * Priced order line: channel unit price already includes modifier deltas.
 */
final readonly class PricedLine
{
    public function __construct(
        public string $unitPrice,
        public string $lineSubtotal,
        public ?string $lineHpp,
        public string $hppStatus,
    ) {}
}
