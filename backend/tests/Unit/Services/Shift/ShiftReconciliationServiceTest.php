<?php

use App\Enums\Role;
use App\Exceptions\DenominationMismatchException;
use App\Models\CashierShift;
use App\Models\CashierShiftCashMovement;
use App\Models\CashierShiftHandover;
use App\Models\CashierShiftReconciliation;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\User;
use App\Services\Shift\ShiftReconciliationService;
use App\Support\BcMath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $this->cashier = User::factory()->create(['role' => Role::Cashier->value]);
    $this->channel = SalesChannel::factory()->create();

    $this->shift = CashierShift::factory()->create([
        'outlet_id' => $this->outlet->id,
        'user_id' => $this->cashier->id,
        'shift_id' => Shift::factory(),
        'opening_balance' => '300000.00',
        'started_at' => Carbon::parse('2026-12-23 08:00:00'),
        'status' => CashierShift::STATUS_OPEN,
    ]);

    $this->service = app(ShiftReconciliationService::class);

    $this->makeOrder = function (
        string $completedAt,
        string $amount,
        string $method = 'cash',
        ?string $voidedAt = null,
        string $channelCode = 'dine_in',
    ): Order {
        $order = Order::factory()->create([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $this->shift->id,
            'cashier_user_id' => $this->cashier->id,
            'sales_channel_id' => $this->channel->id,
            'grand_total' => $amount,
            'completed_at' => Carbon::parse($completedAt),
            'voided_at' => $voidedAt !== null ? Carbon::parse($voidedAt) : null,
            'channel_code_snapshot' => $channelCode,
            'channel_type_snapshot' => $method === 'cash' ? 'direct' : 'aggregator',
        ]);

        OrderPayment::factory()->create([
            'order_id' => $order->id,
            'payment_method' => $method,
            'amount' => $amount,
            // Cash received must never drive the expected balance.
            'cash_received' => $method === 'cash' ? bcadd($amount, '50000.00', 2) : null,
            'change_amount' => $method === 'cash' ? '50000.00' : '0.00',
        ]);

        return $order;
    };

    $this->makeMovement = function (string $occurredAt, string $type, string $amount): CashierShiftCashMovement {
        return CashierShiftCashMovement::factory()->create([
            'outlet_id' => $this->outlet->id,
            'cashier_shift_id' => $this->shift->id,
            'type' => $type,
            'amount' => $amount,
            'occurred_at' => Carbon::parse($occurredAt),
        ]);
    };
});

