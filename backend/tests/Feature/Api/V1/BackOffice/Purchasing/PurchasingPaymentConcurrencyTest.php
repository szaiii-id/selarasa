<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\Unit;
use App\Models\User;
use App\Services\PurchasingService;
use App\Services\SupplierInvoiceService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process concurrency test for supplier payments (PRD-SR-PUR-001).
 * No RefreshDatabase: fixtures are committed so separate PHP processes race
 * over the same invoice, and cleanup is explicit.
 */

beforeEach(function () {
    if (! Schema::hasTable('supplier_payments')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function payRacePhpCommand(): array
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
function payRaceStartWorker(array $payload): Process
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
            ...payRacePhpCommand(),
            base_path('tests/Support/purchasing_payment_race_worker.php'),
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
function payRaceFinishWorker(Process $process): array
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

function payRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_purchasing_payment_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function payRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) payRaceProbe()->scalar(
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
function payRaceFixtures(): array
{
    $suffix = strtoupper(Str::random(4));
    $outlet = Outlet::factory()->create([
        'code' => 'PAY-RACE-'.$suffix,
        'name' => 'Payment Race Outlet '.$suffix,
        'timezone' => 'Asia/Jakarta',
        'is_active' => true,
    ]);
    $admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'pay_race_admin_'.strtolower($suffix),
    ]);
    $unit = Unit::factory()->create(['dimension' => 'mass']);
    $category = RawMaterialCategory::factory()->create();
    $material = RawMaterial::factory()->create([
        'category_id' => $category->id,
        'base_unit_id' => $unit->id,
        'sku' => 'RM-PAY-RACE-'.$suffix,
        'name' => 'Payment Race Material',
        'is_active' => true,
    ]);

    $purchasing = app(PurchasingService::class);
    $supplier = $purchasing->createSupplier([
        'code' => 'SUP-PAY-RACE-'.$suffix,
        'name' => 'Payment Race Supplier',
        'payment_terms_days' => 30,
    ], $admin);
    $po = $purchasing->createPurchaseOrder((int) $outlet->id, [
        'supplier_id' => (int) $supplier->id,
        'order_date' => '2026-12-20',
        'tax_treatment' => 'non_pkp_capitalize',
        'tax_percent_snapshot' => '0',
        'is_tax_inclusive' => false,
        'items' => [[
            'raw_material_id' => (int) $material->id,
            'purchase_unit_id' => (int) $unit->id,
            'conversion_factor' => '1',
            'ordered_input_qty' => '1',
            'unit_price_gross' => '1000000',
        ]],
    ], $admin);
    $po = $purchasing->issuePurchaseOrder((int) $po->id, (int) $outlet->id, (int) $po->version, $admin);
    $poItemId = (int) $po->items->first()->id;
    $gr = $purchasing->createGoodsReceipt((int) $outlet->id, [
        'purchase_order_id' => (int) $po->id,
        'received_date' => '2026-12-22',
        'items' => [[
            'purchase_order_item_id' => $poItemId,
            'received_input_qty' => '1',
        ]],
    ], $admin);
    $purchasing->postGoodsReceipt((int) $gr->id, (int) $outlet->id, (int) $gr->version, 'pay-race-gr-'.$gr->id, $admin);
    $invoice = app(SupplierInvoiceService::class)->createInvoice((int) $outlet->id, [
        'purchase_order_id' => (int) $po->id,
        'invoice_number' => 'INV-RACE-'.$suffix,
        'invoice_date' => '2026-12-20',
        'items' => [[
            'purchase_order_item_id' => $poItemId,
            'billed_input_qty' => '1',
        ]],
    ], $admin);

    return [
        'outlet' => $outlet,
        'admin' => $admin,
        'unit' => $unit,
        'category' => $category,
        'material' => $material,
        'supplier' => $supplier,
        'po' => $po,
        'invoice' => $invoice,
    ];
}

function payRaceCleanup(array $fixtures): void
{
    $outletId = (int) $fixtures['outlet']->id;
    $materialId = (int) $fixtures['material']->id;
    $unitId = (int) $fixtures['unit']->id;
    $categoryId = (int) $fixtures['category']->id;
    $adminId = (string) $fixtures['admin']->id;
    $supplierId = (int) $fixtures['supplier']->id;
    $poId = (int) $fixtures['po']->id;

    DB::transaction(function () use ($outletId, $materialId, $unitId, $categoryId, $adminId, $supplierId, $poId): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        DB::table('purchasing_events')->where('outlet_id', $outletId)->delete();
        DB::table('supplier_payments')->where('outlet_id', $outletId)->delete();
        $invoiceIds = DB::table('supplier_invoices')->where('outlet_id', $outletId)->pluck('id')->all();
        if ($invoiceIds !== []) {
            DB::table('supplier_invoice_items')->whereIn('supplier_invoice_id', $invoiceIds)->delete();
        }
        DB::table('supplier_invoices')->where('outlet_id', $outletId)->delete();
        $grIds = DB::table('goods_receipts')->where('outlet_id', $outletId)->pluck('id')->all();
        if ($grIds !== []) {
            DB::table('goods_receipt_items')->whereIn('goods_receipt_id', $grIds)->delete();
        }
        DB::table('goods_receipts')->where('outlet_id', $outletId)->delete();
        DB::table('purchase_order_items')->where('purchase_order_id', $poId)->delete();
        DB::table('purchase_orders')->where('id', $poId)->delete();
        DB::table('outlet_po_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_gr_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_supplier_invoice_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('stock_movements')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_ingredients')->where('outlet_id', $outletId)->delete();
        DB::table('supplier_items')->where('supplier_id', $supplierId)->delete();
        DB::table('suppliers')->where('id', $supplierId)->delete();
        DB::table('raw_materials')->where('id', $materialId)->delete();
        DB::table('raw_material_categories')->where('id', $categoryId)->delete();
        DB::table('units')->where('id', $unitId)->delete();
        DB::table('users')->where('id', $adminId)->delete();
        DB::table('outlets')->where('id', $outletId)->delete();
    });

    DB::purge('pgsql_purchasing_payment_probe');
}

