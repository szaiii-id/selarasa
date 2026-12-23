<?php

declare(strict_types=1);

namespace App\DTOs\Order;

use App\Models\OutletSalesChannel;
use App\Models\SalesChannel;

/**
 * Server-computed cart preview (PRD-SR-ORD-001, FR-ORD-01).
 *
 * `items` are the resolved lines carrying product/variant labels, base
 * price, modifier deltas and final unit price; HPP and channel commission
 * are deliberately never resolved for a quote.
 */
final readonly class QuoteOrderResult
{
    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function __construct(
        public SalesChannel $channel,
        public OutletSalesChannel $channelConfig,
        public string $channelConfigHash,
        public OrderPricingResult $pricing,
        public array $items,
        public array $paymentPolicy = [],
        public array $fullCashRoundingPreview = [],
    ) {}
}
