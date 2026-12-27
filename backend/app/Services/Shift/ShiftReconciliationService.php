<?php

declare(strict_types=1);

namespace App\Services\Shift;

use App\DTOs\Shift\PostCloseVoidSummary;
use App\DTOs\Shift\ShiftReconciliationSummary;
use App\DTOs\Shift\XReportResult;
use App\Exceptions\DenominationMismatchException;
use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
use App\Models\CashierShiftReconciliation;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Support\BcMath;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Cash reconciliation math for one cashier shift (PRD-SR-SHF-002 §6.1).
 *
 * All money is bcmath at SCALE 8 and returned at 2 decimals. Orders count as
 * cash in the drawer at time t when they were completed at or before t and
 * were not voided at or before t. The service is read-only: callers hold the
 * cashier_shifts row lock and decide what to persist.
 */
final class ShiftReconciliationService
{
    /** Allowed Rupiah denominations of the drawer counter. */
    public const DENOMINATIONS = [100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100];

    /**
     * Point-in-time summary used by the X-Report and the Z-Report.
     */
    public function summarise(CashierShift $shift, CarbonInterface $t): ShiftReconciliationSummary
    {
        $orders = $this->ordersCompletedUntil($shift, $t);
        $cashSalesGross = '0';
        $inShiftVoidCash = '0';
        $aggregatorSales = '0';
        $inShiftVoidAggregator = '0';
        $orderCountCompleted = 0;
        $orderCountVoided = 0;
        $channelGroups = [];
        $roundingTotal = '0';
        $nonCashDirect = '0';
        $inShiftVoidNonCashDirect = '0';
        $methodBreakdown = [];

        foreach ($orders as $order) {
            $isActive = $order->voided_at === null || $order->voided_at->greaterThan($t);
            $isVoidedInShift = $order->voided_at !== null && $order->voided_at->lessThanOrEqualTo($t);

            if ($isActive && $order->status === Order::STATUS_COMPLETED) {
                $orderCountCompleted++;
                $roundingTotal = bcadd($roundingTotal, (string) $order->rounding_amount, BcMath::SCALE);
            }

            if ($isVoidedInShift) {
                $orderCountVoided++;
            }

            foreach ($order->payments as $payment) {
                if ($payment->status === OrderPayment::STATUS_VOIDED) {
                    continue;
                }

                $amount = BcMath::normalize((string) $payment->amount);
                $method = (string) $payment->payment_method;
                $isCash = $method === OrderPayment::METHOD_CASH;
                $isAggregator = $method === OrderPayment::METHOD_EXTERNAL_AGGREGATOR;

                $methodBreakdown[$method] ??= [
                    'payment_method' => $method,
                    'tender_count' => 0,
                    'amount_total' => '0',
                    'voided_tender_count' => 0,
                    'voided_amount_total' => '0',
                ];

                if ($isActive) {
                    $methodBreakdown[$method]['tender_count']++;
                    $methodBreakdown[$method]['amount_total'] = bcadd(
                        $methodBreakdown[$method]['amount_total'],
                        $amount,
                        BcMath::SCALE,
                    );

                    if (! $isCash && ! $isAggregator) {
                        $nonCashDirect = bcadd($nonCashDirect, $amount, BcMath::SCALE);
                    }
                }

                if ($isVoidedInShift) {
                    $methodBreakdown[$method]['voided_tender_count']++;
                    $methodBreakdown[$method]['voided_amount_total'] = bcadd(
                        $methodBreakdown[$method]['voided_amount_total'],
                        $amount,
                        BcMath::SCALE,
                    );

                    if (! $isCash && ! $isAggregator) {
                        $inShiftVoidNonCashDirect = bcadd($inShiftVoidNonCashDirect, $amount, BcMath::SCALE);
                    }
                }

                if ($isActive) {
                    $isCash
                        ? $cashSalesGross = bcadd($cashSalesGross, $amount, BcMath::SCALE)
                        : $aggregatorSales = bcadd($aggregatorSales, $amount, BcMath::SCALE);

                    $key = ((string) $order->channel_code_snapshot).'|'.$payment->payment_method;
                    $channelGroups[$key] ??= [
                        'channel_code' => (string) $order->channel_code_snapshot,
                        'payment_method' => (string) $payment->payment_method,
                        'order_ids' => [],
                        'completed_total' => '0',
                    ];
                    $channelGroups[$key]['order_ids'][(int) $order->id] = true;
                    $channelGroups[$key]['completed_total'] = bcadd(
                        $channelGroups[$key]['completed_total'],
                        $amount,
                        BcMath::SCALE,
                    );
                }

                if ($isVoidedInShift) {
                    $isCash
                        ? $inShiftVoidCash = bcadd($inShiftVoidCash, $amount, BcMath::SCALE)
                        : $inShiftVoidAggregator = bcadd($inShiftVoidAggregator, $amount, BcMath::SCALE);
                }
            }
        }

        $movements = $this->movementsUntil($shift, $t);
        $cashIn = '0';
        $cashOut = '0';
        $reversalCount = 0;

        foreach ($movements as $movement) {
            $movement->type === CashierShiftCashMovement::TYPE_CASH_IN
                ? $cashIn = bcadd($cashIn, (string) $movement->amount, BcMath::SCALE)
                : $cashOut = bcadd($cashOut, (string) $movement->amount, BcMath::SCALE);

            if ($movement->reverses_movement_id !== null) {
                $reversalCount++;
            }
        }

        $expected = bcadd((string) $shift->opening_balance, $cashSalesGross, BcMath::SCALE);
        $expected = bcadd($expected, $cashIn, BcMath::SCALE);
        $expected = bcsub($expected, $cashOut, BcMath::SCALE);

        $channelBreakdown = array_values(array_map(
            static fn (array $group): array => [
                'channel_code' => $group['channel_code'],
                'payment_method' => $group['payment_method'],
                'order_count' => count($group['order_ids']),
                'completed_total' => BcMath::round($group['completed_total'], BcMath::MONEY_SCALE),
            ],
            $channelGroups,
        ));

        return new ShiftReconciliationSummary(
            openingBalance: BcMath::round((string) $shift->opening_balance, BcMath::MONEY_SCALE),
            cashSalesGross: BcMath::round($cashSalesGross, BcMath::MONEY_SCALE),
            inShiftVoidCashTotal: BcMath::round($inShiftVoidCash, BcMath::MONEY_SCALE),
            aggregatorSalesTotal: BcMath::round($aggregatorSales, BcMath::MONEY_SCALE),
            inShiftVoidAggregatorTotal: BcMath::round($inShiftVoidAggregator, BcMath::MONEY_SCALE),
            cashInTotal: BcMath::round($cashIn, BcMath::MONEY_SCALE),
            cashOutTotal: BcMath::round($cashOut, BcMath::MONEY_SCALE),
            expectedBalance: BcMath::round($expected, BcMath::MONEY_SCALE),
            orderCountCompleted: $orderCountCompleted,
            orderCountVoidedInShift: $orderCountVoided,
            cashMovementCount: $movements->count(),
            reversalCount: $reversalCount,
            channelBreakdown: $channelBreakdown,
            cashRoundingTotal: BcMath::round($roundingTotal, BcMath::MONEY_SCALE),
            nonCashDirectSalesTotal: BcMath::round($nonCashDirect, BcMath::MONEY_SCALE),
            inShiftVoidNonCashDirectTotal: BcMath::round($inShiftVoidNonCashDirect, BcMath::MONEY_SCALE),
            paymentMethodBreakdown: array_values(array_map(
                static fn (array $group): array => [
                    'payment_method' => $group['payment_method'],
                    'tender_count' => $group['tender_count'],
                    'amount_total' => BcMath::round($group['amount_total'], BcMath::MONEY_SCALE),
                    'voided_tender_count' => $group['voided_tender_count'],
                    'voided_amount_total' => BcMath::round($group['voided_amount_total'], BcMath::MONEY_SCALE),
                ],
                $methodBreakdown,
            )),
        );
    }

