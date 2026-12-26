<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockTransferService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for in-transit stock transfers
 * (PRD-SR-MOU-002). No RefreshDatabase: fixtures are committed so separate PHP
 * processes race over the same rows, and cleanup is explicit.
 */

beforeEach(function () {
    if (! Schema::hasTable('stock_transfers')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function transferRacePhpCommand(): array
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
function transferRaceStartWorker(array $payload): Process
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
            ...transferRacePhpCommand(),
            base_path('tests/Support/stock_transfer_race_worker.php'),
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
function transferRaceFinishWorker(Process $process): array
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

    $decoded = json_decode($lastLine, true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException('Worker returned a non-object result: '.$lastLine);
    }

    return $decoded;
}

function transferRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_transfer_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function transferRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) transferRaceProbe()->scalar(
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
function transferRaceFixtures(): array
{
    $outlets = [];
    foreach ([1, 2] as $index) {
        $outlets[] = Outlet::factory()->create([
            'code' => 'TRR-'.$index.'-'.strtoupper(Str::random(4)),
            'name' => 'Transfer Race Outlet '.$index,
            'timezone' => $index === 1 ? 'Asia/Makassar' : 'Asia/Jakarta',
            'is_active' => true,
        ]);
    }

    $admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]);
    $unit = Unit::factory()->create(['dimension' => 'mass']);
    $category = RawMaterialCategory::factory()->create();
    $material = RawMaterial::factory()->create([
        'category_id' => $category->id,
        'base_unit_id' => $unit->id,
        'sku' => 'RM-TRR-'.Str::upper(Str::random(4)),
        'name' => 'Transfer Race Material',
        'is_active' => true,
    ]);

    $balances = [];
    foreach ($outlets as $index => $outlet) {
        $balances[] = OutletIngredient::factory()->create([
            'outlet_id' => $outlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => '10',
            'minimum_stock' => '0',
            'wac_unit_cost' => $index === 0 ? '1000' : '1200',
            'inventory_value' => $index === 0 ? '10000' : '12000',
            'needs_cost_baseline' => false,
        ]);
    }

    return [
        'outlets' => $outlets,
        'balances' => $balances,
        'admin' => $admin,
        'manager' => $manager,
        'unit' => $unit,
        'category' => $category,
        'material' => $material,
    ];
}

function transferRaceCreateDispatched(array $fixtures, int $quantity = 4): StockTransfer
{
    $service = app(StockTransferService::class);
    $sourceId = (int) $fixtures['outlets'][0]->id;
    $actor = $fixtures['manager'];

    $transfer = $service->create($actor, $sourceId, [
        'destination_outlet_id' => (int) $fixtures['outlets'][1]->id,
        'items' => [['raw_material_id' => (int) $fixtures['material']->id, 'sent_qty' => (string) $quantity]],
    ]);

    $result = $service->dispatch($transfer->id, $actor, $sourceId, (int) $transfer->version, 'race-dispatch-'.$transfer->id);
    $dispatched = $result['transfer'];

    // The create/draft version increments once on dispatch, ensuring at least 2.
    expect($dispatched->status)->toBe(StockTransfer::STATUS_IN_TRANSIT);

    return $dispatched;
}

function transferRaceCleanup(array $fixtures): void
{
    $outletIds = array_map(static fn ($outlet): int => (int) $outlet->id, $fixtures['outlets']);
    $materialId = (int) $fixtures['material']->id;
    $unitId = (int) $fixtures['unit']->id;
    $categoryId = (int) $fixtures['category']->id;
    $userIds = [
        (string) $fixtures['admin']->id,
        (string) $fixtures['manager']->id,
    ];

    DB::transaction(function () use ($outletIds, $materialId, $unitId, $categoryId, $userIds): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        $transferIds = DB::table('stock_transfers')
            ->where(function ($query) use ($outletIds): void {
                $query->whereIn('source_outlet_id', $outletIds)
                    ->orWhereIn('destination_outlet_id', $outletIds);
            })
            ->pluck('id')
            ->all();

        if ($transferIds !== []) {
            DB::table('stock_transfer_events')->whereIn('stock_transfer_id', $transferIds)->delete();
            DB::table('stock_transfer_items')->whereIn('stock_transfer_id', $transferIds)->delete();
            DB::table('stock_transfers')->whereIn('id', $transferIds)->delete();
        }

        DB::table('outlet_transfer_sequences')->whereIn('outlet_id', $outletIds)->delete();
        DB::table('stock_movements')->whereIn('outlet_id', $outletIds)->delete();
        DB::table('outlet_ingredients')->whereIn('outlet_id', $outletIds)->delete();
        DB::table('raw_materials')->where('id', $materialId)->delete();
        DB::table('raw_material_categories')->where('id', $categoryId)->delete();
        DB::table('units')->where('id', $unitId)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
        DB::table('outlets')->whereIn('id', $outletIds)->delete();
    });

    DB::purge('pgsql_transfer_probe');
}

