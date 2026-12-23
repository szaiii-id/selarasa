<?php

declare(strict_types=1);

namespace App\DTOs\Shift;

/**
 * Point-in-time cash summary of one cashier shift.
 *
 * Every amount is a bcmath string at 2 decimals. Aggregator sales are tracked
 * separately and never enter `expectedBalance`.
 */
final readonly class ShiftReconciliationSummary
{
    /**
     * @param  list<array<string, mixed>>  $channelBreakdown
     */
    public function __construct(
        public string $openingBalance,
        public string $cashSalesGross,
        public string $inShiftVoidCashTotal,
        public string $aggregatorSalesTotal,
        public string $inShiftVoidAggregatorTotal,
        public string $cashInTotal,
        public string $cashOutTotal,
        public string $expectedBalance,
        public int $orderCountCompleted,
        public int $orderCountVoidedInShift,
        public int $cashMovementCount,
        public int $reversalCount,
        public array $channelBreakdown,
    ) {}

    /**
     * Column-mappable subset for cashier_shift_reconciliations. Seeders run
     * inside Model::unguarded(), so non-column keys must never be spread into
     * an Eloquent create payload.
     *
     * @return array<string, mixed>
     */
    public function toReconciliationAttributes(): array
    {
        return [
            'opening_balance' => $this->openingBalance,
            'cash_sales_gross' => $this->cashSalesGross,
            'in_shift_void_cash_total' => $this->inShiftVoidCashTotal,
            'aggregator_sales_total' => $this->aggregatorSalesTotal,
            'in_shift_void_aggregator_total' => $this->inShiftVoidAggregatorTotal,
            'cash_in_total' => $this->cashInTotal,
            'cash_out_total' => $this->cashOutTotal,
            'expected_balance' => $this->expectedBalance,
            'order_count_completed' => $this->orderCountCompleted,
            'order_count_voided_in_shift' => $this->orderCountVoidedInShift,
            'cash_movement_count' => $this->cashMovementCount,
            'reversal_count' => $this->reversalCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'opening_balance' => $this->openingBalance,
            'cash_sales_gross' => $this->cashSalesGross,
            'in_shift_void_cash_total' => $this->inShiftVoidCashTotal,
            'aggregator_sales_total' => $this->aggregatorSalesTotal,
            'in_shift_void_aggregator_total' => $this->inShiftVoidAggregatorTotal,
            'cash_in_total' => $this->cashInTotal,
            'cash_out_total' => $this->cashOutTotal,
            'expected_balance' => $this->expectedBalance,
            'order_count_completed' => $this->orderCountCompleted,
            'order_count_voided_in_shift' => $this->orderCountVoidedInShift,
            'cash_movement_count' => $this->cashMovementCount,
            'reversal_count' => $this->reversalCount,
            'channel_breakdown' => $this->channelBreakdown,
        ];
    }
}
