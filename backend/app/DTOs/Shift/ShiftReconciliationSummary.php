<?php

declare(strict_types=1);

namespace App\DTOs\Shift;

/**
 * Point-in-time cash summary of one cashier shift.
 *
 * Every amount is a bcmath string at 2 decimals. Aggregator sales are tracked
 * separately and never enter `expectedBalance`; non-cash direct tenders are
 * reported for batch settlement without touching the drawer.
 */
final readonly class ShiftReconciliationSummary
{
    /**
     * @param  list<array<string, mixed>>  $channelBreakdown
     * @param  list<array<string, mixed>>  $paymentMethodBreakdown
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
        public string $cashRoundingTotal = '0.00',
        public string $nonCashDirectSalesTotal = '0.00',
        public string $inShiftVoidNonCashDirectTotal = '0.00',
        public array $paymentMethodBreakdown = [],
    ) {}

    /**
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
            'cash_rounding_total' => $this->cashRoundingTotal,
            'non_cash_direct_sales_total' => $this->nonCashDirectSalesTotal,
            'in_shift_void_non_cash_direct_total' => $this->inShiftVoidNonCashDirectTotal,
            'payment_method_breakdown_snapshot' => $this->paymentMethodBreakdown,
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
            'cash_rounding_total' => $this->cashRoundingTotal,
            'non_cash_direct_sales_total' => $this->nonCashDirectSalesTotal,
            'in_shift_void_non_cash_direct_total' => $this->inShiftVoidNonCashDirectTotal,
            'payment_method_breakdown' => $this->paymentMethodBreakdown,
        ];
    }
}
