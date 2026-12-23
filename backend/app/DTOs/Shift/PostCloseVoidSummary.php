<?php

declare(strict_types=1);

namespace App\DTOs\Shift;

/**
 * Dynamic correction block of a frozen Z-Report: orders voided after the
 * shift ended. The Z-Report itself is never rewritten.
 */
final readonly class PostCloseVoidSummary
{
    /**
     * @param  list<array<string, mixed>>  $orders
     */
    public function __construct(
        public bool $hasPostCloseVoid,
        public int $cashOrderCount,
        public string $cashTotal,
        public string $nonCashDirectTotal,
        public string $aggregatorTotal,
        public string $netCashSalesAfterPostCloseVoid,
        public array $orders,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'has_post_close_void' => $this->hasPostCloseVoid,
            'cash_order_count' => $this->cashOrderCount,
            'cash_total' => $this->cashTotal,
            'non_cash_direct_total' => $this->nonCashDirectTotal,
            'aggregator_total' => $this->aggregatorTotal,
            'net_cash_sales_after_post_close_void' => $this->netCashSalesAfterPostCloseVoid,
            'orders' => $this->orders,
        ];
    }
}
