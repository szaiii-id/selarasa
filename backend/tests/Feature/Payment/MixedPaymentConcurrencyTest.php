<?php

use App\DTOs\Order\CheckoutOrderData;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletPaymentSetting;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RefundRestockItem;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\Order\OrderCheckoutService;
use App\Services\Payment\MixedPaymentService;
use App\Support\OrderChannelConfigHash;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for Mixed Split (PRD-SR-PAY-002):
 * #1 cash leg vs QRIS webhook settlement race
 * #2 two parallel QRIS intent creations on the same partially_paid order
 */

beforeEach(function () {
    if (! Schema::hasTable('payment_intents') || ! Schema::hasColumn('payment_intents', 'order_id')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

function mixedRacePhpCommand(): array
{
    static $command = null;

    if ($command === null) {
        $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("bcmath") ? 0 : 1);']);
        $probe->run();
        $command = $probe->isSuccessful()
            ? [PHP_BINARY]
            : [PHP_BINARY, '-d', 'extension=bcmath'];
    }

    return $command;
}

/**
 * @param  array<string, mixed>  $payload
 */
function mixedRaceStartWorker(array $payload): Process
{
    $connection = (string) config('database.default');
    $config = config("database.connections.{$connection}");

    $payload['env'] = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => $connection,
        'DB_HOST' => (string) $config['host'],
        'DB_PORT' => (string) $config['port'],
        'DB_DATABASE' => (string) $config['database'],
        'DB_USERNAME' => (string) $config['username'],
        'DB_PASSWORD' => (string) $config['password'],
        'DB_URL' => '',
    ];

    $process = new Process(
        [
            ...mixedRacePhpCommand(),
            base_path('tests/Support/mixed_payment_race_worker.php'),
            json_encode($payload, JSON_THROW_ON_ERROR),
        ],
        base_path(),
    );
    $process->setTimeout(40);
    $process->start();

    return $process;
}

/**
 * @return array<string, mixed>
 */
function mixedRaceFinishWorker(Process $process): array
{
    try {
        $process->wait();
    } catch (Throwable $exception) {
        $process->stop(1);

        throw new RuntimeException('Worker timed out: '.$exception->getMessage(), 0, $exception);
    }

    $output = trim($process->getOutput());
    $lines = array_values(array_filter(
        preg_split('/\R/', $output) ?: [],
        static fn (string $line): bool => trim($line) !== ''
    ));
    $lastLine = $lines === [] ? null : $lines[array_key_last($lines)];

    if (! $process->isSuccessful() || ! is_string($lastLine)) {
        throw new RuntimeException(sprintf(
            "Worker failed (exit %s).\nstdout: %s\nstderr: %s",
            var_export($process->getExitCode(), true),
            $output,
            trim($process->getErrorOutput()),
        ));
    }

    $decoded = json_decode($lastLine, true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException('Worker returned a non-object result: '.$lastLine);
    }

    /** @var array<string, mixed> $decoded */
    return $decoded;
}

function mixedRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_mixed_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function mixedRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 12.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) mixedRaceProbe()->scalar(
            "select count(*) from pg_stat_activity
             where datname = current_database()
               and wait_event_type = 'Lock'
               and pid <> pg_backend_pid()"
        );

        if ($waiters >= $count) {
            return;
        }

        foreach ($processes as $process) {
            if (! $process->isRunning()) {
                throw new RuntimeException(sprintf(
                    'Worker exited before reaching the lock. stdout: %s stderr: %s',
                    trim($process->getOutput()),
                    trim($process->getErrorOutput()),
                ));
            }
        }

        usleep(50_000);
    }

    throw new RuntimeException("Timed out waiting for {$count} lock waiter(s).");
}

/**
 * @param  list<array<string, mixed>>  $payloads
 * @return list<array<string, mixed>>
 */