describe('point-in-time summary', function () {

    it('matches Example A and never uses cash_received', function () {
        ($this->makeOrder)('2026-12-23 09:00:00', '98090.00');
        ($this->makeOrder)('2026-12-23 10:00:00', '50000.00');
        ($this->makeOrder)('2026-12-23 11:00:00', '71910.00');
        ($this->makeOrder)('2026-12-23 12:00:00', '45000.00', voidedAt: '2026-12-23 15:00:00');
        ($this->makeOrder)('2026-12-23 13:00:00', '60000.00', method: 'external_aggregator', channelCode: 'gofood');
        ($this->makeOrder)('2026-12-23 13:30:00', '50000.00', method: 'external_aggregator', channelCode: 'gofood');
        ($this->makeMovement)('2026-12-23 14:00:00', 'CASH_IN', '100000.00');
        ($this->makeMovement)('2026-12-23 14:30:00', 'CASH_OUT', '45000.00');
        // After t: must not count.
        ($this->makeMovement)('2026-12-23 21:00:00', 'CASH_IN', '999.00');

        $summary = $this->service->summarise($this->shift, Carbon::parse('2026-12-23 20:00:00'));

        expect($summary->cashSalesGross)->toBe('220000.00')
            ->and($summary->inShiftVoidCashTotal)->toBe('45000.00')
            ->and($summary->aggregatorSalesTotal)->toBe('110000.00')
            ->and($summary->cashInTotal)->toBe('100000.00')
            ->and($summary->cashOutTotal)->toBe('45000.00')
            ->and($summary->expectedBalance)->toBe('575000.00')
            ->and($summary->orderCountCompleted)->toBe(5)
            ->and($summary->orderCountVoidedInShift)->toBe(1)
            ->and($summary->cashMovementCount)->toBe(2)
            ->and($summary->channelBreakdown)->toHaveCount(2)
            ->and($this->service->requiresVarianceNote(bcsub('570000.00', $summary->expectedBalance, 2), '0.00'))->toBeTrue();
    });

    it('treats an order voided after t as still active at t', function () {
        ($this->makeOrder)('2026-12-23 09:00:00', '40000.00', voidedAt: '2026-12-23 21:00:00');

        $atT = $this->service->summarise($this->shift, Carbon::parse('2026-12-23 20:00:00'));
        $after = $this->service->summarise($this->shift, Carbon::parse('2026-12-23 22:00:00'));

        expect($atT->cashSalesGross)->toBe('40000.00')
            ->and($atT->inShiftVoidCashTotal)->toBe('0.00')
            ->and($after->cashSalesGross)->toBe('0.00')
            ->and($after->inShiftVoidCashTotal)->toBe('40000.00');
    });

    it('keeps handover segments telescoping (Example B)', function () {
        // Segment A: 220000 cash sales (including order #101), cash out 20000.
        ($this->makeOrder)('2026-12-23 09:00:00', '180000.00');
        $order101 = ($this->makeOrder)('2026-12-23 09:30:00', '40000.00', voidedAt: '2026-12-23 12:00:00');
        ($this->makeMovement)('2026-12-23 09:45:00', 'CASH_OUT', '20000.00');

        CashierShiftHandover::factory()->create([
            'cashier_shift_id' => $this->shift->id,
            'amount_counted' => '495000.00',
            'counted_at' => Carbon::parse('2026-12-23 10:00:00'),
        ]);

        // Segment B: 150000 new sales, order #101 voided, cash out 10000.
        ($this->makeOrder)('2026-12-23 11:00:00', '150000.00');
        ($this->makeMovement)('2026-12-23 12:30:00', 'CASH_OUT', '10000.00');

        $t = Carbon::parse('2026-12-23 13:00:00');
        $segments = $this->service->handoverSegments($this->shift, $t, '597000.00');
        $summary = $this->service->summarise($this->shift, $t);

        $segmentSum = array_reduce(
            $segments,
            static fn (string $carry, array $segment): string => bcadd($carry, (string) $segment['variance'], 8),
            '0',
        );

        expect($segments)->toHaveCount(2)
            ->and($segments[0]['expected_balance'])->toBe('500000.00')
            ->and($segments[0]['variance'])->toBe('-5000.00')
            ->and($segments[1]['expected_balance'])->toBe('595000.00')
            ->and($segments[1]['variance'])->toBe('2000.00')
            ->and($summary->expectedBalance)->toBe('600000.00')
            ->and(bcsub('597000.00', $summary->expectedBalance, 2))->toBe('-3000.00')
            ->and(BcMath::round($segmentSum, 2))->toBe('-3000.00')
            ->and($order101->id)->toBeGreaterThan(0);
    });
});

describe('denominations', function () {

    it('totals the supported Rupiah denominations exactly', function () {
        $breakdown = [100000 => 4, 50000 => 3, 10000 => 2];

        expect($this->service->denominationTotal($breakdown))->toBe('570000.00');

        $this->service->assertDenominationMatches($breakdown, '570000.00');

        expect(fn () => $this->service->assertDenominationMatches($breakdown, '569999.00'))
            ->toThrow(DenominationMismatchException::class);
    });

    it('rejects unsupported denominations and negative counts', function () {
        expect(fn () => $this->service->denominationTotal([12345 => 1]))
            ->toThrow(ValidationException::class);
        expect(fn () => $this->service->denominationTotal([100000 => -1]))
            ->toThrow(ValidationException::class);
    });
});

describe('post-close voids', function () {

    it('computes the dynamic correction block without touching the Z-Report', function () {
        $order = ($this->makeOrder)('2026-12-23 19:00:00', '50000.00', voidedAt: '2026-12-23 21:00:00');

        $reconciliation = CashierShiftReconciliation::factory()->create([
            'cashier_shift_id' => $this->shift->id,
            'outlet_id' => $this->outlet->id,
            'cash_sales_gross' => '220000.00',
            'shift_ended_at' => Carbon::parse('2026-12-23 20:00:00'),
        ]);

        $before = $reconciliation->only(['cash_sales_gross', 'expected_balance', 'closing_balance', 'variance']);
        $block = $this->service->postCloseVoids($reconciliation);

        expect($block->hasPostCloseVoid)->toBeTrue()
            ->and($block->cashOrderCount)->toBe(1)
            ->and($block->cashTotal)->toBe('50000.00')
            ->and($block->aggregatorTotal)->toBe('0.00')
            ->and($block->netCashSalesAfterPostCloseVoid)->toBe('170000.00')
            ->and($block->orders[0]['order_id'])->toBe($order->id)
            ->and($reconciliation->fresh()->only(['cash_sales_gross', 'expected_balance', 'closing_balance', 'variance']))->toBe($before);
    });
});