    /**
     * Live X-Report: summary and segments at the current instant.
     */
    public function xReport(CashierShift $shift): XReportResult
    {
        $t = now();

        return new XReportResult(
            shift: $shift,
            summary: $this->summarise($shift, $t),
            handoverSegments: $this->handoverSegments($shift, $t),
            generatedAt: $t->toIso8601String(),
        );
    }

    /**
     * Handover segments of the shift up to $t, each with its own cash delta.
     *
     * The final segment uses $closingBalance when given (close) and is left
     * open otherwise (X-Report). Frozen handover snapshots are preferred, so
     * a later in-shift void of an earlier segment keeps the telescoping
     * identity: sum(segment variances) === closing - expected.
     *
     * @return list<array<string, mixed>>
     */
    public function handoverSegments(
        CashierShift $shift,
        CarbonInterface $t,
        ?string $closingBalance = null,
    ): array {
        $handovers = $shift->handovers()->orderBy('id')->get();

        $segments = [];
        $start = $shift->started_at;
        $opening = (string) $shift->opening_balance;

        foreach ($handovers as $handover) {
            $end = $handover->counted_at ?? $handover->created_at;
            $delta = $this->cashDelta($shift, $start, $end);
            $expected = BcMath::round(bcadd($opening, $delta['net'], BcMath::SCALE), BcMath::MONEY_SCALE);
            $counted = BcMath::round((string) $handover->amount_counted, BcMath::MONEY_SCALE);

            $segments[] = [
                'handover_id' => (int) $handover->id,
                'from_user_id' => (string) $handover->from_user_id,
                'to_user_id' => (string) $handover->to_user_id,
                'period_start' => $start->toIso8601String(),
                'period_end' => $end->toIso8601String(),
                'opening_balance' => BcMath::round($opening, BcMath::MONEY_SCALE),
                ...$delta,
                'expected_balance' => $expected,
                'counted_amount' => $counted,
                'variance' => BcMath::round(bcsub($counted, $expected, BcMath::SCALE), BcMath::MONEY_SCALE),
            ];

            $start = $end;
            $opening = $counted;
        }

        // No handover means no segment attribution: the shift-level summary
        // already carries the totals (and the PRD example shows []).
        if ($handovers->isEmpty()) {
            return [];
        }

        $delta = $this->cashDelta($shift, $start, $t);
        $expected = BcMath::round(bcadd($opening, $delta['net'], BcMath::SCALE), BcMath::MONEY_SCALE);
        $counted = $closingBalance !== null
            ? BcMath::round($closingBalance, BcMath::MONEY_SCALE)
            : null;

        $segments[] = [
            'handover_id' => null,
            'from_user_id' => null,
            'to_user_id' => null,
            'period_start' => $start->toIso8601String(),
            'period_end' => $t->toIso8601String(),
            'opening_balance' => BcMath::round($opening, BcMath::MONEY_SCALE),
            ...$delta,
            'expected_balance' => $expected,
            'counted_amount' => $counted,
            'variance' => $counted !== null
                ? BcMath::round(bcsub($counted, $expected, BcMath::SCALE), BcMath::MONEY_SCALE)
                : null,
        ];

        return $segments;
    }

