<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\Outlet;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletSelfOrderSetting;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\SelfOrderEvent;
use App\Models\SelfOrderRequest;
use App\Models\Shift;
use App\Models\User;
use App\Services\SelfOrder\SelfOrderService;
use App\Services\SelfOrder\TableQrService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for Self Order (PRD-SR-SO-001).
 * No RefreshDatabase: fixtures are committed so separate PHP processes race
 * over the same rows; cleanup is explicit.
 */

function selfOrderRacePhpCommand(): array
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
function selfOrderRaceStartWorker(array $payload): Process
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
        'SELF_ORDER_ENABLED' => 'true',
        'SELF_ORDER_TRACKING_HMAC_KEY' => 'test-self-order-race-secret',
        'SELF_ORDER_PUBLIC_BASE_URL' => 'https://pos.example.test',
    ];

    $process = new Process(
        [
            ...selfOrderRacePhpCommand(),
            base_path('tests/Support/self_order_race_worker.php'),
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
function selfOrderRaceFinishWorker(Process $process): array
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

    return $decoded;
}

function selfOrderRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function selfOrderRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) selfOrderRaceProbe()->scalar(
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
 * @param  list<array<string, mixed>>  $workerPayloads
 * @return list<array<string, mixed>>
 */
function selfOrderRaceRunTogether(string $lockTable, int $lockId, array $workerPayloads): array
{
    $workers = [];

    try {
        DB::beginTransaction();
        DB::table($lockTable)->where('id', $lockId)->lockForUpdate()->first();

        foreach ($workerPayloads as $payload) {
            $workers[] = selfOrderRaceStartWorker($payload);
        }

        selfOrderRaceWaitForLockWaiters(count($workers), ...$workers);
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

    return array_map(selfOrderRaceFinishWorker(...), $workers);
}

/**
 * @return array<string, mixed>
 */
function selfOrderRaceFixtures(int $maxPending = 3): array
{
    if (! Schema::hasTable('self_order_requests')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    config()->set('self_order.enabled', true);
    config()->set('self_order.public_base_url', 'https://pos.example.test');
    config()->set('self_order.tracking_hmac_key', 'test-self-order-race-secret');

    $outlet = Outlet::factory()->create(['code' => 'SO-'.Str::upper(Str::random(8))]);
    $cashier = User::factory()->create(['role' => Role::Cashier->value]);
    $masterShift = Shift::factory()->create(['start_time' => '00:00:00', 'end_time' => '23:59:59']);
    $cashierShift = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier->id,
        'shift_id' => $masterShift->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);
    $channel = SalesChannel::factory()->create();
    OutletSalesChannel::factory()->create([
        'outlet_id' => $outlet->id,
        'sales_channel_id' => $channel->id,
    ]);
    $category = ProductCategory::factory()->create();
    $product = Product::factory()->create([
        'category_id' => $category->id,
        'stock_mode' => 'none',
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
        'is_available_on_channel' => true,
    ]);
    $area = DiningArea::factory()->create(['outlet_id' => $outlet->id]);
    $table = DiningTable::factory()->create([
        'outlet_id' => $outlet->id,
        'dining_area_id' => $area->id,
        'code' => 'A01',
        'name' => 'Meja A01',
    ]);
    OutletSelfOrderSetting::query()->updateOrCreate(
        ['outlet_id' => $outlet->id],
        [
            'self_order_enabled' => true,
            'self_order_require_confirmation' => true,
            'self_order_sales_channel_id' => $channel->id,
            'max_pending_per_table' => $maxPending,
            'max_items_per_request' => 30,
            'request_ttl_minutes' => 30,
        ],
    );
    $qr = app(TableQrService::class)->generate((int) $outlet->id, (int) $table->id, $cashier)['token'];

    return compact(
        'outlet', 'cashier', 'masterShift', 'cashierShift', 'channel',
        'category', 'product', 'variant', 'area', 'table', 'qr',
    ) + ['maxPending' => $maxPending];
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function selfOrderRaceCleanup(array $fixtures): void
{
    $outletId = (int) $fixtures['outlet']->id;

    DB::transaction(function () use ($fixtures, $outletId): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        $requestIds = DB::table('self_order_requests')->where('outlet_id', $outletId)->pluck('id')->all();
        if ($requestIds !== []) {
            DB::table('self_order_request_items')->whereIn('self_order_request_id', $requestIds)->delete();
            DB::table('self_order_events')->whereIn('self_order_request_id', $requestIds)->delete();
        }
        DB::table('self_order_events')->where('outlet_id', $outletId)->delete();
        DB::table('self_order_requests')->where('outlet_id', $outletId)->delete();
        DB::table('table_qr_tokens')->where('outlet_id', $outletId)->delete();

        $billIds = DB::table('open_bills')->where('outlet_id', $outletId)->pluck('id')->all();
        if ($billIds !== []) {
            $itemIds = DB::table('open_bill_items')->whereIn('open_bill_id', $billIds)->pluck('id')->all();
            DB::table('open_bill_events')->whereIn('open_bill_id', $billIds)->delete();
            if ($itemIds !== []) {
                DB::table('open_bill_item_materials')->whereIn('open_bill_item_id', $itemIds)->delete();
                DB::table('open_bill_item_modifiers')->whereIn('open_bill_item_id', $itemIds)->delete();
            }
            DB::table('open_bill_items')->whereIn('open_bill_id', $billIds)->delete();
            DB::table('open_bills')->whereIn('id', $billIds)->delete();
        }
        DB::table('open_bill_groups')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_open_bill_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_self_order_settings')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_dining_settings')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_variant_channel_prices')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_product_variants')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_sales_channels')->where('outlet_id', $outletId)->delete();
        DB::table('product_variants')->where('id', (int) $fixtures['variant']->id)->delete();
        DB::table('products')->where('id', (int) $fixtures['product']->id)->delete();
        DB::table('product_categories')->where('id', (int) $fixtures['category']->id)->delete();
        DB::table('dining_tables')->where('id', (int) $fixtures['table']->id)->delete();
        DB::table('dining_areas')->where('id', (int) $fixtures['area']->id)->delete();
        DB::table('cashier_shifts')->where('id', (int) $fixtures['cashierShift']->id)->delete();
        DB::table('shifts')->where('id', (int) $fixtures['masterShift']->id)->delete();
        DB::table('sales_channels')->where('id', (int) $fixtures['channel']->id)->delete();
        DB::table('users')->where('id', (string) $fixtures['cashier']->id)->delete();
        DB::table('outlets')->where('id', $outletId)->delete();
    });

    DB::purge('pgsql_probe');
}

