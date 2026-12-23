<?php

use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\OrderPayment;
use App\Models\Outlet;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Run a mutation expected to be rejected by a trigger. The nested
 * transaction is a savepoint, so the surrounding test transaction survives
 * the PostgreSQL aborted-transaction state.
 */
function assertMutationRejected(callable $mutation): void
{
    try {
        DB::transaction($mutation);
    } catch (QueryException) {
        return;
    }

    throw new RuntimeException('The database must reject this mutation.');
}

describe('order schema', function () {

    it('keeps the outlet timezone used for business dates', function () {
        // The column predates this feature (default Asia/Makassar); the
        // order engine must read it instead of assuming the app timezone.
        $outlet = Outlet::factory()->create();

        expect($outlet->fresh()->timezone)->toBe('Asia/Makassar');
    });

    it('allows exactly one grace-period order per shift', function () {
        $first = Order::factory()->create(['is_grace_period_order' => true]);

        expect(fn () => Order::factory()->create([
            'cashier_shift_id' => $first->cashier_shift_id,
            'is_grace_period_order' => true,
        ]))->toThrow(QueryException::class);
    });
});

describe('order immutability', function () {

    it('rejects a DELETE of an order at the database level', function () {
        $order = Order::factory()->create();

        assertMutationRejected(fn () => DB::table('orders')->where('id', $order->id)->delete());

        expect(DB::table('orders')->where('id', $order->id)->exists())->toBeTrue();
    });

    it('rejects an UPDATE of a financial snapshot', function () {
        $order = Order::factory()->create();

        assertMutationRejected(
            fn () => DB::table('orders')->where('id', $order->id)->update(['grand_total' => '1.00'])
        );

        expect(DB::table('orders')->where('id', $order->id)->value('grand_total'))
            ->toBe($order->grand_total);
    });

    it('allows only the void transition', function () {
        $order = Order::factory()->create();

        DB::table('orders')->where('id', $order->id)->update([
            'status' => Order::STATUS_VOIDED,
            'voided_at' => now(),
            'void_reason' => 'Salah input',
            'version' => 1,
            'updated_at' => now(),
        ]);

        expect($order->fresh()->status)->toBe(Order::STATUS_VOIDED);
    });

    it('rejects changing a voided order back', function () {
        $order = Order::factory()->create();
        DB::table('orders')->where('id', $order->id)->update([
            'status' => Order::STATUS_VOIDED,
            'void_reason' => 'Salah input',
            'version' => 1,
            'updated_at' => now(),
        ]);

        assertMutationRejected(
            fn () => DB::table('orders')->where('id', $order->id)->update(['status' => Order::STATUS_COMPLETED])
        );

        expect($order->fresh()->status)->toBe(Order::STATUS_VOIDED);
    });

    it('rejects child table mutations', function () {
        $item = OrderItem::factory()->create();
        $payment = OrderPayment::factory()->create(['order_id' => $item->order_id]);

        assertMutationRejected(
            fn () => DB::table('order_items')->where('id', $item->id)->update(['quantity' => 2])
        );
        assertMutationRejected(fn () => DB::table('order_items')->where('id', $item->id)->delete());
        assertMutationRejected(fn () => DB::table('order_payments')->where('id', $payment->id)->delete());

        expect(DB::table('order_items')->where('id', $item->id)->exists())->toBeTrue()
            ->and(DB::table('order_payments')->where('id', $payment->id)->exists())->toBeTrue();
    });

    it('rejects order item modifier mutations', function () {
        $item = OrderItem::factory()->create();
        $group = ModifierGroup::factory()->create();
        $option = ModifierOption::factory()->create(['modifier_group_id' => $group->id]);

        $modifier = OrderItemModifier::query()->create([
            'order_item_id' => $item->id,
            'modifier_group_id' => $group->id,
            'modifier_option_id' => $option->id,
            'group_name_snapshot' => 'Milk',
            'option_name_snapshot' => 'Oat',
            'price_delta_snapshot' => '4000.00',
        ]);

        assertMutationRejected(
            fn () => DB::table('order_item_modifiers')
                ->where('id', $modifier->id)
                ->update(['price_delta_snapshot' => '1.00'])
        );
        assertMutationRejected(
            fn () => DB::table('order_item_modifiers')->where('id', $modifier->id)->delete()
        );

        expect(DB::table('order_item_modifiers')->where('id', $modifier->id)->exists())->toBeTrue();
    });
});
