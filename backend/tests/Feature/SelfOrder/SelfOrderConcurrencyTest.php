<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\KdsStation;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\Outlet;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletSelfOrderSetting;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentIntent;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\SelfOrderEvent;
use App\Models\SelfOrderRequest;
use App\Models\Shift;
use App\Models\User;
use App\Services\Dining\OpenBillService;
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
    $station = KdsStation::query()->create([
        'outlet_id' => $outlet->id,
        'code' => 'kitchen',
        'name' => 'Dapur',
        'role' => KdsStation::ROLE_KITCHEN,
        'linked_printer_id' => null,
        'warning_minutes' => 10,
        'overdue_minutes' => 15,
        'recall_window_minutes' => 120,
        'sound_enabled' => true,
        'is_default_for_role' => true,
        'is_active' => true,
        'version' => 1,
    ]);

    return compact(
        'outlet', 'cashier', 'masterShift', 'cashierShift', 'channel',
        'category', 'product', 'variant', 'area', 'table', 'qr', 'station',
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

        $kdsTicketIds = DB::table('kds_tickets')->where('outlet_id', $outletId)->pluck('id')->all();
        if ($kdsTicketIds !== []) {
            $kdsItemIds = DB::table('kds_ticket_items')->whereIn('kds_ticket_id', $kdsTicketIds)->pluck('id')->all();
            if ($kdsItemIds !== []) {
                DB::table('kds_ticket_item_voids')->whereIn('kds_ticket_item_id', $kdsItemIds)->delete();
            }
            DB::table('kds_ticket_events')->whereIn('kds_ticket_id', $kdsTicketIds)->delete();
            DB::table('kds_ticket_items')->whereIn('kds_ticket_id', $kdsTicketIds)->delete();
            DB::table('kds_tickets')->whereIn('id', $kdsTicketIds)->delete();
        }
        DB::table('kds_station_routes')->where('outlet_id', $outletId)->delete();
        DB::table('payment_intents')->where('outlet_id', $outletId)->delete();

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
        DB::table('kds_stations')->where('outlet_id', $outletId)->delete();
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

/**
 * @param  array<string, mixed>  $fixtures
 */
function selfOrderRaceCreateOpenBill(array $fixtures): OpenBill
{
    $shift = CashierShift::query()->findOrFail((int) $fixtures['cashierShift']->id);
    $actor = User::query()->findOrFail((string) $fixtures['cashier']->id);

    return app(OpenBillService::class)->open($shift, [
        'channel_id' => (int) $fixtures['channel']->id,
        'dining_table_id' => (int) $fixtures['table']->id,
        'guest_label' => 'Race Bill',
    ], $actor);
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function selfOrderRaceCreateFiredOpenBill(array $fixtures): OpenBill
{
    $openBills = app(OpenBillService::class);
    $shift = CashierShift::query()->findOrFail((int) $fixtures['cashierShift']->id);
    $actor = User::query()->findOrFail((string) $fixtures['cashier']->id);
    $bill = $openBills->open($shift, [
        'channel_id' => (int) $fixtures['channel']->id,
        'dining_table_id' => (int) $fixtures['table']->id,
        'guest_label' => 'Race Bill',
    ], $actor);

    $openBills->addItem($shift, $bill, [
        'expected_version' => (int) $bill->fresh()->version,
        'variant_id' => (int) $fixtures['variant']->id,
        'quantity' => 1,
        'selected_option_ids' => [],
    ], $actor);

    $openBills->fire($shift, $bill, (int) $bill->fresh()->version, (string) Str::uuid(), $actor);

    return $bill->fresh();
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

    it('concurrent confirm and equal-split lock never slip a round into a locked bill', function () {
        $fixtures = selfOrderRaceFixtures();
        $bill = selfOrderRaceCreateFiredOpenBill($fixtures);
        $request = selfOrderRaceCreatePendingRequest($fixtures);
        $expectedVersion = (int) $bill->fresh()->version;

        try {
            $results = selfOrderRaceRunTogether('open_bills', (int) $bill->id, [
                [
                    'mode' => 'confirm',
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'request_id' => $request['id'],
                    'idempotency_key' => (string) Str::uuid(),
                ],
                [
                    'mode' => 'equal_split',
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'bill_id' => (int) $bill->id,
                    'expected_version' => $expectedVersion,
                    'parts' => 2,
                    'idempotency_key' => (string) Str::uuid(),
                ],
            ]);

            $saved = SelfOrderRequest::query()->findOrFail($request['id']);
            $statuses = collect($results)->pluck('status')->sort()->values()->all();
            $selfOrderItems = OpenBillItem::query()
                ->where('self_order_request_id', $request['id'])
                ->count();
            $selfOrderKds = DB::table('kds_tickets')
                ->where('outlet_id', $fixtures['outlet']->id)
                ->where('is_self_order', true)
                ->count();

            expect($statuses)->toBe([200, 409])
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and($selfOrderItems)->toBe($saved->status === 'confirmed' ? 1 : 0)
                ->and($selfOrderKds)->toBe($saved->status === 'confirmed' ? 1 : 0);

            if ($saved->status === 'confirmed') {
                $bill->refresh();
                expect($bill->status)->toBe(OpenBill::STATUS_OPEN)
                    ->and($saved->open_bill_round_no)->toBe(2)
                    ->and(collect($results)->first(fn (array $item): bool => ($item['code'] ?? null) === 'version_conflict'))->not->toBeNull();
            } else {
                $bill->refresh();
                expect($saved->status)->toBe('pending_confirmation')
                    ->and($bill->status)->toBe(OpenBill::STATUS_SPLIT)
                    ->and(collect($results)->first(fn (array $item): bool => ($item['code'] ?? null) === 'open_bill_locked_by_split'))->not->toBeNull();
            }
        } finally {
            selfOrderRaceCleanup($fixtures);
        }
    });

    it('concurrent confirm and QRIS pending/pending_review creation never slip a round into a locked bill', function () {
        foreach ([PaymentIntent::STATUS_PENDING, PaymentIntent::STATUS_PENDING_REVIEW] as $intentStatus) {
            $fixtures = selfOrderRaceFixtures();
            $bill = selfOrderRaceCreateOpenBill($fixtures);
            $request = selfOrderRaceCreatePendingRequest($fixtures);

            try {
                $results = selfOrderRaceRunTogether('open_bills', (int) $bill->id, [
                    [
                        'mode' => 'confirm',
                        'shift_id' => (int) $fixtures['cashierShift']->id,
                        'actor_id' => (string) $fixtures['cashier']->id,
                        'request_id' => $request['id'],
                        'idempotency_key' => (string) Str::uuid(),
                    ],
                    [
                        'mode' => 'payment_intent',
                        'bill_id' => (int) $bill->id,
                        'shift_id' => (int) $fixtures['cashierShift']->id,
                        'actor_id' => (string) $fixtures['cashier']->id,
                        'intent_status' => $intentStatus,
                    ],
                ]);

                $saved = SelfOrderRequest::query()->findOrFail($request['id']);
                $confirmResult = collect($results)->first(fn (array $item): bool => ! isset($item['intent_status']));
                $intentResult = collect($results)->first(fn (array $item): bool => isset($item['intent_status']));

                expect($intentResult['status'] ?? null)->toBe(201)
                    ->and($intentResult['intent_status'] ?? null)->toBe($intentStatus)
                    ->and(collect($results)->where('status', 500))->toBeEmpty();

                if ($confirmResult === null) {
                    // Both results are successful and only one carries intent_status.
                    $confirmResult = collect($results)->first(fn (array $item): bool => ($item['status'] ?? null) === 200 && ! isset($item['intent_status']));
                }

                if (($confirmResult['status'] ?? null) === 409) {
                    expect($confirmResult['code'])->toBe('open_bill_has_pending_payment')
                        ->and($saved->status)->toBe('pending_confirmation')
                        ->and(OpenBillItem::query()->where('self_order_request_id', $request['id'])->count())->toBe(0)
                        ->and(DB::table('kds_tickets')->where('outlet_id', $fixtures['outlet']->id)->where('is_self_order', true)->count())->toBe(0);
                } else {
                    expect($confirmResult['status'] ?? null)->toBe(200)
                        ->and($saved->status)->toBe('confirmed')
                        ->and(OpenBillItem::query()->where('self_order_request_id', $request['id'])->count())->toBe(1)
                        ->and(DB::table('kds_tickets')->where('outlet_id', $fixtures['outlet']->id)->where('is_self_order', true)->count())->toBe(1);
                }

                expect(PaymentIntent::query()->where('outlet_id', $fixtures['outlet']->id)->where('status', $intentStatus)->count())->toBe(1);
            } finally {
                selfOrderRaceCleanup($fixtures);
            }
        }
    });

    it('concurrent confirm and QR revoke leave consistent state without orphans', function () {
        $fixtures = selfOrderRaceFixtures();
        $request = selfOrderRaceCreatePendingRequest($fixtures);

        try {
            $results = selfOrderRaceRunTogether('dining_tables', (int) $fixtures['table']->id, [
                [
                    'mode' => 'confirm',
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'request_id' => $request['id'],
                    'idempotency_key' => (string) Str::uuid(),
                ],
                [
                    'mode' => 'revoke_qr',
                    'outlet_id' => (int) $fixtures['outlet']->id,
                    'table_id' => (int) $fixtures['table']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'reason' => 'Race revoke',
                ],
            ]);

            $saved = SelfOrderRequest::query()->findOrFail($request['id']);
            $billCount = OpenBill::query()->where('outlet_id', $fixtures['outlet']->id)->count();
            $kdsCount = DB::table('kds_tickets')
                ->where('outlet_id', $fixtures['outlet']->id)
                ->where('is_self_order', true)
                ->count();

            expect(collect($results)->pluck('status')->sort()->values()->all())->toBe([200, 200])
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and($saved->status)->toBe('confirmed')
                ->and($billCount)->toBe(1)
                ->and($kdsCount)->toBe(1)
                ->and(SelfOrderEvent::query()->where('self_order_request_id', $saved->id)->where('event_type', 'request_confirmed')->count())->toBe(1)
                ->and(DB::table('table_qr_tokens')->where('id', (int) $saved->table_qr_token_id)->value('status'))->toBe('revoked');
        } finally {
            selfOrderRaceCleanup($fixtures);
        }
    });

    it('concurrent expire-pending and confirm have exactly one winner without deadlock', function () {
        $fixtures = selfOrderRaceFixtures();
        $request = selfOrderRaceCreatePendingRequest($fixtures);
        $model = SelfOrderRequest::query()->findOrFail($request['id']);
        $expiresAt = $model->expires_at->copy();
        $confirmNow = $expiresAt->copy()->subMinute()->toIso8601String();
        $expireNow = $expiresAt->copy()->addMinute()->toIso8601String();

        try {
            $results = selfOrderRaceRunTogether('self_order_requests', (int) $request['id'], [
                [
                    'mode' => 'confirm',
                    'now' => $confirmNow,
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'request_id' => $request['id'],
                    'idempotency_key' => (string) Str::uuid(),
                ],
                [
                    'mode' => 'expire',
                    'now' => $expireNow,
                ],
            ]);

            $saved = SelfOrderRequest::query()->findOrFail($request['id']);
            $confirmResult = collect($results)->first(fn (array $item): bool => ! isset($item['output']));
            $kdsCount = DB::table('kds_tickets')
                ->where('outlet_id', $fixtures['outlet']->id)
                ->where('is_self_order', true)
                ->count();
            $billCount = OpenBill::query()->where('outlet_id', $fixtures['outlet']->id)->count();

            $statuses = collect($results)->pluck('status')->sort()->values()->all();

            expect(collect($results)->where('status', 500))->toBeEmpty()
                ->and(in_array($statuses, [[200, 200], [200, 409]], true))->toBeTrue()
                ->and(in_array($saved->status, ['confirmed', 'expired'], true))->toBeTrue();

            if ($saved->status === 'confirmed') {
                expect($kdsCount)->toBe(1)
                    ->and($billCount)->toBe(1)
                    ->and(SelfOrderEvent::query()->where('self_order_request_id', $saved->id)->where('event_type', 'request_confirmed')->count())->toBe(1)
                    ->and(SelfOrderEvent::query()->where('self_order_request_id', $saved->id)->where('event_type', 'request_expired')->count())->toBe(0);
            } else {
                expect($kdsCount)->toBe(0)
                    ->and($billCount)->toBe(0)
                    ->and(SelfOrderEvent::query()->where('self_order_request_id', $saved->id)->where('event_type', 'request_confirmed')->count())->toBe(0)
                    ->and(SelfOrderEvent::query()->where('self_order_request_id', $saved->id)->where('event_type', 'request_expired')->count())->toBe(1)
                    ->and($confirmResult['code'] ?? null)->toBe('self_order_invalid_state');
            }
        } finally {
            selfOrderRaceCleanup($fixtures);
        }
    });

});
