<?php

use App\DTOs\Payment\CreatePaymentIntentData;
use App\Models\CashierShift;
use App\Models\OpenBill;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletPaymentSetting;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentIntent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\Dining\OpenBillService;
use App\Services\Payment\PaymentIntentService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for Payment Gateway phase 3
 * (PRD-SR-PAY-003 AC-PAY3-14). No RefreshDatabase: fixtures are committed so
 * separate PHP processes race over the same rows; cleanup is explicit.
 */

beforeEach(function () {
    if (! Schema::hasTable('payment_intents')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

function paymentRacePhpCommand(): array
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
function paymentRaceStartWorker(array $payload): Process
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
            ...paymentRacePhpCommand(),
            base_path('tests/Support/payment_gateway_race_worker.php'),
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
function paymentRaceFinishWorker(Process $process): array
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

function paymentRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function paymentRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) paymentRaceProbe()->scalar(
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
 * @param  array<string, mixed>  $fixtures
 * @param  list<array<string, mixed>>  $payloads
 * @return list<array<string, mixed>>
 */
function paymentRaceRunTogether(array $fixtures, string $lockTable, array $lockWhere, array $payloads): array
{
    $workers = [];

    try {
        DB::beginTransaction();
        $query = DB::table($lockTable);

        foreach ($lockWhere as $column => $value) {
            $query->where($column, $value);
        }

        $query->lockForUpdate()->first();

        foreach ($payloads as $payload) {
            $workers[] = paymentRaceStartWorker([
                'now' => $fixtures['now']->toIso8601String(),
                ...$payload,
            ]);
        }

        paymentRaceWaitForLockWaiters(count($workers), ...$workers);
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

    return array_map(paymentRaceFinishWorker(...), $workers);
}

/**
 * @return array<string, mixed>
 */
function paymentRaceFixtures(): array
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
function paymentRaceCleanup(array $fixtures): void
{
    DB::transaction(function () use ($fixtures): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        $shiftId = (int) $fixtures['cashierShift']->id;
        $outletId = (int) $fixtures['outlet']->id;
        $productCategoryId = (int) $fixtures['product']->category_id;
        $materialCategoryId = (int) $fixtures['material']->category_id;

        $intentIds = DB::table('payment_intents')->where('cashier_shift_id', $shiftId)->pluck('id')->all();
        $orderIds = DB::table('orders')->where('cashier_shift_id', $shiftId)->pluck('id')->all();
        $billIds = DB::table('open_bills')->where('opened_by_shift_id', $shiftId)->pluck('id')->all();
        $groupIds = DB::table('open_bills')->whereIn('id', $billIds)->pluck('split_group_id')->unique()->all();
        $refundIds = DB::table('payment_refunds')->whereIn('payment_intent_id', $intentIds)->pluck('id')->all();
        $eventIds = DB::table('payment_events')->whereIn('payment_intent_id', $intentIds)->pluck('id')->all();
        $itemIds = DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id')->all();
        $billItemIds = DB::table('open_bill_items')->whereIn('open_bill_id', $billIds)->pluck('id')->all();

        DB::table('payment_event_dispatches')
            ->whereIn('payment_event_id', $eventIds)
            ->orWhereIn('payment_intent_id', $intentIds)
            ->delete();
        DB::table('payment_events')->whereIn('id', $eventIds)->delete();
        DB::table('payment_refund_items')->whereIn('payment_refund_id', $refundIds)->delete();
        DB::table('payment_refunds')->whereIn('id', $refundIds)->delete();
        DB::table('payment_settlement_lines')->whereIn('payment_intent_id', $intentIds)->delete();

        DB::table('order_payments')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_item_modifiers')->whereIn('order_item_id', $itemIds)->delete();
        DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_voids')->whereIn('order_id', $orderIds)->delete();
        DB::table('payment_intents')->whereIn('id', $intentIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();

        DB::table('open_bill_events')->whereIn('open_bill_id', $billIds)->delete();
        DB::table('open_bill_item_modifiers')->whereIn('open_bill_item_id', $billItemIds)->delete();
        DB::table('open_bill_item_materials')->whereIn('open_bill_item_id', $billItemIds)->delete();
        DB::table('open_bill_items')->whereIn('open_bill_id', $billIds)->delete();
        DB::table('open_bills')->whereIn('id', $billIds)->delete();
        DB::table('open_bill_groups')->whereIn('id', $groupIds)->delete();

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
        DB::table('outlet_open_bill_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('payment_mdr_rates')->whereIn('created_by_user_id', [$fixtures['admin']->id, $fixtures['cashier']->id])->delete();
        DB::table('cashier_shifts')->where('id', $shiftId)->delete();
        DB::table('shifts')->where('id', $fixtures['shift']->id)->delete();
        DB::table('users')->whereIn('id', [$fixtures['admin']->id, $fixtures['cashier']->id])->delete();
    });

    if ($fixtures['originalSetting'] !== []) {
        DB::table('outlet_payment_settings')->where('outlet_id', $fixtures['outlet']->id)->update($fixtures['originalSetting']);
    }

    DB::purge('pgsql_probe');
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function paymentRaceCreateDirectIntent(array $fixtures): PaymentIntent
{
    $shift = CashierShift::query()->findOrFail($fixtures['cashierShift']->id);
    $cashier = User::query()->findOrFail($fixtures['cashier']->id);

    $result = app(PaymentIntentService::class)->create(
        $shift,
        CreatePaymentIntentData::fromArray([
            'source_type' => 'direct_checkout',
            'sales_channel_id' => $fixtures['channel']->id,
            'expected_grand_total' => '25000.00',
            'items' => [['variant_id' => $fixtures['variant']->id, 'quantity' => 1]],
        ]),
        (string) Str::uuid(),
        $cashier,
    );

    return PaymentIntent::query()->findOrFail($result->intent->id);
}

/**
 * @param  array<string, mixed>  $fixtures
 * @return array{bill: OpenBill, intent: PaymentIntent}
 */
function paymentRaceCreateOpenBillIntent(array $fixtures): array
{
    $shift = CashierShift::query()->findOrFail($fixtures['cashierShift']->id);
    $cashier = User::query()->findOrFail($fixtures['cashier']->id);
    $service = app(OpenBillService::class);

    $bill = $service->open($shift, ['channel_id' => $fixtures['channel']->id], $cashier);
    $service->addItem($shift, $bill->fresh(), [
        'expected_version' => (int) $bill->fresh()->version,
        'variant_id' => $fixtures['variant']->id,
        'quantity' => 1,
        'selected_option_ids' => [],
    ], $cashier);
    $service->fire($shift, $bill->fresh(), (int) $bill->fresh()->version, (string) Str::uuid(), $cashier);
    $bill->refresh();

    $result = app(PaymentIntentService::class)->create(
        $shift,
        CreatePaymentIntentData::fromArray([
            'source_type' => 'open_bill',
            'open_bill_id' => $bill->id,
            'expected_bill_version' => (int) $bill->version,
        ]),
        (string) Str::uuid(),
        $cashier,
    );

    return [
        'bill' => $bill,
        'intent' => PaymentIntent::query()->findOrFail($result->intent->id),
    ];
}

/**
 * @param  array<string, mixed>  $fixtures
 * @return array{intent: PaymentIntent, order: Order, item: OrderItem}
 */
function paymentRaceSettledOrderFixture(array $fixtures, string $amount = '25000.00'): array
{
    $order = Order::factory()->create([
        'outlet_id' => $fixtures['outlet']->id,
        'cashier_shift_id' => $fixtures['cashierShift']->id,
        'cashier_user_id' => $fixtures['cashier']->id,
        'sales_channel_id' => $fixtures['channel']->id,
        'subtotal_amount' => $amount,
        'grand_total' => $amount,
        'completed_at' => $fixtures['now'],
    ]);
    $item = OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $fixtures['product']->id,
        'product_variant_id' => $fixtures['variant']->id,
        'quantity' => 1,
        'unit_price' => $amount,
        'line_subtotal' => $amount,
    ]);

    $uuid = (string) Str::uuid();
    $intent = PaymentIntent::query()->create([
        'uuid' => $uuid,
        'outlet_id' => $fixtures['outlet']->id,
        'cashier_shift_id' => $fixtures['cashierShift']->id,
        'created_by_user_id' => $fixtures['cashier']->id,
        'source_type' => PaymentIntent::SOURCE_DIRECT_CHECKOUT,
        'provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
        'payment_method' => 'qris',
        'merchant_order_id' => 'SR-RACE-'.strtoupper(Str::random(10)),
        'external_payment_id' => 'EXT-RACE-'.strtoupper(Str::random(10)),
        'amount' => $amount,
        'captured_amount' => $amount,
        'snapshot_version' => 1,
        'pricing_snapshot' => ['snapshot_version' => 1, 'pricing' => []],
        'cart_snapshot' => ['items' => []],
        'idempotency_key' => $uuid,
        'request_fingerprint' => hash('sha256', $uuid),
        'status' => PaymentIntent::STATUS_SETTLED,
        'expires_at' => $fixtures['now']->copy()->addMinutes(5),
        'captured_at' => $fixtures['now'],
        'settled_at' => $fixtures['now'],
        'settled_order_id' => $order->id,
    ]);

    return compact('intent', 'order', 'item');
}

afterEach(function () {
    Carbon::setTestNow();
});

describe('payment gateway concurrency (AC-PAY3-14)', function () {

    it('a) two concurrent captured webhooks settle exactly one order', function () {
        $fixtures = paymentRaceFixtures();

        try {
            $intent = paymentRaceCreateDirectIntent($fixtures);

            $results = paymentRaceRunTogether(
                $fixtures,
                'payment_intents',
                ['id' => $intent->id],
                [
                    [
                        'action' => 'webhook_captured',
                        'event_id' => 'evt-race-a1-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                    [
                        'action' => 'webhook_captured',
                        'event_id' => 'evt-race-a2-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                ],
            );

            expect(array_column($results, 'status'))->toBe([200, 200]);

            $fresh = $intent->fresh();
            $orders = Order::query()->where('cashier_shift_id', $fixtures['cashierShift']->id)->count();

            expect($fresh->status)->toBe(PaymentIntent::STATUS_SETTLED)
                ->and($orders)->toBe(1);
        } finally {
            paymentRaceCleanup($fixtures);
        }
    });

    it('b) webhook captured races POS cancel with a deterministic terminal outcome', function () {
        $fixtures = paymentRaceFixtures();

        try {
            $intent = paymentRaceCreateDirectIntent($fixtures);

            $results = paymentRaceRunTogether(
                $fixtures,
                'payment_intents',
                ['id' => $intent->id],
                [
                    [
                        'action' => 'webhook_captured',
                        'event_id' => 'evt-race-b-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                    [
                        'action' => 'pos_cancel',
                        'shift_id' => $fixtures['cashierShift']->id,
                        'user_id' => $fixtures['cashier']->id,
                        'intent_uuid' => $intent->uuid,
                    ],
                ],
            );

            [$webhook, $cancel] = $results;
            expect($webhook['status'])->toBe(200);

            $fresh = $intent->fresh();
            $orderCount = Order::query()->where('cashier_shift_id', $fixtures['cashierShift']->id)->count();

            if ((int) $cancel['status'] === 409) {
                expect($cancel['code'])->toBe('invalid_intent_state')
                    ->and($fresh->status)->toBe(PaymentIntent::STATUS_SETTLED)
                    ->and($orderCount)->toBe(1);
            } else {
                expect($cancel['status'])->toBe(200);

                if ($fresh->status === PaymentIntent::STATUS_CAPTURED_UNSETTLED) {
                    expect($fresh->unsettled_reason)->toBe('late_capture_after_terminal')
                        ->and($orderCount)->toBe(0);
                } else {
                    // Webhook capture won before cancel's local transition;
                    // cancel must not flip a captured/settled intent.
                    expect($fresh->status)->toBe(PaymentIntent::STATUS_SETTLED)
                        ->and($orderCount)->toBe(1);
                }
            }
        } finally {
            paymentRaceCleanup($fixtures);
        }
    });

    it('c) webhook captured races closeShift without deadlock or lost settlement', function () {
        $fixtures = paymentRaceFixtures();

        try {
            $intent = paymentRaceCreateDirectIntent($fixtures);

            $results = paymentRaceRunTogether(
                $fixtures,
                'cashier_shifts',
                ['id' => $fixtures['cashierShift']->id],
                [
                    [
                        'action' => 'webhook_captured',
                        'event_id' => 'evt-race-c-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                    [
                        'action' => 'close_shift',
                        'shift_id' => $fixtures['cashierShift']->id,
                        'user_id' => $fixtures['cashier']->id,
                        'expected_version' => 0,
                        'idempotency_key' => (string) Str::uuid(),
                    ],
                ],
            );

            [$webhook, $close] = $results;
            expect($webhook['status'])->toBe(200);

            $fresh = $intent->fresh();
            $shift = CashierShift::query()->findOrFail($fixtures['cashierShift']->id);
            $orders = Order::query()->where('cashier_shift_id', $fixtures['cashierShift']->id)->count();
            expect($fresh->status)->toBe(PaymentIntent::STATUS_SETTLED)
                ->and($orders)->toBe(1);

            if ((int) $close['status'] === 409) {
                expect($close['code'])->toBe('pending_payment_intents');
            } else {
                expect($close['status'])->toBe(200)
                    ->and($shift->status)->toBe(CashierShift::STATUS_CLOSED);
            }
        } finally {
            paymentRaceCleanup($fixtures);
        }
    });

    it('d) webhook captured races manual open-bill settle with exactly one order', function () {
        $fixtures = paymentRaceFixtures();

        try {
            $open = paymentRaceCreateOpenBillIntent($fixtures);
            $bill = $open['bill'];
            $intent = $open['intent'];
            $billVersion = (int) $bill->version;

            $results = paymentRaceRunTogether(
                $fixtures,
                'cashier_shifts',
                ['id' => $fixtures['cashierShift']->id],
                [
                    [
                        'action' => 'webhook_captured',
                        'event_id' => 'evt-race-d-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                    [
                        'action' => 'manual_open_bill_settle',
                        'shift_id' => $fixtures['cashierShift']->id,
                        'bill_id' => $bill->id,
                        'expected_version' => $billVersion,
                        'expected_grand_total' => '25000.00',
                        'actor_id' => $fixtures['cashier']->id,
                        'idempotency_key' => (string) Str::uuid(),
                    ],
                ],
            );

            [$webhook, $manual] = $results;
            expect($webhook['status'])->toBe(200)
                ->and($manual['status'])->toBe(409);

            $fresh = $intent->fresh();
            $orders = Order::query()->where('cashier_shift_id', $fixtures['cashierShift']->id)->count();

            expect($fresh->status)->toBe(PaymentIntent::STATUS_SETTLED)
                ->and($orders)->toBe(1)
                ->and($bill->fresh()->status)->toBe(OpenBill::STATUS_SETTLED);
        } finally {
            paymentRaceCleanup($fixtures);
        }
    });

    it('e) two concurrent partial refunds cannot exceed captured amount or item quantity', function () {
        $fixtures = paymentRaceFixtures();

        try {
            $amountFixture = paymentRaceSettledOrderFixture($fixtures, '25000.00');
            $amountIntent = $amountFixture['intent'];

            $amountResults = paymentRaceRunTogether(
                $fixtures,
                'outlets',
                ['id' => $fixtures['outlet']->id],
                [
                    [
                        'action' => 'refund_create',
                        'outlet_id' => $fixtures['outlet']->id,
                        'intent_uuid' => $amountIntent->uuid,
                        'actor_id' => $fixtures['admin']->id,
                        'idempotency_key' => (string) Str::uuid(),
                        'data' => [
                            'refund_type' => 'partial',
                            'amount' => '13000.00',
                            'reason' => 'Race partial amount',
                        ],
                    ],
                    [
                        'action' => 'refund_create',
                        'outlet_id' => $fixtures['outlet']->id,
                        'intent_uuid' => $amountIntent->uuid,
                        'actor_id' => $fixtures['admin']->id,
                        'idempotency_key' => (string) Str::uuid(),
                        'data' => [
                            'refund_type' => 'partial',
                            'amount' => '13000.00',
                            'reason' => 'Race partial amount',
                        ],
                    ],
                ],
            );

            $amountStatuses = array_column($amountResults, 'status');
            sort($amountStatuses);
            expect($amountStatuses)->toBe([201, 409]);

            $rejectedAmount = collect($amountResults)->firstWhere('status', 409);
            expect($rejectedAmount['code'])->toBe('refund_exceeds_amount');

            $quantityFixture = paymentRaceSettledOrderFixture($fixtures, '25000.00');
            $quantityIntent = $quantityFixture['intent'];
            $item = $quantityFixture['item'];

            $quantityResults = paymentRaceRunTogether(
                $fixtures,
                'outlets',
                ['id' => $fixtures['outlet']->id],
                [
                    [
                        'action' => 'refund_create',
                        'outlet_id' => $fixtures['outlet']->id,
                        'intent_uuid' => $quantityIntent->uuid,
                        'actor_id' => $fixtures['admin']->id,
                        'idempotency_key' => (string) Str::uuid(),
                        'data' => [
                            'refund_type' => 'partial',
                            'amount' => '2000.00',
                            'reason' => 'Race partial quantity',
                            'items' => [[
                                'order_item_id' => $item->id,
                                'quantity' => 1,
                                'amount' => '2000.00',
                            ]],
                        ],
                    ],
                    [
                        'action' => 'refund_create',
                        'outlet_id' => $fixtures['outlet']->id,
                        'intent_uuid' => $quantityIntent->uuid,
                        'actor_id' => $fixtures['admin']->id,
                        'idempotency_key' => (string) Str::uuid(),
                        'data' => [
                            'refund_type' => 'partial',
                            'amount' => '2000.00',
                            'reason' => 'Race partial quantity',
                            'items' => [[
                                'order_item_id' => $item->id,
                                'quantity' => 1,
                                'amount' => '2000.00',
                            ]],
                        ],
                    ],
                ],
            );

            $quantityStatuses = array_column($quantityResults, 'status');
            sort($quantityStatuses);
            expect($quantityStatuses)->toBe([201, 409]);

            $rejectedQuantity = collect($quantityResults)->firstWhere('status', 409);
            expect($rejectedQuantity['code'])->toBe('refund_item_exceeds_quantity');
        } finally {
            paymentRaceCleanup($fixtures);
        }
    });

    it('f) webhook captured races TX B without overwriting terminal status or qr_string', function () {
        $fixtures = paymentRaceFixtures();

        try {
            $intent = paymentRaceCreateDirectIntent($fixtures);

            // Simulate an intent restored to the exact TX A state.
            DB::table('payment_intents')->where('id', $intent->id)->update([
                'qr_string' => null,
                'qr_image_url' => null,
                'provider_expires_at' => null,
            ]);

            $results = paymentRaceRunTogether(
                $fixtures,
                'payment_intents',
                ['id' => $intent->id],
                [
                    [
                        'action' => 'webhook_captured',
                        'event_id' => 'evt-race-f-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                    [
                        'action' => 'txb_complete',
                        'intent_id' => $intent->id,
                        'external_payment_id' => $intent->external_payment_id,
                        'qr_string' => 'TXB-QR-RACE',
                        'provider_expires_at' => $fixtures['now']->copy()->addMinutes(5)->toDateTimeImmutable()->format(DATE_ATOM),
                    ],
                ],
            );

            expect(array_column($results, 'status'))->toBe([200, 200]);

            $fresh = $intent->fresh();
            $orders = Order::query()->where('cashier_shift_id', $fixtures['cashierShift']->id)->count();

            expect($fresh->status)->toBe(PaymentIntent::STATUS_SETTLED)
                ->and($orders)->toBe(1);

            // Sequential check: if the webhook commits first, TX B must not
            // write qr_string onto a non-pending terminal intent.
            $second = paymentRaceCreateDirectIntent($fixtures);
            DB::table('payment_intents')->where('id', $second->id)->update([
                'qr_string' => null,
                'qr_image_url' => null,
                'provider_expires_at' => null,
            ]);

            $webhookPayload = [
                'action' => 'webhook_captured',
                'event_id' => 'evt-race-f2-'.Str::lower(Str::random(6)),
                'merchant_order_id' => $second->merchant_order_id,
                'transaction_id' => $second->external_payment_id,
                'gross_amount' => '25000.00',
            ];
            $webhookWorker = paymentRaceStartWorker(['now' => $fixtures['now']->toIso8601String(), ...$webhookPayload]);
            $webhookResult = paymentRaceFinishWorker($webhookWorker);
            expect($webhookResult['status'])->toBe(200);

            $txbWorker = paymentRaceStartWorker([
                'now' => $fixtures['now']->toIso8601String(),
                'action' => 'txb_complete',
                'intent_id' => $second->id,
                'external_payment_id' => $second->external_payment_id,
                'qr_string' => 'TXB-QR-LATE',
                'provider_expires_at' => $fixtures['now']->copy()->addMinutes(5)->toDateTimeImmutable()->format(DATE_ATOM),
            ]);
            $txbResult = paymentRaceFinishWorker($txbWorker);
            expect($txbResult['status'])->toBe(200);

            $secondFresh = $second->fresh();
            expect($secondFresh->status)->toBe(PaymentIntent::STATUS_SETTLED)
                ->and($secondFresh->qr_string)->toBeNull();
        } finally {
            paymentRaceCleanup($fixtures);
        }
    });

    it('g) concurrent global MDR writes serialize on payment_global_locks without overlap', function () {
        $fixtures = paymentRaceFixtures();

        try {
            $payload = [
                'action' => 'mdr_create',
                'outlet_id' => $fixtures['outlet']->id,
                'actor_id' => $fixtures['admin']->id,
                'data' => [
                    'outlet_id' => null,
                    'provider' => 'midtrans',
                    'payment_method' => 'qris',
                    'min_amount' => '0.00',
                    'max_amount' => '100000.00',
                    'percent_rate' => '0.0000',
                    'fixed_fee' => '0.00',
                    'effective_from' => $fixtures['now']->toIso8601String(),
                    'effective_to' => null,
                    'notes' => 'Race global MDR',
                ],
            ];

            $results = paymentRaceRunTogether(
                $fixtures,
                'payment_global_locks',
                ['scope_key' => 'mdr_rates_global'],
                [$payload, $payload],
            );

            $statuses = array_column($results, 'status');
            sort($statuses);

            expect($statuses)->toBe([201, 422]);

            $rejected = collect($results)->firstWhere('status', 422);
            expect($rejected['code'])->toBe('mdr_rate_overlap');

            $created = DB::table('payment_mdr_rates')
                ->whereNull('outlet_id')
                ->where('created_by_user_id', $fixtures['admin']->id)
                ->count();

            expect($created)->toBe(1);
        } finally {
            paymentRaceCleanup($fixtures);
        }
    });
});