function mixedRaceRunTogether(array $fixtures, string $lockTable, int $lockId, array $payloads): array
{
    $workers = [];

    try {
        DB::beginTransaction();
        DB::table($lockTable)->where('id', $lockId)->lockForUpdate()->first();

        foreach ($payloads as $payload) {
            $workers[] = mixedRaceStartWorker([
                'now' => $fixtures['now']->toIso8601String(),
                ...$payload,
            ]);
        }

        mixedRaceWaitForLockWaiters(count($workers), ...$workers);
        DB::rollBack();
    } catch (Throwable $exception) {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }

        throw $exception;
    }

    return array_map(mixedRaceFinishWorker(...), $workers);
}

/**
 * @return array<string, mixed>
 */
function mixedRaceFixtures(): array
{
    $now = now('Asia/Makassar')->setTime(12, 0);
    Carbon::setTestNow($now);

    $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $originalSetting = (array) DB::table('outlet_payment_settings')->where('outlet_id', $outlet->id)->first();

    DB::table('outlet_payment_settings')->where('outlet_id', $outlet->id)->update([
        'gateway_enabled' => true,
        'gateway_provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
        'qris_mode' => OutletPaymentSetting::QRIS_MODE_DYNAMIC_GATEWAY,
        'qris_expiry_seconds' => 300,
        'max_split_payments' => 5,
        'version' => (int) ($originalSetting['version'] ?? 0) + 1,
        'updated_at' => $now,
    ]);

    config()->set('payments.providers.sandbox.default_webhook_profile', 'sandbox_default');
    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-webhook-secret',
    ]);

    $cashier = User::factory()->create([
        'role' => 'cashier',
        'is_active' => true,
        'pin_code' => Hash::make('123456'),
    ]);
    $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

    $shift = Shift::factory()->create(['start_time' => '00:00:00', 'end_time' => '23:59:59']);
    $cashierShift = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier->id,
        'shift_id' => $shift->id,
        'status' => CashierShift::STATUS_OPEN,
        'opening_balance' => '0.00',
        'version' => 0,
    ]);

    $channel = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_DIRECT]);
    $channelConfig = OutletSalesChannel::factory()->create([
        'outlet_id' => $outlet->id,
        'sales_channel_id' => $channel->id,
    ]);

    $product = Product::factory()->create([
        'stock_mode' => 'recipe',
        'is_taxable' => true,
        'is_service_chargeable' => true,
    ]);
    $variant = ProductVariant::factory()->create([
        'product_id' => $product->id,
        'default_price' => '10000.00',
    ]);

    OutletProductVariant::factory()->create([
        'outlet_id' => $outlet->id,
        'product_variant_id' => $variant->id,
        'price' => '25000.00',
        'is_available' => true,
    ]);
    OutletVariantChannelPrice::factory()->create([
        'outlet_id' => $outlet->id,
        'product_variant_id' => $variant->id,
        'sales_channel_id' => $channel->id,
        'price' => '25000.00',
    ]);

    $unit = Unit::factory()->create();
    $material = RawMaterial::factory()->create([
        'base_unit_id' => $unit->id,
        'yield_percent' => '100.00',
    ]);
    OutletIngredient::factory()->create([
        'outlet_id' => $outlet->id,
        'raw_material_id' => $material->id,
        'stock_qty' => '100000.0000',
        'wac_unit_cost' => '2000.00',
        'inventory_value' => '200000000.0000',
        'needs_cost_baseline' => false,
    ]);
    VariantRecipe::factory()->create([
        'product_variant_id' => $variant->id,
        'raw_material_id' => $material->id,
        'unit_id' => $unit->id,
        'net_qty' => '10.0000',
    ]);

    return compact(
        'outlet',
        'originalSetting',
        'cashier',
        'admin',
        'shift',
        'cashierShift',
        'channel',
        'channelConfig',
        'product',
        'variant',
        'unit',
        'material',
        'now',
    );
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function mixedRaceCleanup(array $fixtures): void
{
    DB::transaction(function () use ($fixtures): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        $shiftId = (int) $fixtures['cashierShift']->id;
        $outletId = (int) $fixtures['outlet']->id;
        $productCategoryId = (int) $fixtures['product']->category_id;
        $materialCategoryId = (int) $fixtures['material']->category_id;

        $intentIds = DB::table('payment_intents')->where('cashier_shift_id', $shiftId)->pluck('id')->all();
        $orderIds = DB::table('orders')->where('cashier_shift_id', $shiftId)->pluck('id')->all();
        $itemIds = DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id')->all();
        $refundIds = DB::table('payment_refunds')->whereIn('order_id', $orderIds)->pluck('id')->all();
        $eventIds = DB::table('payment_events')->whereIn('payment_intent_id', $intentIds)->pluck('id')->all();

        DB::table('payment_event_dispatches')
            ->whereIn('payment_event_id', $eventIds)
            ->orWhereIn('payment_intent_id', $intentIds)
            ->delete();
        DB::table('payment_events')->whereIn('id', $eventIds)->delete();
        DB::table('refund_restock_events')->whereIn('refund_restock_item_id', DB::table('refund_restock_items')->whereIn('order_id', $orderIds)->pluck('id')->all())->delete();
        DB::table('refund_restock_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('payment_refund_items')->whereIn('payment_refund_id', $refundIds)->delete();
        DB::table('payment_refunds')->whereIn('id', $refundIds)->delete();
        DB::table('order_payment_events')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_payments')->whereIn('order_id', $orderIds)->delete();
        DB::table('stock_movements')->whereIn('order_item_id', $itemIds)->delete();
        DB::table('order_item_modifiers')->whereIn('order_item_id', $itemIds)->delete();
        DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_voids')->whereIn('order_id', $orderIds)->delete();
        DB::table('payment_intents')->whereIn('id', $intentIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();

        DB::table('stock_movements')->where('raw_material_id', $fixtures['material']->id)->delete();
        DB::table('outlet_ingredients')->where('raw_material_id', $fixtures['material']->id)->delete();
        DB::table('variant_recipes')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('outlet_variant_channel_prices')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('outlet_product_variants')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('product_variants')->where('id', $fixtures['variant']->id)->delete();
        DB::table('products')->where('id', $fixtures['product']->id)->delete();
        DB::table('product_categories')->where('id', $productCategoryId)->delete();
        DB::table('raw_materials')->where('id', $fixtures['material']->id)->delete();
        DB::table('raw_material_categories')->where('id', $materialCategoryId)->delete();
        DB::table('units')->where('id', $fixtures['unit']->id)->delete();
        DB::table('outlet_sales_channels')->where('id', $fixtures['channelConfig']->id)->delete();
        DB::table('sales_channels')->where('id', $fixtures['channel']->id)->delete();
        DB::table('outlet_order_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('cashier_shifts')->where('id', $shiftId)->delete();
        DB::table('shifts')->where('id', $fixtures['shift']->id)->delete();
        DB::table('users')->whereIn('id', [$fixtures['admin']->id, $fixtures['cashier']->id])->delete();
    });

    if ($fixtures['originalSetting'] !== []) {
        DB::table('outlet_payment_settings')->where('outlet_id', $fixtures['outlet']->id)->update($fixtures['originalSetting']);
    }

    DB::purge('pgsql_mixed_probe');
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function mixedRaceCreatePartialOrder(array $fixtures): Order
{
    $channelConfig = OutletSalesChannel::query()->findOrFail($fixtures['channelConfig']->id);
    $channel = SalesChannel::query()->findOrFail($fixtures['channel']->id);
    $hash = OrderChannelConfigHash::make($channelConfig, $channel);

    $data = CheckoutOrderData::fromArray([
        'channel_id' => $fixtures['channel']->id,
        'expected_channel_config_hash' => $hash,
        'expected_grand_total' => '25000.00',
        'items' => [[
            'variant_id' => $fixtures['variant']->id,
            'quantity' => 1,
        ]],
        'payments' => [[
            'payment_method' => 'cash',
            'amount' => '15000.00',
            'cash_received' => '15000.00',
        ]],
        'expected_rounding_mode' => 'none',
    ]);

    return app(OrderCheckoutService::class)->checkout(
        $data,
        (string) Str::uuid(),
        User::query()->findOrFail($fixtures['cashier']->id),
    )->order;
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function mixedRaceCreateCompleteCashOrder(array $fixtures): Order
{
    $channelConfig = OutletSalesChannel::query()->findOrFail($fixtures['channelConfig']->id);
    $channel = SalesChannel::query()->findOrFail($fixtures['channel']->id);
    $hash = OrderChannelConfigHash::make($channelConfig, $channel);

    $data = CheckoutOrderData::fromArray([
        'channel_id' => $fixtures['channel']->id,
        'expected_channel_config_hash' => $hash,
        'expected_grand_total' => '25000.00',
        'items' => [[
            'variant_id' => $fixtures['variant']->id,
            'quantity' => 1,
        ]],
        'payments' => [[
            'payment_method' => 'cash',
            'amount' => '25000.00',
            'cash_received' => '25000.00',
        ]],
        'expected_rounding_mode' => 'none',
    ]);

    return app(OrderCheckoutService::class)->checkout(
        $data,
        (string) Str::uuid(),
        User::query()->findOrFail($fixtures['cashier']->id),
    )->order;
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function mixedRaceDeferredRestock(array $fixtures, Order $order): RefundRestockItem
{
    $payment = OrderPayment::query()->where('order_id', $order->id)->firstOrFail();
    $item = $order->items()->firstOrFail();

    $refund = PaymentRefund::query()->create([
        'uuid' => (string) Str::uuid(),
        'outlet_id' => $fixtures['outlet']->id,
        'payment_intent_id' => null,
        'order_payment_id' => $payment->id,
        'order_id' => $order->id,
        'provider' => 'manual',
        'refund_type' => 'full',
        'amount' => '25000.00',
        'reason' => 'Deferred restock concurrency fixture',
        'status' => 'succeeded',
        'resolution_mode' => 'manual',
        'refund_key' => 'RF-RACE-'.Str::upper(Str::random(12)),
        'idempotency_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', 'race-fixture'),
        'requested_by_user_id' => $fixtures['admin']->id,
        'manual_reference' => 'MAN-RACE',
        'manual_settled_at' => now(),
        'manual_settled_by_user_id' => $fixtures['admin']->id,
        'succeeded_at' => now(),
        'last_synced_at' => now(),
    ]);

    return RefundRestockItem::query()->create([
        'outlet_id' => $fixtures['outlet']->id,
        'order_id' => $order->id,
        'order_item_id' => $item->id,
        'refund_id' => $refund->id,
        'restock_qty' => '1.0000',
        'status' => 'deferred',
        'deferred_reason' => 'baseline_blocked',
        'material_snapshots' => [[
            'raw_material_id' => (int) $fixtures['material']->id,
            'qty_base' => '10.0000',
            'unit_cost_snapshot' => '2000.0000',
            'total_cost' => '20000.00',
            'stock_movement_id' => null,
        ]],
        'requested_by' => $fixtures['admin']->id,
    ]);
}

describe('mixed split multi-process concurrency', function () {
    it('races a cash settlement leg against QRIS webhook settlement with one completed order and no lost money', function () {
        $fixtures = mixedRaceFixtures();

        try {
            $order = mixedRaceCreatePartialOrder($fixtures);
            $shift = CashierShift::query()->findOrFail($fixtures['cashierShift']->id);
            $cashier = User::query()->findOrFail($fixtures['cashier']->id);

            $qrisResult = app(MixedPaymentService::class)->addPayment(
                $shift,
                (int) $order->id,
                ['payment_method' => 'qris_dynamic', 'amount' => '10000.00'],
                (string) Str::uuid(),
                $cashier,
            );
            $intent = $qrisResult['active_payment_intent'];
            expect($intent)->not->toBeNull();

            $results = mixedRaceRunTogether($fixtures, 'outlets', (int) $fixtures['outlet']->id, [
                [
                    'action' => 'webhook_captured',
                    'merchant_order_id' => $intent->merchant_order_id,
                    'event_id' => 'evt-race-'.Str::lower(Str::random(8)),
                    'transaction_id' => $intent->external_payment_id,
                    'gross_amount' => '10000.00',
                ],
                [
                    'action' => 'add_manual_leg',
                    'shift_id' => $fixtures['cashierShift']->id,
                    'user_id' => $fixtures['cashier']->id,
                    'order_id' => $order->id,
                    'idempotency_key' => (string) Str::uuid(),
                    'data' => [
                        'payment_method' => 'cash',
                        'amount' => '10000.00',
                        'cash_received' => '10000.00',
                    ],
                ],
            ]);

            expect(collect($results)->pluck('status')->every(fn ($status) => in_array($status, [200, 201, 409], true)))->toBeTrue();

            $order->refresh()->load('payments');
            $intent->refresh();

            expect($order->status)->toBe('completed')
                ->and((string) $order->paid_amount)->toBe('25000.00')
                ->and((string) $order->remaining_amount)->toBe('0.00')
                ->and($order->payments()->where('status', OrderPayment::STATUS_POSTED)->count())->toBe(2)
                ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1);

            if (($results[1]['status'] ?? null) === 201) {
                // Cash won the race; the late QRIS capture must be parked for BO resolution.
                expect($intent->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED);
            } else {
                expect($results[1]['status'])->toBe(409)
                    ->and($intent->status)->toBe(PaymentIntent::STATUS_SETTLED);
            }
        } finally {
            mixedRaceCleanup($fixtures);
        }
    });

    it('allows exactly one of two parallel QRIS intent creations on the same partially_paid order', function () {
        $fixtures = mixedRaceFixtures();

        try {
            $order = mixedRaceCreatePartialOrder($fixtures);

            $results = mixedRaceRunTogether($fixtures, 'outlets', (int) $fixtures['outlet']->id, [
                [
                    'action' => 'create_qris',
                    'shift_id' => $fixtures['cashierShift']->id,
                    'user_id' => $fixtures['cashier']->id,
                    'order_id' => $order->id,
                    'amount' => '10000.00',
                    'idempotency_key' => (string) Str::uuid(),
                ],
                [
                    'action' => 'create_qris',
                    'shift_id' => $fixtures['cashierShift']->id,
                    'user_id' => $fixtures['cashier']->id,
                    'order_id' => $order->id,
                    'amount' => '10000.00',
                    'idempotency_key' => (string) Str::uuid(),
                ],
            ]);

            $statuses = collect($results)->pluck('status')->sort()->values()->all();

            expect($statuses)->toBe([201, 409])
                ->and(collect($results)->firstWhere('status', 409)['code'] ?? null)->toBe('active_qris_intent_exists')
                ->and(PaymentIntent::query()
                    ->where('order_id', $order->id)
                    ->where('status', PaymentIntent::STATUS_PENDING)
                    ->count())->toBe(1)
                ->and($order->fresh()->status)->toBe('partially_paid');
        } finally {
            mixedRaceCleanup($fixtures);
        }
    });

    it('writes exactly one REFUND_RESTOCK movement when two retries race on the same deferred item', function () {
        $fixtures = mixedRaceFixtures();

        try {
            $order = mixedRaceCreateCompleteCashOrder($fixtures);
            $restockItem = mixedRaceDeferredRestock($fixtures, $order);

            $results = mixedRaceRunTogether($fixtures, 'outlets', (int) $fixtures['outlet']->id, [
                [
                    'action' => 'retry_restock',
                    'outlet_id' => $fixtures['outlet']->id,
                    'item_id' => $restockItem->id,
                    'actor_id' => $fixtures['admin']->id,
                ],
                [
                    'action' => 'retry_restock',
                    'outlet_id' => $fixtures['outlet']->id,
                    'item_id' => $restockItem->id,
                    'actor_id' => $fixtures['admin']->id,
                ],
            ]);

            expect(collect($results)->pluck('status')->all())->toBe([200, 200])
                ->and($restockItem->fresh()->status)->toBe('posted')
                ->and(StockMovement::query()
                    ->where('movement_type', 'REFUND_RESTOCK')
                    ->where('reference_id', 'refund_restock:'.$restockItem->id)
                    ->count())->toBe(1);
        } finally {
            mixedRaceCleanup($fixtures);
        }
    });
});