    /**
     * Dynamic post-close void block of a frozen Z-Report.
     */
    public function postCloseVoids(CashierShiftReconciliation $reconciliation): PostCloseVoidSummary
    {
        $endedAt = $reconciliation->shift_ended_at;

        $orders = Order::query()
            ->where('cashier_shift_id', $reconciliation->cashier_shift_id)
            ->whereNotNull('voided_at')
            ->where('voided_at', '>', $endedAt)
            ->with('payments')
            ->orderBy('voided_at')
            ->orderBy('id')
            ->get();

        $cashTotal = '0';
        $nonCashDirectTotal = '0';
        $aggregatorTotal = '0';
        $cashOrderCount = 0;
        $rows = [];

        foreach ($orders as $order) {
            $cash = '0';
            $nonCashDirect = '0';
            $aggregator = '0';

            foreach ($order->payments as $payment) {
                $method = (string) $payment->payment_method;

                match (true) {
                    $method === OrderPayment::METHOD_CASH => $cash = bcadd($cash, (string) $payment->amount, BcMath::SCALE),
                    $method === OrderPayment::METHOD_EXTERNAL_AGGREGATOR => $aggregator = bcadd($aggregator, (string) $payment->amount, BcMath::SCALE),
                    default => $nonCashDirect = bcadd($nonCashDirect, (string) $payment->amount, BcMath::SCALE),
                };
            }

            if (bccomp($cash, '0', BcMath::SCALE) > 0) {
                $cashOrderCount++;
            }

            $cashTotal = bcadd($cashTotal, $cash, BcMath::SCALE);
            $nonCashDirectTotal = bcadd($nonCashDirectTotal, $nonCashDirect, BcMath::SCALE);
            $aggregatorTotal = bcadd($aggregatorTotal, $aggregator, BcMath::SCALE);

            $methods = $order->payments->pluck('payment_method')->unique();

            $rows[] = [
                'order_id' => (int) $order->id,
                'order_number' => (string) $order->order_number,
                'payment_method' => $methods->count() > 1 ? 'split' : $methods->first(),
                'grand_total' => BcMath::round((string) $order->grand_total, BcMath::MONEY_SCALE),
                'voided_at' => $order->voided_at?->toIso8601String(),
                'void_reason' => (string) $order->void_reason,
            ];
        }

        $netCash = bcsub(
            BcMath::round((string) $reconciliation->cash_sales_gross, BcMath::SCALE),
            $cashTotal,
            BcMath::SCALE,
        );

        return new PostCloseVoidSummary(
            hasPostCloseVoid: $rows !== [],
            cashOrderCount: $cashOrderCount,
            cashTotal: BcMath::round($cashTotal, BcMath::MONEY_SCALE),
            nonCashDirectTotal: BcMath::round($nonCashDirectTotal, BcMath::MONEY_SCALE),
            aggregatorTotal: BcMath::round($aggregatorTotal, BcMath::MONEY_SCALE),
            netCashSalesAfterPostCloseVoid: BcMath::round($netCash, BcMath::MONEY_SCALE),
            orders: $rows,
        );
    }

