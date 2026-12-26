<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\KdsStation;
use App\Models\KdsTicket;
use App\Models\KdsTicketEvent;
use App\Models\KdsTicketItem;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for the KDS ticket lifecycle.
 * No RefreshDatabase: fixtures are committed so separate PHP processes race
 * over the same rows, and cleanup is explicit.
 */

beforeEach(function () {
    if (! Schema::hasTable('kds_tickets')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function kdsRacePhpCommand(): array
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
function kdsRaceStartWorker(array $payload): Process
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
            ...kdsRacePhpCommand(),
            base_path('tests/Support/kds_race_worker.php'),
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
function kdsRaceFinishWorker(Process $process): array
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
            'Worker failed (exit %s). stdout: %s stderr: %s',
            var_export($process->getExitCode(), true),
            $output,
            trim($process->getErrorOutput()),
        ));
    }

    try {
        $decoded = json_decode($lastLine, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException(sprintf(
            'Worker returned invalid JSON: %s. stdout: %s stderr: %s',
            $exception->getMessage(),
            $output,
            trim($process->getErrorOutput()),
        ), 0, $exception);
    }

    if (! is_array($decoded)) {
        throw new RuntimeException('Worker returned a non-object result: '.$lastLine);
    }

    return $decoded;
}

function kdsRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_kds_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function kdsRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) kdsRaceProbe()->scalar(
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
function kdsRaceSimpleFixtures(): array
{
    $outlet = Outlet::factory()->create([
        'code' => 'KDSR-'.strtoupper(Str::random(5)),
        'name' => 'KDS Race Outlet',
        'is_active' => true,
    ]);
    $manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]);
    $station = KdsStation::query()->create([
        'outlet_id' => $outlet->id,
        'code' => 'kitchen-race',
        'name' => 'Dapur Race',
        'role' => KdsStation::ROLE_KITCHEN,
        'warning_minutes' => 10,
        'overdue_minutes' => 15,
        'recall_window_minutes' => 120,
        'sound_enabled' => true,
        'is_default_for_role' => true,
        'is_active' => true,
        'version' => 1,
    ]);

    return [
        'outlet' => $outlet,
        'manager' => $manager,
        'station' => $station,
    ];
}

function kdsRaceCreateTicket(array $fixtures, string $ticketStatus, string $itemStatus): array
{
    $ticket = KdsTicket::query()->create([
        'outlet_id' => $fixtures['outlet']->id,
        'station_id' => $fixtures['station']->id,
        'idempotency_key' => 'race:'.Str::uuid(),
        'source_group_key' => 'race:'.Str::uuid(),
        'source_type' => KdsTicket::SOURCE_DIRECT_ORDER,
        'open_bill_id' => null,
        'order_id' => null,
        'round_no' => null,
        'ticket_number' => 'KDS-RACE-'.Str::upper(Str::random(6)),
        'table_label' => null,
        'guest_label' => null,
        'channel_name' => 'Dine In',
        'status' => $ticketStatus,
        'version' => 1,
    ]);

    $item = KdsTicketItem::query()->create([
        'kds_ticket_id' => $ticket->id,
        'open_bill_item_id' => null,
        'order_item_id' => null,
        'product_name_snapshot' => 'Latte',
        'variant_snapshot' => 'Reguler',
        'modifiers_snapshot' => [],
        'quantity' => 1,
        'voided_qty' => 0,
        'acked_void_qty' => 0,
        'status' => $itemStatus,
    ]);

    return [$ticket, $item];
}

/**
 * @param  list<int>  $ticketIds
 */
