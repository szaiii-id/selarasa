<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\User;
use App\Support\OrderChannelConfigHash;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * These tests intentionally do NOT use RefreshDatabase: fixtures are
 * committed so two separate PHP processes can race over the same shift,
 * each with its own database session and short lock/statement timeouts.
 * Cleanup is explicit so committed rows never leak into other tests.
 */

beforeEach(function () {
    if (! Schema::hasTable('orders')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function orderRacePhpCommand(): array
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
function orderRaceStartWorker(array $payload): Process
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
            ...orderRacePhpCommand(),
            base_path('tests/Support/order_checkout_race_worker.php'),
            json_encode($payload, JSON_THROW_ON_ERROR),
        ],
        base_path(),
    );
    $process->setTimeout(30);
    $process->start();

    return $process;
}

/**
 * @return array<string, mixed>
 */
function orderRaceFinishWorker(Process $process): array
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

/**
 * Dedicated connection for pg_stat_activity: PostgreSQL caches the backend
 * snapshot for a transaction, so the lock holder itself would never see the
 * waiting sessions.
 */
function orderRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function orderRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) orderRaceProbe()->scalar(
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
 * @return array<string, mixed>
 */
function orderRaceFixtures(Carbon $now): array
{
    $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();

    // A sequence row from an earlier failed run would shift the expected
    // order numbers; the race owns this outlet's sequence for its duration.
    DB::table('outlet_order_sequences')->where('outlet_id', $outlet->id)->delete();

    $user = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]);

    $shift = Shift::factory()->create([
        'start_time' => '08:00:00',
        'end_time' => '17:00:00',
    ]);

    $cashierShift = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $user->id,
        'shift_id' => $shift->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    $channel = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_DIRECT]);
    $channelConfig = OutletSalesChannel::factory()->create([
        'outlet_id' => $outlet->id,
        'sales_channel_id' => $channel->id,
    ]);

    $product = Product::factory()->create(['stock_mode' => 'none']);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id]);

    OutletProductVariant::factory()->create([
        'outlet_id' => $outlet->id,
        'product_variant_id' => $variant->id,
        'price' => '25000.00',
    ]);
    OutletVariantChannelPrice::factory()->create([
        'outlet_id' => $outlet->id,
        'product_variant_id' => $variant->id,
        'sales_channel_id' => $channel->id,
        'price' => '25000.00',
    ]);

    $order = [
        'channel_id' => $channel->id,
        'expected_channel_config_hash' => OrderChannelConfigHash::make($channelConfig, $channel),
        'expected_grand_total' => '25000.00',
        'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        'payments' => [['payment_method' => 'cash', 'amount' => '25000.00', 'cash_received' => '100000.00']],
    ];

    return compact(
        'outlet',
        'now',
        'user',
        'shift',
        'cashierShift',
        'channel',
        'channelConfig',
        'product',
        'variant',
        'order',
    );
}

/**
 * Starts two checkout workers, queues them on the shift row lock, releases
 * them together and collects both results.
 *
 * @param  array<string, mixed>  $fixtures
 * @return list<array<string, mixed>>
 */
function orderRaceRunTwo(array $fixtures): array
{
    $workers = [];

    try {
        DB::beginTransaction();
        DB::table('cashier_shifts')->where('id', $fixtures['cashierShift']->id)->lockForUpdate()->first();

        foreach ([1, 2] as $attempt) {
            $workers[] = orderRaceStartWorker([
                'now' => $fixtures['now']->toIso8601String(),
                'user_id' => $fixtures['user']->id,
                'order' => $fixtures['order'],
                'idempotency_key' => (string) Str::uuid(),
            ]);
        }

        orderRaceWaitForLockWaiters(2, ...$workers);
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

    return array_map(orderRaceFinishWorker(...), $workers);
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function orderRaceCleanup(array $fixtures): void
{
    $productCategoryId = (int) $fixtures['product']->category_id;

    DB::transaction(function () use ($fixtures, $productCategoryId): void {
        // Order tables reject DELETE via trigger; connect as a replica just
        // for the cleanup of committed test fixtures.
        DB::statement('SET LOCAL session_replication_role = replica');

        $orderIds = DB::table('orders')
            ->where('cashier_shift_id', $fixtures['cashierShift']->id)
            ->pluck('id');

        DB::table('order_voids')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_payments')->whereIn('order_id', $orderIds)->delete();
        $itemIds = DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id');
        DB::table('order_item_modifiers')->whereIn('order_item_id', $itemIds)->delete();
        DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();
        DB::table('outlet_order_sequences')->where('outlet_id', $fixtures['outlet']->id)->delete();

        DB::table('outlet_variant_channel_prices')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('outlet_product_variants')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('product_variants')->where('id', $fixtures['variant']->id)->delete();
        DB::table('products')->where('id', $fixtures['product']->id)->delete();
        DB::table('product_categories')->where('id', $productCategoryId)->delete();
        DB::table('outlet_sales_channels')->where('id', $fixtures['channelConfig']->id)->delete();
        DB::table('sales_channels')->where('id', $fixtures['channel']->id)->delete();
        DB::table('cashier_shifts')->where('id', $fixtures['cashierShift']->id)->delete();
        DB::table('shifts')->where('id', $fixtures['shift']->id)->delete();
        DB::table('users')->where('id', $fixtures['user']->id)->delete();
    });

    DB::purge('pgsql_probe');
}

describe('order checkout under concurrency', function () {

    it('allows exactly one grace-period order when two checkouts race', function () {
        $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
        $fixtures = orderRaceFixtures(now($outlet->timezone)->setTime(18, 0));

        try {
            $results = orderRaceRunTwo($fixtures);

            $statuses = array_map(static fn (array $result): int => (int) $result['status'], $results);
            sort($statuses);

            $rejected = array_values(array_filter(
                $results,
                static fn (array $result): bool => (int) $result['status'] === 409
            ))[0] ?? null;

            expect($statuses)->toBe([201, 409])
                ->and($rejected['code'] ?? null)->toBe('grace_period_exhausted')
                ->and(Order::query()->where('cashier_shift_id', $fixtures['cashierShift']->id)->count())->toBe(1)
                ->and(Order::query()->where('cashier_shift_id', $fixtures['cashierShift']->id)->value('is_grace_period_order'))->toBeTrue();
        } finally {
            orderRaceCleanup($fixtures);
        }
    });

    it('gives concurrent checkouts distinct sequential order numbers', function () {
        $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
        $fixtures = orderRaceFixtures(now($outlet->timezone)->setTime(12, 0));

        try {
            $results = orderRaceRunTwo($fixtures);

            $numbers = collect($results)->pluck('order_number')->sort()->values();
            $prefix = "ORD-{$outlet->code}-{$fixtures['now']->format('Ymd')}-";

            expect(collect($results)->pluck('status')->unique()->all())->toBe([201])
                ->and($numbers->all())->toBe([$prefix.'0001', $prefix.'0002'])
                ->and(Order::query()->where('cashier_shift_id', $fixtures['cashierShift']->id)->count())->toBe(2);
        } finally {
            orderRaceCleanup($fixtures);
        }
    });
});