    /**
     * Validate and total a denomination breakdown with bcmath.
     *
     * @param  array<int|string, int|string>  $breakdown
     */
    public function denominationTotal(array $breakdown): string
    {
        $total = '0';
        $errors = [];

        foreach ($breakdown as $denomination => $count) {
            $value = (int) $denomination;

            if (! in_array($value, self::DENOMINATIONS, true)) {
                $errors["denomination_breakdown.{$denomination}"][] = 'The denomination is not supported.';

                continue;
            }

            if (! is_numeric($count) || (int) $count < 0) {
                $errors["denomination_breakdown.{$denomination}"][] = 'The denomination count must be a non-negative integer.';

                continue;
            }

            $total = bcadd($total, bcmul((string) $value, (string) (int) $count, BcMath::SCALE), BcMath::SCALE);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return BcMath::round($total, BcMath::MONEY_SCALE);
    }

    /**
     * @param  array<int|string, int|string>  $breakdown
     *
     * @throws DenominationMismatchException
     */
    public function assertDenominationMatches(array $breakdown, string $closingBalance): void
    {
        $total = $this->denominationTotal($breakdown);
        $closing = BcMath::round($closingBalance, BcMath::MONEY_SCALE);

        if (bccomp($total, $closing, BcMath::MONEY_SCALE) !== 0) {
            throw DenominationMismatchException::make($total, $closing);
        }
    }

    /**
     * @param  array<int|string, int|string>|null  $breakdown
     */
    public function assertDenominationMatchesIfPresent(?array $breakdown, string $closingBalance): void
    {
        if ($breakdown === null) {
            return;
        }

        $this->assertDenominationMatches($breakdown, $closingBalance);
    }

    public function requiresVarianceNote(string $variance, string $threshold): bool
    {
        return bccomp(BcMath::abs($variance), $threshold, BcMath::MONEY_SCALE) > 0;
    }

    /**
     * Cash delta of one handover segment: sales completed in the interval
     * minus voids in the interval plus cash-in minus cash-out.
     *
     * @return array{cash_sales: string, in_shift_void_cash: string, cash_in: string, cash_out: string, net: string}
     */
    private function cashDelta(CashierShift $shift, CarbonInterface $from, CarbonInterface $to): array
    {
        $orders = Order::query()
            ->where('cashier_shift_id', $shift->id)
            ->where('settled_after_shift_close', false)
            ->whereIn('status', [
                Order::STATUS_COMPLETED,
                Order::STATUS_PARTIALLY_PAID,
                Order::STATUS_VOIDED,
            ])
            ->where(function ($query) use ($from, $to): void {
                $query->where(function ($inner) use ($from, $to): void {
                    $inner->where('completed_at', '>', $from)->where('completed_at', '<=', $to);
                })->orWhere(function ($inner) use ($from, $to): void {
                    $inner->whereNotNull('voided_at')
                        ->where('voided_at', '>', $from)
                        ->where('voided_at', '<=', $to);
                });
            })
            ->with('payments')
            ->get();

        $sales = '0';
        $voids = '0';

        foreach ($orders as $order) {
            $completedInside = $order->completed_at->greaterThan($from) && $order->completed_at->lessThanOrEqualTo($to);
            $voidedInside = $order->voided_at !== null
                && $order->voided_at->greaterThan($from)
                && $order->voided_at->lessThanOrEqualTo($to);

            foreach ($order->payments as $payment) {
                if ($payment->payment_method !== OrderPayment::METHOD_CASH
                    || $payment->status === OrderPayment::STATUS_VOIDED) {
                    continue;
                }

                if ($completedInside) {
                    $sales = bcadd($sales, (string) $payment->amount, BcMath::SCALE);
                }

                if ($voidedInside) {
                    $voids = bcadd($voids, (string) $payment->amount, BcMath::SCALE);
                }
            }
        }

        $movements = CashierShiftCashMovement::query()
            ->where('cashier_shift_id', $shift->id)
            ->where('occurred_at', '>', $from)
            ->where('occurred_at', '<=', $to)
            ->get(['type', 'amount']);

        $cashIn = '0';
        $cashOut = '0';

        foreach ($movements as $movement) {
            $movement->type === CashierShiftCashMovement::TYPE_CASH_IN
                ? $cashIn = bcadd($cashIn, (string) $movement->amount, BcMath::SCALE)
                : $cashOut = bcadd($cashOut, (string) $movement->amount, BcMath::SCALE);
        }

        $net = bcadd($sales, $cashIn, BcMath::SCALE);
        $net = bcsub($net, $voids, BcMath::SCALE);
        $net = bcsub($net, $cashOut, BcMath::SCALE);

        return [
            'cash_sales' => BcMath::round($sales, BcMath::MONEY_SCALE),
            'in_shift_void_cash' => BcMath::round($voids, BcMath::MONEY_SCALE),
            'cash_in' => BcMath::round($cashIn, BcMath::MONEY_SCALE),
            'cash_out' => BcMath::round($cashOut, BcMath::MONEY_SCALE),
            'net' => BcMath::round($net, BcMath::MONEY_SCALE),
        ];
    }

    /**
     * @return Collection<int, Order>
     */
    private function ordersCompletedUntil(CashierShift $shift, CarbonInterface $t): Collection
    {
        return Order::query()
            ->where('cashier_shift_id', $shift->id)
            ->where('settled_after_shift_close', false)
            ->whereIn('status', [
                Order::STATUS_COMPLETED,
                Order::STATUS_PARTIALLY_PAID,
                Order::STATUS_VOIDED,
            ])
            ->where('completed_at', '<=', $t)
            ->with(['payments' => fn ($query) => $query->orderBy('id')])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, CashierShiftCashMovement>
     */
    private function movementsUntil(CashierShift $shift, CarbonInterface $t): Collection
    {
        return CashierShiftCashMovement::query()
            ->where('cashier_shift_id', $shift->id)
            ->where('occurred_at', '<=', $t)
            ->orderBy('id')
            ->get(['id', 'type', 'amount', 'reverses_movement_id', 'occurred_at']);
    }
}