function kdsRaceCleanupTickets(array $fixtures, array $ticketIds): void
{
    $outletId = (int) $fixtures['outlet']->id;
    $userIds = [(string) $fixtures['manager']->id];
    $stationIds = [(int) $fixtures['station']->id];

    DB::transaction(function () use ($ticketIds, $outletId, $userIds, $stationIds): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        if ($ticketIds !== []) {
            $itemIds = DB::table('kds_ticket_items')->whereIn('kds_ticket_id', $ticketIds)->pluck('id')->all();

            if ($itemIds !== []) {
                DB::table('kds_ticket_item_voids')->whereIn('kds_ticket_item_id', $itemIds)->delete();
            }

            DB::table('kds_ticket_events')->whereIn('kds_ticket_id', $ticketIds)->delete();
            DB::table('kds_ticket_items')->whereIn('kds_ticket_id', $ticketIds)->delete();
            DB::table('kds_tickets')->whereIn('id', $ticketIds)->delete();
        }

        DB::table('kds_station_routes')->whereIn('station_id', $stationIds)->delete();
        DB::table('kds_stations')->whereIn('id', $stationIds)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
        DB::table('outlets')->where('id', $outletId)->delete();
    });

    DB::purge('pgsql_kds_probe');
}

/**
 * @return array<string, mixed>
 */
function kdsRaceVoidFixtures(): array
{
    $outlet = Outlet::factory()->create([
        'code' => 'KDSV-'.strtoupper(Str::random(5)),
        'name' => 'KDS Void Race Outlet',
        'is_active' => true,
    ]);
    $manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]);
    $cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]);
    $station = KdsStation::query()->create([
        'outlet_id' => $outlet->id,
        'code' => 'kitchen-void-race',
        'name' => 'Dapur Void Race',
        'role' => KdsStation::ROLE_KITCHEN,
        'warning_minutes' => 10,
        'overdue_minutes' => 15,
        'recall_window_minutes' => 120,
        'sound_enabled' => true,
        'is_default_for_role' => true,
        'is_active' => true,
        'version' => 1,
    ]);
    $shift = Shift::query()->create([
        'outlet_id' => $outlet->id,
        'name' => 'KDS Race Shift '.Str::upper(Str::random(4)),
        'start_time' => '00:00:00',
        'end_time' => '23:59:59',
        'is_active' => true,
        'version' => 0,
    ]);
    $cashierShift = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier->id,
        'shift_id' => $shift->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);
    $channel = SalesChannel::factory()->create();
    $category = ProductCategory::factory()->create();
    $product = Product::factory()->create([
        'category_id' => $category->id,
        'stock_mode' => 'recipe',
    ]);
    $variant = ProductVariant::factory()->create([
        'product_id' => $product->id,
        'default_price' => '10000.00',
    ]);
    $bill = OpenBill::factory()->create([
        'outlet_id' => $outlet->id,
        'sales_channel_id' => $channel->id,
        'opened_by_user_id' => $cashier->id,
        'opened_by_shift_id' => $cashierShift->id,
    ]);
    $openBillItem = OpenBillItem::factory()->fired(1)->create([
        'open_bill_id' => $bill->id,
        'origin_bill_id' => $bill->id,
        'product_id' => $product->id,
        'product_variant_id' => $variant->id,
        'quantity' => 1,
    ]);
    $ticket = KdsTicket::query()->create([
        'outlet_id' => $outlet->id,
        'station_id' => $station->id,
        'idempotency_key' => 'open_bill:'.$bill->id.':r:1:st:'.$station->id,
        'source_group_key' => 'open_bill:'.$bill->id.':r:1',
        'source_type' => KdsTicket::SOURCE_OPEN_BILL_ROUND,
        'open_bill_id' => $bill->id,
        'order_id' => null,
        'round_no' => 1,
        'ticket_number' => 'BILL-RACE-'.Str::upper(Str::random(5)),
        'table_label' => 'Meja Race',
        'guest_label' => null,
        'channel_name' => 'Dine In',
        'status' => KdsTicket::STATUS_READY,
        'version' => 1,
    ]);
    $kdsItem = KdsTicketItem::query()->create([
        'kds_ticket_id' => $ticket->id,
        'open_bill_item_id' => $openBillItem->id,
        'order_item_id' => null,
        'product_name_snapshot' => 'Latte',
        'variant_snapshot' => 'Reguler',
        'modifiers_snapshot' => [],
        'quantity' => 1,
        'voided_qty' => 0,
        'acked_void_qty' => 0,
        'status' => KdsTicketItem::STATUS_READY,
    ]);

    return [
        'outlet' => $outlet,
        'manager' => $manager,
        'cashier' => $cashier,
        'station' => $station,
        'shift' => $shift,
        'cashier_shift' => $cashierShift,
        'channel' => $channel,
        'category' => $category,
        'product' => $product,
        'variant' => $variant,
        'bill' => $bill,
        'open_bill_item' => $openBillItem,
        'ticket' => $ticket,
        'kds_item' => $kdsItem,
    ];
}