/**
 * @param  array<string, mixed>  $fixtures
 * @return array<string, mixed>
 */
function selfOrderRacePayload(array $fixtures): array
{
    return [
        'guest_name' => 'Race Guest',
        'order_note' => null,
        'expected_total' => '25000.00',
        'items' => [[
            'product_ref' => $fixtures['product']->public_id,
            'variant_ref' => $fixtures['variant']->public_id,
            'qty' => 1,
            'modifiers' => [],
            'item_note' => null,
        ]],
    ];
}

/**
 * @param  array<string, mixed>  $fixtures
 * @return array<string, mixed>
 */
function selfOrderRaceCreatePendingRequest(array $fixtures): array
{
    $service = app(SelfOrderService::class);
    $qr = app(TableQrService::class)->findActiveByToken((string) $fixtures['qr']);
    $result = $service->submit($qr, selfOrderRacePayload($fixtures), (string) Str::uuid());

    return ['id' => (int) $result['request']->id, 'code' => (string) $result['request']->request_code];
}

describe('self order under concurrency', function () {

    it('idempotent concurrent submits with the same key create one request and replay the same tracking token', function () {
        $fixtures = selfOrderRaceFixtures();
        $key = (string) Str::uuid();
        $payload = selfOrderRacePayload($fixtures);

        try {
            $results = selfOrderRaceRunTogether('dining_tables', (int) $fixtures['table']->id, [
                ['mode' => 'submit', 'qr_token' => $fixtures['qr'], 'order_payload' => $payload, 'idempotency_key' => $key],
                ['mode' => 'submit', 'qr_token' => $fixtures['qr'], 'order_payload' => $payload, 'idempotency_key' => $key],
            ]);

            $statuses = collect($results)->pluck('status')->sort()->values()->all();
            expect($statuses)->toBe([200, 201])
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and(collect($results)->pluck('request_code')->unique()->count())->toBe(1)
                ->and(collect($results)->pluck('tracking_token')->unique()->count())->toBe(1)
                ->and(SelfOrderRequest::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe(1);
        } finally {
            selfOrderRaceCleanup($fixtures);
        }
    });

    it('concurrent submits with different keys respect max pending per table without exceeding it', function () {
        $fixtures = selfOrderRaceFixtures(1);
        $payload = selfOrderRacePayload($fixtures);

        try {
            $results = selfOrderRaceRunTogether('dining_tables', (int) $fixtures['table']->id, [
                ['mode' => 'submit', 'qr_token' => $fixtures['qr'], 'order_payload' => $payload, 'idempotency_key' => (string) Str::uuid()],
                ['mode' => 'submit', 'qr_token' => $fixtures['qr'], 'order_payload' => $payload, 'idempotency_key' => (string) Str::uuid()],
            ]);

            $statuses = collect($results)->pluck('status')->sort()->values()->all();
            $rejected = collect($results)->firstWhere('status', 409);

            expect($statuses)->toBe([201, 409])
                ->and($rejected['code'] ?? null)->toBe('table_pending_limit_reached')
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and(SelfOrderRequest::query()->where('outlet_id', $fixtures['outlet']->id)->where('status', 'pending_confirmation')->count())->toBe(1);
        } finally {
            selfOrderRaceCleanup($fixtures);
        }
    });

    it('concurrent confirmations of the same request confirm once and never create duplicate bills or rounds', function () {
        $fixtures = selfOrderRaceFixtures();
        $request = selfOrderRaceCreatePendingRequest($fixtures);

        try {
            $results = selfOrderRaceRunTogether('cashier_shifts', (int) $fixtures['cashierShift']->id, [
                [
                    'mode' => 'confirm',
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'request_id' => $request['id'],
                    'idempotency_key' => (string) Str::uuid(),
                ],
                [
                    'mode' => 'confirm',
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'request_id' => $request['id'],
                    'idempotency_key' => (string) Str::uuid(),
                ],
            ]);

            $statuses = collect($results)->pluck('status')->sort()->values()->all();
            $saved = SelfOrderRequest::query()->findOrFail($request['id']);
            $billIds = OpenBill::query()->where('outlet_id', $fixtures['outlet']->id)->pluck('id')->all();

            expect($statuses)->toBe([200, 409])
                ->and(collect($results)->firstWhere('status', 409)['code'] ?? null)->toBe('self_order_invalid_state')
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and($saved->status)->toBe('confirmed')
                ->and($saved->open_bill_round_no)->toBe(1)
                ->and($billIds)->toHaveCount(1)
                ->and(OpenBillItem::query()->where('open_bill_id', $saved->open_bill_id)->count())->toBe(1)
                ->and(SelfOrderEvent::query()->where('self_order_request_id', $saved->id)->where('event_type', 'request_confirmed')->count())->toBe(1);
        } finally {
            selfOrderRaceCleanup($fixtures);
        }
    });

    it('concurrent confirm and reject have exactly one winner and leave consistent state', function () {
        $fixtures = selfOrderRaceFixtures();
        $request = selfOrderRaceCreatePendingRequest($fixtures);

        try {
            $results = selfOrderRaceRunTogether('cashier_shifts', (int) $fixtures['cashierShift']->id, [
                [
                    'mode' => 'confirm',
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'request_id' => $request['id'],
                    'idempotency_key' => (string) Str::uuid(),
                ],
                [
                    'mode' => 'reject',
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'request_id' => $request['id'],
                    'reason' => 'Menu tidak tersedia',
                ],
            ]);

            $statuses = collect($results)->pluck('status')->sort()->values()->all();
            $saved = SelfOrderRequest::query()->findOrFail($request['id']);
            $confirmedEvents = SelfOrderEvent::query()->where('self_order_request_id', $saved->id)->where('event_type', 'request_confirmed')->count();
            $rejectedEvents = SelfOrderEvent::query()->where('self_order_request_id', $saved->id)->where('event_type', 'request_rejected')->count();

            expect($statuses)->toBe([200, 409])
                ->and(collect($results)->firstWhere('status', 409)['code'] ?? null)->toBe('self_order_invalid_state')
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and(in_array($saved->status, ['confirmed', 'rejected'], true))->toBeTrue()
                ->and($confirmedEvents + $rejectedEvents)->toBe(1)
                ->and($confirmedEvents)->toBe($saved->status === 'confirmed' ? 1 : 0)
                ->and($rejectedEvents)->toBe($saved->status === 'rejected' ? 1 : 0)
                ->and(OpenBill::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe($saved->status === 'confirmed' ? 1 : 0);
        } finally {
            selfOrderRaceCleanup($fixtures);
        }
    });
});
