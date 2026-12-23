<?php

use App\Models\CashierShiftReconciliation;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletPaymentSetting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function assertPaymentMutationRejected(callable $mutation): void
{
    try {
        DB::transaction($mutation);
    } catch (QueryException) {
        return;
    }

    throw new RuntimeException('The database must reject this mutation.');
}

describe('outlet payment settings', function () {

    it('backfills every outlet with safe defaults', function () {
        $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
        $settings = OutletPaymentSetting::query()->where('outlet_id', $outlet->id)->firstOrFail();

        expect($settings->cash_rounding_mode)->toBe('none')
            ->and($settings->enabled_payment_methods)->toBe(['cash', 'qris', 'edc_debit', 'edc_credit', 'bank_transfer'])
            ->and($settings->max_split_payments)->toBe(4)
            ->and($settings->version)->toBe(0)
            ->and($settings->require_reference_for_edc)->toBeFalse();
    });

    it('validates the rounding mode, split limit, version and JSON array', function () {
        $settings = OutletPaymentSetting::factory()->create();

        expect(fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['cash_rounding_mode' => 'nearest_50']))
            ->toThrow(QueryException::class);
        expect(fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['max_split_payments' => 0]))
            ->toThrow(QueryException::class);
        expect(fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['max_split_payments' => 11]))
            ->toThrow(QueryException::class);
        expect(fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['version' => -1]))
            ->toThrow(QueryException::class);
        expect(fn () => DB::table('outlet_payment_settings')->where('id', $settings->id)->update(['enabled_payment_methods' => '"cash"']))
            ->toThrow(QueryException::class);
    });
});

describe('order payments', function () {

    it('gives legacy-shaped rows the manual/captured defaults', function () {
        $order = Order::factory()->create();

        $payment = OrderPayment::query()->create([
            'order_id' => $order->id,
            'payment_method' => OrderPayment::METHOD_CASH,
            'amount' => '15000.00',
            'cash_received' => '20000.00',
            'change_amount' => '5000.00',
            'paid_at' => now(),
        ]);

        expect($payment->fresh()->provider)->toBe('manual')
            ->and($payment->fresh()->payment_status)->toBe('captured')
            ->and($payment->fresh()->reference_number)->toBeNull()
            ->and($payment->fresh()->card_last4)->toBeNull();
    });

    it('accepts the six documented methods and rejects unknown ones', function (string $method) {
        $payment = OrderPayment::factory()->create(['payment_method' => $method]);

        expect($payment->fresh()->payment_method)->toBe($method);
    })->with(['cash', 'qris', 'edc_debit', 'edc_credit', 'bank_transfer', 'external_aggregator']);

    it('rejects an unknown payment method', function () {
        OrderPayment::factory()->create(['payment_method' => 'voucher']);
    })->throws(QueryException::class);

    it('validates card_last4 as exactly four digits', function () {
        OrderPayment::factory()->create(['payment_method' => 'edc_debit', 'card_last4' => '4821']);

        expect(fn () => OrderPayment::factory()->create(['payment_method' => 'edc_debit', 'card_last4' => '4111111111111111']))
            ->toThrow(QueryException::class);
        expect(fn () => OrderPayment::factory()->create(['payment_method' => 'edc_debit', 'card_last4' => '12a4']))
            ->toThrow(QueryException::class);
    });

    it('locks provider and payment status to the manual captured rail', function () {
        expect(fn () => OrderPayment::factory()->create(['provider' => 'xendit']))
            ->toThrow(QueryException::class);
        expect(fn () => OrderPayment::factory()->create(['payment_status' => 'pending']))
            ->toThrow(QueryException::class);
    });

    it('rejects updates of the new columns through the immutability trigger', function () {
        $payment = OrderPayment::factory()->create(['payment_method' => 'qris']);

        assertPaymentMutationRejected(
            fn () => DB::table('order_payments')->where('id', $payment->id)->update(['reference_number' => 'TAMPERED'])
        );
        assertPaymentMutationRejected(
            fn () => DB::table('order_payments')->where('id', $payment->id)->update(['payment_status' => 'captured'])
        );
        assertPaymentMutationRejected(
            fn () => DB::table('order_payments')->where('id', $payment->id)->delete()
        );

        expect($payment->fresh()->reference_number)->toBeNull();
    });
});

describe('cashier shift reconciliation payment columns', function () {

    it('defaults the new settlement columns and keeps the row immutable', function () {
        $reconciliation = CashierShiftReconciliation::factory()->create();

        expect($reconciliation->fresh()->cash_rounding_total)->toBe('0.00')
            ->and($reconciliation->fresh()->non_cash_direct_sales_total)->toBe('0.00')
            ->and($reconciliation->fresh()->in_shift_void_non_cash_direct_total)->toBe('0.00')
            ->and($reconciliation->fresh()->payment_method_breakdown_snapshot)->toBeNull();

        assertPaymentMutationRejected(
            fn () => DB::table('cashier_shift_reconciliations')
                ->where('id', $reconciliation->id)
                ->update(['cash_rounding_total' => '1.00'])
        );
    });
});