function kdsRaceCleanupVoidFixtures(array $fixtures): void
{
    $outletId = (int) $fixtures['outlet']->id;
    $userIds = [
        (string) $fixtures['manager']->id,
        (string) $fixtures['cashier']->id,
    ];
    $ticketIds = [(int) $fixtures['ticket']->id];
    $stationIds = [(int) $fixtures['station']->id];

    DB::transaction(function () use ($fixtures, $outletId, $userIds, $ticketIds, $stationIds): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        $itemIds = DB::table('kds_ticket_items')->whereIn('kds_ticket_id', $ticketIds)->pluck('id')->all();

        if ($itemIds !== []) {
            DB::table('kds_ticket_item_voids')->whereIn('kds_ticket_item_id', $itemIds)->delete();
        }

        DB::table('kds_ticket_events')->whereIn('kds_ticket_id', $ticketIds)->delete();
        DB::table('kds_ticket_items')->whereIn('kds_ticket_id', $ticketIds)->delete();
        DB::table('kds_tickets')->whereIn('id', $ticketIds)->delete();

        DB::table('open_bill_items')->where('open_bill_id', $fixtures['bill']->id)->delete();
        DB::table('open_bills')->where('id', $fixtures['bill']->id)->delete();
        DB::table('open_bill_groups')->where('id', $fixtures['bill']->split_group_id)->delete();
        DB::table('cashier_shifts')->where('id', $fixtures['cashier_shift']->id)->delete();
        DB::table('shifts')->where('id', $fixtures['shift']->id)->delete();
        DB::table('product_variants')->where('id', $fixtures['variant']->id)->delete();
        DB::table('products')->where('id', $fixtures['product']->id)->delete();
        DB::table('product_categories')->where('id', $fixtures['category']->id)->delete();
        DB::table('sales_channels')->where('id', $fixtures['channel']->id)->delete();
        DB::table('kds_station_routes')->whereIn('station_id', $stationIds)->delete();
        DB::table('kds_stations')->whereIn('id', $stationIds)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
        DB::table('outlets')->where('id', $outletId)->delete();
    });

    DB::purge('pgsql_kds_probe');
}

