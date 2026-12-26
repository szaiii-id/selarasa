<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\GoodsReceipt;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\PurchaseOrderItem;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Services\PurchasingService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for purchasing (PRD-SR-PUR-001).
 * No RefreshDatabase: fixtures are committed so separate PHP processes race
 * over the same rows, and cleanup is explicit.
 */

beforeEach(function () {
    if (! Schema::hasTable('goods_receipts')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function purRacePhpCommand(): array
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
function purRaceStartWorker(array $payload): Process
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
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
    ];

    $process = new Process(
        [
            ...purRacePhpCommand(),
            base_path('tests/Support/purchasing_race_worker.php'),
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
function purRaceFinishWorker(Process $process): array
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

function purRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_purchasing_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function purRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) purRaceProbe()->scalar(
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
function purRaceFixtures(): array
{
    $suffix = strtoupper(Str::random(4));
    $outlet = Outlet::factory()->create([
        'code' => 'PUR-RACE-'.$suffix,
        'name' => 'Purchasing Race Outlet '.$suffix,
        'timezone' => 'Asia/Jakarta',
        'is_active' => true,
    ]);
    $admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'pur_race_admin_'.strtolower($suffix),
    ]);
    $unit = Unit::factory()->create(['dimension' => 'mass']);
    $category = RawMaterialCategory::factory()->create();
    $material = RawMaterial::factory()->create([
        'category_id' => $category->id,
        'base_unit_id' => $unit->id,
        'sku' => 'RM-PUR-RACE-'.$suffix,
        'name' => 'Purchasing Race Material',
        'is_active' => true,
    ]);

    return [
        'outlet' => $outlet,
        'admin' => $admin,
        'unit' => $unit,
        'category' => $category,
        'material' => $material,
    ];
}

function purRaceCreateOrder(array $fixtures, string $orderedQty = '10'): array
{
    $service = app(PurchasingService::class);
    $outletId = (int) $fixtures['outlet']->id;
    $actor = $fixtures['admin'];

    $supplier = $service->createSupplier([
        'code' => 'SUP-RACE-'.strtoupper(Str::random(5)),
        'name' => 'Race Supplier',
        'payment_terms_days' => 30,
    ], $actor);

    $po = $service->createPurchaseOrder($outletId, [
        'supplier_id' => (int) $supplier->id,
        'order_date' => '2026-12-20',
        'tax_treatment' => 'non_pkp_capitalize',
        'tax_percent_snapshot' => '0',
        'is_tax_inclusive' => false,
        'items' => [[
            'raw_material_id' => (int) $fixtures['material']->id,
            'purchase_unit_id' => (int) $fixtures['unit']->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => $orderedQty,
            'unit_price_gross' => '1000',
        ]],
    ], $actor);

    $po = $service->issuePurchaseOrder((int) $po->id, $outletId, (int) $po->version, $actor);

    return ['supplier' => $supplier, 'po' => $po];
}

function purRaceCreateReceipt(array $fixtures, int $poId, string $receivedQty): GoodsReceipt
{
    return app(PurchasingService::class)->createGoodsReceipt((int) $fixtures['outlet']->id, [
        'purchase_order_id' => $poId,
        'received_date' => '2026-12-22',
        'items' => [[
            'purchase_order_item_id' => (int) PurchaseOrderItem::query()->where('purchase_order_id', $poId)->value('id'),
            'received_input_qty' => $receivedQty,
        ]],
    ], $fixtures['admin']);
}

function purRaceCleanup(array $fixtures, array $extra = []): void
{
    $outletId = (int) $fixtures['outlet']->id;
    $materialId = (int) $fixtures['material']->id;
    $unitId = (int) $fixtures['unit']->id;
    $categoryId = (int) $fixtures['category']->id;
    $adminId = (string) $fixtures['admin']->id;
    $supplierIds = array_map(static fn ($supplier): int => (int) $supplier->id, $extra['suppliers'] ?? []);

    DB::transaction(function () use ($outletId, $materialId, $unitId, $categoryId, $adminId, $supplierIds): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        DB::table('purchasing_events')->where('outlet_id', $outletId)->delete();
        DB::table('goods_receipt_items')->whereIn('goods_receipt_id', DB::table('goods_receipts')->where('outlet_id', $outletId)->pluck('id'))->delete();
        DB::table('goods_receipts')->where('outlet_id', $outletId)->delete();
        DB::table('purchase_order_items')->whereIn('purchase_order_id', DB::table('purchase_orders')->where('outlet_id', $outletId)->pluck('id'))->delete();
        DB::table('purchase_orders')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_po_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_gr_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_supplier_invoice_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('stock_movements')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_ingredients')->where('outlet_id', $outletId)->delete();
        if ($supplierIds !== []) {
            DB::table('supplier_items')->whereIn('supplier_id', $supplierIds)->delete();
            DB::table('suppliers')->whereIn('id', $supplierIds)->delete();
        }
        DB::table('raw_materials')->where('id', $materialId)->delete();
        DB::table('raw_material_categories')->where('id', $categoryId)->delete();
        DB::table('units')->where('id', $unitId)->delete();
        DB::table('users')->where('id', $adminId)->delete();
        DB::table('outlets')->where('id', $outletId)->delete();
    });

    DB::purge('pgsql_purchasing_probe');
}

describe('purchasing concurrency', function () {
    it('posts a goods receipt exactly once when two processes race to post the same GR', function () {
        $fixtures = purRaceFixtures();
        $workers = [];
        $extra = [];

        try {
            $order = purRaceCreateOrder($fixtures, '5');
            $extra['suppliers'][] = $order['supplier'];
            $gr = purRaceCreateReceipt($fixtures, (int) $order['po']->id, '5');

            DB::beginTransaction();
            DB::table('outlets')->where('id', $fixtures['outlet']->id)->lockForUpdate()->first();

            $basePayload = [
                'outlet_id' => (int) $fixtures['outlet']->id,
                'actor_id' => (string) $fixtures['admin']->id,
                'goods_receipt_id' => (int) $gr->id,
                'expected_version' => (int) $gr->version,
            ];

            $workerA = purRaceStartWorker($basePayload + ['idempotency_key' => 'race-post-a-'.$gr->id]);
            $workerB = purRaceStartWorker($basePayload + ['idempotency_key' => 'race-post-b-'.$gr->id]);
            $workers = [$workerA, $workerB];

            purRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [purRaceFinishWorker($workerA), purRaceFinishWorker($workerB)];
            $workers = [];

            $statuses = collect($results)->pluck('status')->sort()->values()->all();
            expect(collect($results)->where('status', 500)->all())->toBe([], json_encode($results))
                ->and($statuses)->toBe([200, 409])
                ->and(collect($results)->firstWhere('status', 409)['code'] ?? null)->toBe('invalid_status')
                ->and(collect($results)->firstWhere('status', 200)['goods_receipt_status'] ?? null)->toBe('posted')
                ->and(StockMovement::query()->where('outlet_id', $fixtures['outlet']->id)->where('movement_type', 'PURCHASE_IN')->count())->toBe(1)
                ->and((int) DB::table('goods_receipts')->where('id', $gr->id)->value('version'))->toBe((int) $gr->version + 1)
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->value('stock_qty'))->toBe('5.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->value('inventory_value'))->toBe('5000.0000');
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            purRaceCleanup($fixtures, $extra);
        }
    });

    it('allows only one of two competing 6-unit receipts on a 10-unit PO without deadlock', function () {
        $fixtures = purRaceFixtures();
        $workers = [];
        $extra = [];

        try {
            $order = purRaceCreateOrder($fixtures, '10');
            $extra['suppliers'][] = $order['supplier'];
            $grA = purRaceCreateReceipt($fixtures, (int) $order['po']->id, '6');
            $grB = purRaceCreateReceipt($fixtures, (int) $order['po']->id, '6');

            DB::beginTransaction();
            DB::table('outlets')->where('id', $fixtures['outlet']->id)->lockForUpdate()->first();

            $workerA = purRaceStartWorker([
                'outlet_id' => (int) $fixtures['outlet']->id,
                'actor_id' => (string) $fixtures['admin']->id,
                'goods_receipt_id' => (int) $grA->id,
                'expected_version' => (int) $grA->version,
                'idempotency_key' => 'race-gr-a-'.$grA->id,
            ]);
            $workerB = purRaceStartWorker([
                'outlet_id' => (int) $fixtures['outlet']->id,
                'actor_id' => (string) $fixtures['admin']->id,
                'goods_receipt_id' => (int) $grB->id,
                'expected_version' => (int) $grB->version,
                'idempotency_key' => 'race-gr-b-'.$grB->id,
            ]);
            $workers = [$workerA, $workerB];

            purRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [purRaceFinishWorker($workerA), purRaceFinishWorker($workerB)];
            $workers = [];

            $statuses = collect($results)->pluck('status')->sort()->values()->all();
            $conflict = collect($results)->firstWhere('status', 409);
            $success = collect($results)->firstWhere('status', 200);

            expect(collect($results)->where('status', 500)->all())->toBe([], json_encode($results))
                ->and($statuses)->toBe([200, 409])
                ->and($conflict['code'] ?? null)->toBe('gr_exceeds_po_remaining')
                ->and($success['purchase_order_status'] ?? null)->toBe('partially_received')
                ->and(StockMovement::query()->where('outlet_id', $fixtures['outlet']->id)->where('movement_type', 'PURCHASE_IN')->count())->toBe(1)
                ->and((string) DB::table('purchase_order_items')->where('purchase_order_id', $order['po']->id)->value('received_input_qty'))->toBe('6.0000')
                ->and((string) DB::table('purchase_order_items')->where('purchase_order_id', $order['po']->id)->value('posted_inventory_cost_total'))->toBe('6000.00')
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->value('stock_qty'))->toBe('6.0000')
                ->and(OutletIngredient::query()->where('outlet_id', $fixtures['outlet']->id)->value('inventory_value'))->toBe('6000.0000');
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            purRaceCleanup($fixtures, $extra);
        }
    });
});
