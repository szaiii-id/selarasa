<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockOpnameService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for the stock opname lifecycle.
 * No RefreshDatabase: fixtures are committed so separate PHP processes race
 * over the same rows, and cleanup is explicit.
 */

beforeEach(function () {
    if (! Schema::hasTable('stock_opnames')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function opnameRacePhpCommand(): array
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
function opnameRaceStartWorker(array $payload): Process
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
            ...opnameRacePhpCommand(),
            base_path('tests/Support/stock_opname_race_worker.php'),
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
function opnameRaceFinishWorker(Process $process): array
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

function opnameRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_opname_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function opnameRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) opnameRaceProbe()->scalar(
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
function opnameRaceFixtures(int $materialCount = 1): array
{
    $outlet = Outlet::factory()->create([
        'code' => 'OPNR-'.strtoupper(Str::random(5)),
        'name' => 'Opname Race Outlet',
        'is_active' => true,
    ]);
    $admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $manager = User::factory()->create(['role' => Role::Manager->value, 'is_active' => true]);
    $inventory = User::factory()->create(['role' => Role::Inventory->value, 'is_active' => true]);
    $unit = Unit::factory()->create(['dimension' => 'mass']);
    $category = RawMaterialCategory::factory()->create();

    $materials = [];
    $balances = [];

    for ($i = 0; $i < $materialCount; $i++) {
        $material = RawMaterial::factory()->create([
            'category_id' => $category->id,
            'base_unit_id' => $unit->id,
            'sku' => 'RM-RACE-'.$i.'-'.Str::upper(Str::random(4)),
            'name' => 'Race Material '.$i,
            'is_active' => true,
        ]);
        $balance = OutletIngredient::factory()->create([
            'outlet_id' => $outlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => '10',
            'minimum_stock' => '0',
            'wac_unit_cost' => '1000',
            'inventory_value' => '10000',
            'needs_cost_baseline' => false,
        ]);
        $materials[] = $material;
        $balances[] = $balance;
    }

    return [
        'outlet' => $outlet,
        'admin' => $admin,
        'manager' => $manager,
        'inventory' => $inventory,
        'unit' => $unit,
        'category' => $category,
        'materials' => $materials,
        'balances' => $balances,
    ];
}

/**
 * @param  list<int>  $materialIds
 */
function opnameRaceCreateSubmitted(array $fixtures, array $countedByMaterial): StockOpname
{
    $service = app(StockOpnameService::class);
    $outletId = (int) $fixtures['outlet']->id;
    $actor = $fixtures['manager'];

    $opname = $service->create($actor, $outletId, [
        'scope_type' => 'selected',
        'scope_meta' => ['raw_material_ids' => array_map('intval', array_keys($countedByMaterial))],
    ]);
    $opname = $service->start($opname->id, $actor, $outletId);
    $items = $service->show($opname->id, $outletId)->items;

    $updates = [];

    foreach ($items as $item) {
        $updates[] = [
            'id' => $item->id,
            'counted_qty' => (string) ($countedByMaterial[(int) $item->raw_material_id] ?? '0'),
            'reason_code' => 'shrinkage',
        ];
    }

    $opname = $service->updateItems($opname->id, $actor, $outletId, (int) $opname->version, $updates);

    return $service->submit($opname->id, $actor, $outletId);
}

function opnameRaceCleanup(array $fixtures): void
{
    $outletId = (int) $fixtures['outlet']->id;
    $materialIds = array_map(static fn ($material): int => (int) $material->id, $fixtures['materials']);
    $unitId = (int) $fixtures['unit']->id;
    $categoryId = (int) $fixtures['category']->id;
    $userIds = [
        (string) $fixtures['admin']->id,
        (string) $fixtures['manager']->id,
        (string) $fixtures['inventory']->id,
    ];

    DB::transaction(function () use ($outletId, $materialIds, $unitId, $categoryId, $userIds): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        $opnameIds = DB::table('stock_opnames')->where('outlet_id', $outletId)->pluck('id')->all();

        if ($opnameIds !== []) {
            DB::table('stock_opname_active_locks')->whereIn('stock_opname_id', $opnameIds)->delete();
            DB::table('stock_opname_events')->whereIn('stock_opname_id', $opnameIds)->delete();
            DB::table('stock_opname_items')->whereIn('stock_opname_id', $opnameIds)->delete();
            DB::table('stock_opnames')->whereIn('id', $opnameIds)->delete();
        }

        DB::table('stock_movements')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_opname_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_ingredients')->where('outlet_id', $outletId)->delete();
        DB::table('raw_materials')->whereIn('id', $materialIds)->delete();
        DB::table('raw_material_categories')->where('id', $categoryId)->delete();
        DB::table('units')->where('id', $unitId)->delete();
        DB::table('users')->whereIn('id', $userIds)->delete();
        DB::table('outlets')->where('id', $outletId)->delete();
    });

    DB::purge('pgsql_opname_probe');
}

describe('stock opname concurrency', function () {

    it('posts exactly once per item when two approve processes race with the same idempotency key', function () {
        $fixtures = opnameRaceFixtures(2);
        $workers = [];

        try {
            $m0 = $fixtures['materials'][0];
            $m1 = $fixtures['materials'][1];
            $opname = opnameRaceCreateSubmitted($fixtures, [
                $m0->id => '8',
                $m1->id => '8',
            ]);

            DB::beginTransaction();
            DB::table('outlets')->where('id', $fixtures['outlet']->id)->lockForUpdate()->first();

            $base = [
                'mode' => 'approve',
                'outlet_id' => (int) $fixtures['outlet']->id,
                'actor_id' => (string) $fixtures['manager']->id,
                'opname_id' => (int) $opname->id,
                'expected_version' => (int) $opname->version,
                'idempotency_key' => 'race-approve-'.$opname->id,
            ];

            $workerA = opnameRaceStartWorker($base);
            $workerB = opnameRaceStartWorker($base);
            $workers = [$workerA, $workerB];

            opnameRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [opnameRaceFinishWorker($workerA), opnameRaceFinishWorker($workerB)];
            $workers = [];

            expect(collect($results)->where('status', 500))->toBeEmpty()
                ->and(collect($results)->pluck('status')->all())->toBe([200, 200])
                ->and(collect($results)->where('replayed', true)->count())->toBe(1)
                ->and(StockMovement::query()->where('reference_id', 'stock_opname:'.$opname->id)->count())->toBe(2)
                ->and(StockMovement::query()->where('reference_id', 'stock_opname:'.$opname->id)->pluck('raw_material_id')->sort()->values()->all())
                ->toBe(collect([$m0->id, $m1->id])->sort()->values()->all())
                ->and(StockOpname::query()->findOrFail($opname->id)->status)->toBe(StockOpname::STATUS_POSTED)
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->where('raw_material_id', $m0->id)->value('stock_qty'))
                ->toBe('8.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->where('raw_material_id', $m1->id)->value('stock_qty'))
                ->toBe('8.0000')
                ->and(DB::table('stock_opname_active_locks')->where('stock_opname_id', $opname->id)->count())->toBe(0);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            opnameRaceCleanup($fixtures);
        }
    });

    it('serializes approve against a concurrent SALE_OUT without deadlock and keeps balances consistent', function () {
        $fixtures = opnameRaceFixtures(1);
        $workers = [];

        try {
            $material = $fixtures['materials'][0];
            $opname = opnameRaceCreateSubmitted($fixtures, [$material->id => '8']);

            // Barrier on the raw material row both operations lock.
            DB::beginTransaction();
            DB::table('raw_materials')->where('id', $material->id)->lockForUpdate()->first();

            $approveWorker = opnameRaceStartWorker([
                'mode' => 'approve',
                'outlet_id' => (int) $fixtures['outlet']->id,
                'actor_id' => (string) $fixtures['manager']->id,
                'opname_id' => (int) $opname->id,
                'expected_version' => (int) $opname->version,
                'idempotency_key' => 'race-approve-vs-sale',
            ]);
            $saleWorker = opnameRaceStartWorker([
                'mode' => 'outbound',
                'movement_type' => 'SALE_OUT',
                'outlet_id' => (int) $fixtures['outlet']->id,
                'actor_id' => (string) $fixtures['admin']->id,
                'raw_material_id' => (int) $material->id,
                'quantity' => '3',
                'reason' => 'Concurrent SALE_OUT',
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workers = [$approveWorker, $saleWorker];

            opnameRaceWaitForLockWaiters(2, $approveWorker, $saleWorker);
            DB::commit();

            $approveResult = opnameRaceFinishWorker($approveWorker);
            $saleResult = opnameRaceFinishWorker($saleWorker);
            $workers = [];

            expect(collect([$approveResult, $saleResult])->where('status', 500)->all())
                ->toBe([], 'approve='.json_encode($approveResult).' sale='.json_encode($saleResult))
                ->and($approveResult['status'])->toBe(200)
                ->and($saleResult['status'])->toBe(201)
                ->and(StockMovement::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe(2)
                ->and(StockMovement::query()->where('outlet_id', $fixtures['outlet']->id)->where('movement_type', 'MANUAL_ADJUST')->count())->toBe(1)
                ->and(StockMovement::query()->where('outlet_id', $fixtures['outlet']->id)->where('movement_type', 'SALE_OUT')->count())->toBe(1)
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->where('raw_material_id', $material->id)->value('stock_qty'))
                ->toBe('5.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->where('raw_material_id', $material->id)->value('inventory_value'))
                ->toBe('5000.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->where('raw_material_id', $material->id)->value('wac_unit_cost'))
                ->toBe('1000.0000')
                ->and(StockOpname::query()->findOrFail($opname->id)->status)->toBe(StockOpname::STATUS_POSTED);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            opnameRaceCleanup($fixtures);
        }
    });

    it('lets exactly one of two overlapping starts succeed and returns 409 opname_material_overlap for the other', function () {
        $fixtures = opnameRaceFixtures(1);
        $workers = [];

        try {
            $material = $fixtures['materials'][0];
            $service = app(StockOpnameService::class);
            $outletId = (int) $fixtures['outlet']->id;

            $first = $service->create($fixtures['manager'], $outletId, [
                'scope_type' => 'selected',
                'scope_meta' => ['raw_material_ids' => [$material->id]],
            ]);
            $second = $service->create($fixtures['inventory'], $outletId, [
                'scope_type' => 'selected',
                'scope_meta' => ['raw_material_ids' => [$material->id]],
            ]);

            DB::beginTransaction();
            DB::table('outlets')->where('id', $outletId)->lockForUpdate()->first();

            $workerA = opnameRaceStartWorker([
                'mode' => 'start',
                'outlet_id' => $outletId,
                'actor_id' => (string) $fixtures['manager']->id,
                'opname_id' => (int) $first->id,
            ]);
            $workerB = opnameRaceStartWorker([
                'mode' => 'start',
                'outlet_id' => $outletId,
                'actor_id' => (string) $fixtures['inventory']->id,
                'opname_id' => (int) $second->id,
            ]);
            $workers = [$workerA, $workerB];

            opnameRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [opnameRaceFinishWorker($workerA), opnameRaceFinishWorker($workerB)];
            $workers = [];

            $success = collect($results)->firstWhere('status', 200);
            $conflict = collect($results)->firstWhere('status', 409);

            expect(collect($results)->where('status', 500))->toBeEmpty()
                ->and($success)->not->toBeNull()
                ->and($conflict)->not->toBeNull()
                ->and($conflict['code'])->toBe('opname_material_overlap')
                ->and(DB::table('stock_opname_active_locks')->where('outlet_id', $outletId)->where('raw_material_id', $material->id)->count())->toBe(1)
                ->and(StockOpname::query()->where('outlet_id', $outletId)->where('status', StockOpname::STATUS_IN_PROGRESS)->count())->toBe(1)
                ->and(StockOpname::query()->where('outlet_id', $outletId)->where('status', StockOpname::STATUS_DRAFT)->count())->toBe(1);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            opnameRaceCleanup($fixtures);
        }
    });
});