describe('KDS concurrency', function () {

    it('lets exactly one of two racing bump or item-status mutations win and returns 409 version_conflict without deadlock', function () {
        $fixtures = kdsRaceSimpleFixtures();
        $ticketIds = [];
        $workers = [];

        try {
            $outletId = (int) $fixtures['outlet']->id;
            $actorId = (string) $fixtures['manager']->id;

            // Case 1: two simultaneous bump requests on the same ready ticket.
            [$bumpTicket, $bumpItem] = kdsRaceCreateTicket($fixtures, KdsTicket::STATUS_READY, KdsTicketItem::STATUS_READY);
            $ticketIds[] = (int) $bumpTicket->id;

            DB::beginTransaction();
            DB::table('kds_tickets')->where('id', $bumpTicket->id)->lockForUpdate()->first();

            $bumpA = kdsRaceStartWorker([
                'mode' => 'bump',
                'outlet_id' => $outletId,
                'actor_id' => $actorId,
                'ticket_id' => (int) $bumpTicket->id,
                'expected_version' => 1,
            ]);
            $bumpB = kdsRaceStartWorker([
                'mode' => 'bump',
                'outlet_id' => $outletId,
                'actor_id' => $actorId,
                'ticket_id' => (int) $bumpTicket->id,
                'expected_version' => 1,
            ]);
            $workers = [$bumpA, $bumpB];

            kdsRaceWaitForLockWaiters(2, $bumpA, $bumpB);
            DB::commit();

            $bumpResults = [kdsRaceFinishWorker($bumpA), kdsRaceFinishWorker($bumpB)];
            $workers = [];

            $success = collect($bumpResults)->firstWhere('status', 200);
            $conflict = collect($bumpResults)->firstWhere('status', 409);

            expect(collect($bumpResults)->where('status', 500)->all())->toBe([])
                ->and(collect($bumpResults)->pluck('sql_state')->filter()->all())->toBe([])
                ->and($success)->not->toBeNull()
                ->and($success['ticket_status'])->toBe(KdsTicket::STATUS_BUMPED)
                ->and($success['version'])->toBe(2)
                ->and($conflict)->not->toBeNull()
                ->and($conflict['code'])->toBe('version_conflict')
                ->and(KdsTicket::query()->findOrFail($bumpTicket->id)->status)->toBe(KdsTicket::STATUS_BUMPED)
                ->and(KdsTicketEvent::query()->where('kds_ticket_id', $bumpTicket->id)->where('event_type', KdsTicketEvent::EVENT_TICKET_BUMPED)->count())->toBe(1);

            // Case 2: two simultaneous item status updates on the same ticket.
            [$statusTicket, $statusItem] = kdsRaceCreateTicket($fixtures, KdsTicket::STATUS_NEW, KdsTicketItem::STATUS_NEW);
            $ticketIds[] = (int) $statusTicket->id;

            DB::beginTransaction();
            DB::table('kds_tickets')->where('id', $statusTicket->id)->lockForUpdate()->first();

            $statusA = kdsRaceStartWorker([
                'mode' => 'item_status',
                'outlet_id' => $outletId,
                'actor_id' => $actorId,
                'ticket_id' => (int) $statusTicket->id,
                'item_id' => (int) $statusItem->id,
                'item_status' => KdsTicketItem::STATUS_IN_PROGRESS,
                'expected_version' => 1,
            ]);
            $statusB = kdsRaceStartWorker([
                'mode' => 'item_status',
                'outlet_id' => $outletId,
                'actor_id' => $actorId,
                'ticket_id' => (int) $statusTicket->id,
                'item_id' => (int) $statusItem->id,
                'item_status' => KdsTicketItem::STATUS_IN_PROGRESS,
                'expected_version' => 1,
            ]);
            $workers = [$statusA, $statusB];

            kdsRaceWaitForLockWaiters(2, $statusA, $statusB);
            DB::commit();

            $statusResults = [kdsRaceFinishWorker($statusA), kdsRaceFinishWorker($statusB)];
            $workers = [];

            $statusSuccess = collect($statusResults)->firstWhere('status', 200);
            $statusConflict = collect($statusResults)->firstWhere('status', 409);

            expect(collect($statusResults)->where('status', 500)->all())->toBe([])
                ->and(collect($statusResults)->pluck('sql_state')->filter()->all())->toBe([])
                ->and($statusSuccess)->not->toBeNull()
                ->and($statusSuccess['ticket_status'])->toBe(KdsTicket::STATUS_IN_PROGRESS)
                ->and($statusSuccess['version'])->toBe(2)
                ->and($statusConflict)->not->toBeNull()
                ->and($statusConflict['code'])->toBe('version_conflict')
                ->and(KdsTicketItem::query()->findOrFail($statusItem->id)->status)->toBe(KdsTicketItem::STATUS_IN_PROGRESS)
                ->and(KdsTicketEvent::query()->where('kds_ticket_id', $statusTicket->id)->where('event_type', KdsTicketEvent::EVENT_ITEM_STARTED)->count())->toBe(1);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            kdsRaceCleanupTickets($fixtures, $ticketIds);
        }
    });

    it('serializes a void notification against a bump without deadlock and never leaves a bumped ticket with a pending void', function () {
        $fixtures = kdsRaceVoidFixtures();
        $workers = [];
        $runs = 4;

        try {
            $outletId = (int) $fixtures['outlet']->id;
            $actorId = (string) $fixtures['manager']->id;

            for ($attempt = 0; $attempt < $runs; $attempt++) {
                // Reset the ticket/item to the exact pre-race ready state.
                $ticketId = (int) $fixtures['ticket']->id;
                $itemId = (int) $fixtures['kds_item']->id;

                DB::transaction(function () use ($ticketId, $itemId): void {
                    DB::statement('SET LOCAL session_replication_role = replica');
                    DB::table('kds_ticket_events')->where('kds_ticket_id', $ticketId)->delete();
                    DB::table('kds_ticket_item_voids')->where('kds_ticket_item_id', $itemId)->delete();
                });

                DB::table('kds_tickets')->where('id', $ticketId)->update([
                    'status' => KdsTicket::STATUS_READY,
                    'version' => 1,
                    'bumped_at' => null,
                    'bumped_by' => null,
                    'updated_at' => now(),
                ]);
                DB::table('kds_ticket_items')->where('id', $itemId)->update([
                    'status' => KdsTicketItem::STATUS_READY,
                    'voided_qty' => 0,
                    'acked_void_qty' => 0,
                    'last_void_reason' => null,
                    'last_void_by_name' => null,
                    'last_void_at' => null,
                    'updated_at' => now(),
                ]);

                // Barrier: hold the ticket row so both workers queue on it.
                DB::beginTransaction();
                DB::table('kds_tickets')->where('id', $ticketId)->lockForUpdate()->first();

                $bumpWorker = kdsRaceStartWorker([
                    'mode' => 'bump',
                    'outlet_id' => $outletId,
                    'actor_id' => $actorId,
                    'ticket_id' => $ticketId,
                    'expected_version' => 1,
                ]);
                $voidWorker = kdsRaceStartWorker([
                    'mode' => 'void',
                    'outlet_id' => $outletId,
                    'actor_id' => $actorId,
                    'ticket_id' => $ticketId,
                    'item_id' => $itemId,
                    'open_bill_item_id' => (int) $fixtures['open_bill_item']->id,
                    'reason' => 'Race void attempt '.$attempt,
                ]);
                $workers = [$bumpWorker, $voidWorker];

                kdsRaceWaitForLockWaiters(2, $bumpWorker, $voidWorker);
                DB::commit();

                $bumpResult = kdsRaceFinishWorker($bumpWorker);
                $voidResult = kdsRaceFinishWorker($voidWorker);
                $workers = [];

                $ticket = KdsTicket::query()->findOrFail($ticketId);
                $item = KdsTicketItem::query()->findOrFail($itemId);

                expect(collect([$bumpResult, $voidResult])->where('status', 500)->all())->toBe([])
                    ->and(collect([$bumpResult, $voidResult])->pluck('sql_state')->filter()->all())->toBe([])
                    ->and($voidResult['status'])->toBe(200)
                    ->and($bumpResult['status'])->toBeIn([200, 409])
                    ->and($item->voided_qty)->toBeGreaterThanOrEqual($item->acked_void_qty);

                if ($ticket->status === KdsTicket::STATUS_BUMPED) {
                    // Bump won first: the late void must not have been recorded
                    // as a hidden pending void on a bumped ticket.
                    expect($bumpResult['status'])->toBe(200)
                        ->and($item->voided_qty)->toBe(0)
                        ->and($item->acked_void_qty)->toBe(0);
                } else {
                    // Void won first: bump must be rejected with void_ack_required
                    // until the kitchen acknowledges the void.
                    expect($bumpResult['status'])->toBe(409)
                        ->and($bumpResult['code'])->toBe('void_ack_required')
                        ->and($item->voided_qty)->toBe(1)
                        ->and($item->acked_void_qty)->toBe(0)
                        ->and($item->hasPendingVoid())->toBeTrue();
                }
            }
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            kdsRaceCleanupVoidFixtures($fixtures);
        }
    });
});