describe('stock transfer concurrency', function () {

    it('runs opposing A->B and B->A dispatches concurrently without deadlock and conserves stock', function () {
        $fixtures = transferRaceFixtures();
        $workers = [];

        try {
            $outletA = $fixtures['outlets'][0];
            $outletB = $fixtures['outlets'][1];
            $material = $fixtures['material'];
            $actorId = (string) $fixtures['manager']->id;
            $service = app(StockTransferService::class);

            $transferAB = $service->create($fixtures['manager'], (int) $outletA->id, [
                'destination_outlet_id' => (int) $outletB->id,
                'items' => [['raw_material_id' => (int) $material->id, 'sent_qty' => '5']],
            ]);
            $transferBA = $service->create($fixtures['manager'], (int) $outletB->id, [
                'destination_outlet_id' => (int) $outletA->id,
                'items' => [['raw_material_id' => (int) $material->id, 'sent_qty' => '5']],
            ]);

            // Barrier on the raw material row: both workers acquire outlet locks
            // first (ordered by id ASC) and then block here together.
            DB::beginTransaction();
            DB::table('raw_materials')->where('id', $material->id)->lockForUpdate()->first();

            $workerAB = transferRaceStartWorker([
                'mode' => 'dispatch',
                'outlet_id' => (int) $outletA->id,
                'actor_id' => $actorId,
                'transfer_id' => (int) $transferAB->id,
                'expected_version' => (int) $transferAB->version,
                'idempotency_key' => 'race-ab-'.$transferAB->id,
            ]);
            $workerBA = transferRaceStartWorker([
                'mode' => 'dispatch',
                'outlet_id' => (int) $outletB->id,
                'actor_id' => $actorId,
                'transfer_id' => (int) $transferBA->id,
                'expected_version' => (int) $transferBA->version,
                'idempotency_key' => 'race-ba-'.$transferBA->id,
            ]);
            $workers = [$workerAB, $workerBA];

            transferRaceWaitForLockWaiters(2, $workerAB, $workerBA);
            DB::commit();

            $resultAB = transferRaceFinishWorker($workerAB);
            $resultBA = transferRaceFinishWorker($workerBA);
            $workers = [];

            expect(collect([$resultAB, $resultBA])->where('status', 500)->all())
                ->toBe([], 'ab='.json_encode($resultAB).' ba='.json_encode($resultBA))
                ->and($resultAB['status'])->toBe(200)
                ->and($resultBA['status'])->toBe(200)
                ->and($resultAB['transfer_status'])->toBe(StockTransfer::STATUS_IN_TRANSIT)
                ->and($resultBA['transfer_status'])->toBe(StockTransfer::STATUS_IN_TRANSIT)
                ->and(StockMovement::query()->whereIn('outlet_id', [$outletA->id, $outletB->id])->where('movement_type', 'TRANSFER_OUT')->count())->toBe(2)
                ->and(OutletIngredient::query()->where('outlet_id', $outletA->id)->where('raw_material_id', $material->id)->value('stock_qty'))
                ->toBe('5.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $outletB->id)->where('raw_material_id', $material->id)->value('stock_qty'))
                ->toBe('5.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $outletA->id)->where('raw_material_id', $material->id)->value('inventory_value'))
                ->toBe('5000.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $outletB->id)->where('raw_material_id', $material->id)->value('inventory_value'))
                ->toBe('6000.0000');
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            transferRaceCleanup($fixtures);
        }
    });

    it('dispatches exactly once when two dispatch processes race with the same idempotency key', function () {
        $fixtures = transferRaceFixtures();
        $workers = [];

        try {
            $source = $fixtures['outlets'][0];
            $destination = $fixtures['outlets'][1];
            $material = $fixtures['material'];
            $actorId = (string) $fixtures['manager']->id;
            $service = app(StockTransferService::class);

            $transfer = $service->create($fixtures['manager'], (int) $source->id, [
                'destination_outlet_id' => (int) $destination->id,
                'items' => [['raw_material_id' => (int) $material->id, 'sent_qty' => '4']],
            ]);

            DB::beginTransaction();
            DB::table('outlets')->where('id', $source->id)->lockForUpdate()->first();

            $payload = [
                'mode' => 'dispatch',
                'outlet_id' => (int) $source->id,
                'actor_id' => $actorId,
                'transfer_id' => (int) $transfer->id,
                'expected_version' => (int) $transfer->version,
                'idempotency_key' => 'race-double-dispatch-'.$transfer->id,
            ];

            $workerA = transferRaceStartWorker($payload);
            $workerB = transferRaceStartWorker($payload);
            $workers = [$workerA, $workerB];

            transferRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [transferRaceFinishWorker($workerA), transferRaceFinishWorker($workerB)];
            $workers = [];

            expect(collect($results)->where('status', 500)->all())->toBe([], json_encode($results))
                ->and(collect($results)->pluck('status')->all())->toBe([200, 200])
                ->and(collect($results)->where('replayed', true)->count())->toBe(1)
                ->and(StockMovement::query()->where('outlet_id', $source->id)->where('movement_type', 'TRANSFER_OUT')->count())->toBe(1)
                ->and(StockTransfer::query()->findOrFail($transfer->id)->status)->toBe(StockTransfer::STATUS_IN_TRANSIT)
                ->and((int) StockTransfer::query()->findOrFail($transfer->id)->version)->toBe((int) $transfer->version + 1)
                ->and(OutletIngredient::query()->where('outlet_id', $source->id)->where('raw_material_id', $material->id)->value('stock_qty'))
                ->toBe('6.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $source->id)->where('raw_material_id', $material->id)->value('inventory_value'))
                ->toBe('6000.0000');
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            transferRaceCleanup($fixtures);
        }
    });

    it('receives exactly once when two receive processes race with the same idempotency key', function () {
        $fixtures = transferRaceFixtures();
        $workers = [];

        try {
            $source = $fixtures['outlets'][0];
            $destination = $fixtures['outlets'][1];
            $material = $fixtures['material'];
            $actorId = (string) $fixtures['manager']->id;

            $dispatched = transferRaceCreateDispatched($fixtures, 4);

            DB::beginTransaction();
            DB::table('outlets')->where('id', $destination->id)->lockForUpdate()->first();

            $payload = [
                'mode' => 'receive',
                'outlet_id' => (int) $destination->id,
                'actor_id' => $actorId,
                'transfer_id' => (int) $dispatched->id,
                'expected_version' => (int) $dispatched->version,
                'idempotency_key' => 'race-double-receive-'.$dispatched->id,
                'data' => [
                    'items' => [['raw_material_id' => (int) $material->id, 'received_qty' => '4']],
                ],
            ];

            $workerA = transferRaceStartWorker($payload);
            $workerB = transferRaceStartWorker($payload);
            $workers = [$workerA, $workerB];

            transferRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [transferRaceFinishWorker($workerA), transferRaceFinishWorker($workerB)];
            $workers = [];

            expect(collect($results)->where('status', 500)->all())->toBe([], json_encode($results))
                ->and(collect($results)->pluck('status')->all())->toBe([200, 200])
                ->and(collect($results)->where('replayed', true)->count())->toBe(1)
                ->and(StockMovement::query()->where('outlet_id', $destination->id)->where('movement_type', 'TRANSFER_IN')->count())->toBe(1)
                ->and(StockTransfer::query()->findOrFail($dispatched->id)->status)->toBe(StockTransfer::STATUS_RECEIVED)
                ->and((int) StockTransfer::query()->findOrFail($dispatched->id)->version)->toBe((int) $dispatched->version + 1)
                ->and(OutletIngredient::query()->where('outlet_id', $destination->id)->where('raw_material_id', $material->id)->value('stock_qty'))
                ->toBe('14.0000')
                // (12000 + 4000) / 14 = 1142.8571
                ->and(OutletIngredient::query()->where('outlet_id', $destination->id)->where('raw_material_id', $material->id)->value('inventory_value'))
                ->toBe('16000.0000');
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            transferRaceCleanup($fixtures);
        }
    });
});