describe('purchasing payment concurrency', function () {
    it('allows only one of two competing 600k payments against a 1M invoice without deadlock', function () {
        $fixtures = payRaceFixtures();
        $workers = [];

        try {
            $invoice = $fixtures['invoice'];
            expect($invoice->grand_total)->toBe('1000000.00');

            DB::beginTransaction();
            DB::table('outlets')->where('id', $fixtures['outlet']->id)->lockForUpdate()->first();

            $base = [
                'outlet_id' => (int) $fixtures['outlet']->id,
                'actor_id' => (string) $fixtures['admin']->id,
                'invoice_id' => (int) $invoice->id,
                'amount' => '600000',
                'payment_method' => 'bank_transfer',
                'payment_date' => '2026-12-25',
            ];
            $workerA = payRaceStartWorker($base + ['idempotency_key' => 'race-pay-a-'.$invoice->id, 'reference_number' => 'RACE-A']);
            $workerB = payRaceStartWorker($base + ['idempotency_key' => 'race-pay-b-'.$invoice->id, 'reference_number' => 'RACE-B']);
            $workers = [$workerA, $workerB];

            payRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [payRaceFinishWorker($workerA), payRaceFinishWorker($workerB)];
            $workers = [];

            $statuses = collect($results)->pluck('status')->sort()->values()->all();
            $conflict = collect($results)->firstWhere('status', 409);
            $success = collect($results)->firstWhere('status', 201);

            expect(collect($results)->where('status', 500)->all())->toBe([], json_encode($results))
                ->and($statuses)->toBe([201, 409])
                ->and($conflict['code'] ?? null)->toBe('invoice_overpayment')
                ->and($success['invoice_status'] ?? null)->toBe('partially_paid')
                ->and($success['paid_amount'] ?? null)->toBe('600000.00')
                ->and(SupplierPayment::query()->where('supplier_invoice_id', $invoice->id)->count())->toBe(1)
                ->and(SupplierInvoice::query()->findOrFail($invoice->id)->paid_amount)->toBe('600000.00')
                ->and(SupplierInvoice::query()->findOrFail($invoice->id)->status)->toBe('partially_paid')
                ->and((int) SupplierInvoice::query()->findOrFail($invoice->id)->version)->toBe(2);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            payRaceCleanup($fixtures);
        }
    });
});
