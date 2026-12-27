<?php

declare(strict_types=1);

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\OfflineSyncEvent;
use App\Models\OfflineSyncIssue;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\PosDevice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\RawMaterialCategory;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\OfflineOrderSyncService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for offline sync
 * (PRD-SR-OFF-001). No RefreshDatabase: fixtures are committed so two PHP
 * processes race over the same rows; cleanup is explicit.
 */

beforeEach(function () {
    if (! Schema::hasTable('offline_sync_events')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function offRacePhpCommand(): array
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
function offRaceStartWorker(array $payload): Process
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
            ...offRacePhpCommand(),
            base_path('tests/Support/offline_sync_race_worker.php'),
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
function offRaceFinishWorker(Process $process): array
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

function offRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_offline_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function offRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) offRaceProbe()->scalar(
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
function offRaceFixtures(): array
{
    $suffix = strtoupper(Str::random(4));

    $outlet = Outlet::factory()->create([
        'code' => 'OFF-RACE-'.$suffix,
        'name' => 'Offline Race Outlet '.$suffix,
        'timezone' => 'Asia/Jakarta',
        'is_active' => true,
    ]);

    $cashier = User::factory()->create([
        'role' => Role::Cashier->value,
        'is_active' => true,
        'username' => 'off_race_cashier_'.strtolower($suffix),
    ]);

    $admin = User::factory()->create([
        'role' => Role::Admin->value,
        'is_active' => true,
        'username' => 'off_race_admin_'.strtolower($suffix),
    ]);

    $shift = Shift::factory()->create([
        'outlet_id' => $outlet->id,
        'start_time' => '00:00:00',
        'end_time' => '23:59:59',
    ]);

    $cashierShift = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier->id,
        'shift_id' => $shift->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    $channel = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_DIRECT]);
    $channelConfig = OutletSalesChannel::factory()->create([
        'outlet_id' => $outlet->id,
        'sales_channel_id' => $channel->id,
        'tax_rate_percent' => '0.00',
        'service_charge_rate_percent' => '0.00',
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
    $category = RawMaterialCategory::factory()->create();
    $material = RawMaterial::factory()->create([
        'category_id' => $category->id,
        'base_unit_id' => $unit->id,
        'sku' => 'RM-OFF-RACE-'.$suffix,
        'name' => 'Race Material '.$suffix,
        'is_active' => true,
    ]);
    $balance = OutletIngredient::factory()->create([
        'outlet_id' => $outlet->id,
        'raw_material_id' => $material->id,
        'stock_qty' => '100.0000',
        'wac_unit_cost' => '2000.00',
        'inventory_value' => '200000.0000',
        'needs_cost_baseline' => false,
    ]);
    VariantRecipe::factory()->create([
        'product_variant_id' => $variant->id,
        'raw_material_id' => $material->id,
        'unit_id' => $unit->id,
        'net_qty' => '10.0000',
    ]);

    $device = PosDevice::query()->create([
        'outlet_id' => $outlet->id,
        'device_uuid' => (string) Str::uuid(),
        'device_code' => 'POS1',
        'label' => 'Race Device',
        'is_active' => true,
        'registered_by' => $cashier->id,
    ]);

    $clientUuid = (string) Str::uuid();
    $order = [
        'client_order_uuid' => $clientUuid,
        'offline_ref_number' => 'OFF-POS1-'.now()->format('Ymd').'-0001',
        'cashier_shift_id' => $cashierShift->id,
        'cashier_user_id' => $cashier->id,
        'channel_id' => $channel->id,
        'tax_config' => [
            'tax_rate_percent' => '0.00',
            'service_charge_rate_percent' => '0.00',
            'tax_inclusive' => false,
            'service_charge_taxable' => true,
        ],
        'rounding_mode' => 'none',
        'device_occurred_at' => now()->toIso8601String(),
        'occurred_at' => now()->toIso8601String(),
        'catalog_version' => 'race-v1',
        'subtotal_amount' => '25000.00',
        'service_charge_amount' => '0.00',
        'item_tax_amount' => '0.00',
        'service_charge_tax_amount' => '0.00',
        'tax_amount' => '0.00',
        'rounding_amount' => '0.00',
        'grand_total' => '25000.00',
        'items' => [[
            'variant_id' => $variant->id,
            'quantity' => 1,
            'product_name' => $product->name,
            'variant_name' => $variant->name,
            'sku' => $variant->sku,
            'unit_base_price' => '25000.00',
            'unit_modifiers_total' => '0.00',
            'unit_price' => '25000.00',
            'line_subtotal' => '25000.00',
            'is_taxable' => true,
            'is_service_chargeable' => true,
            'selected_option_ids' => [],
            'modifiers' => [],
            'notes' => null,
        ]],
        'payments' => [[
            'payment_method' => 'cash',
            'amount' => '25000.00',
            'cash_received' => '25000.00',
            'reference_number' => null,
            'issuer_label' => null,
            'card_last4' => null,
        ]],
    ];

    return compact(
        'outlet',
        'cashier',
        'admin',
        'shift',
        'cashierShift',
        'channel',
        'channelConfig',
        'product',
        'variant',
        'unit',
        'category',
        'material',
        'balance',
        'device',
        'clientUuid',
        'order',
    );
}

function offRaceCleanup(array $fixtures): void
{
    $outletId = (int) $fixtures['outlet']->id;

    DB::transaction(function () use ($fixtures, $outletId): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        $orderIds = DB::table('orders')->where('outlet_id', $outletId)->pluck('id');

        DB::table('offline_sync_events')->where('outlet_id', $outletId)->delete();
        DB::table('offline_sync_issues')->where('outlet_id', $outletId)->delete();
        DB::table('order_payments')->whereIn('order_id', $orderIds)->delete();
        $itemIds = DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id');
        DB::table('order_item_modifiers')->whereIn('order_item_id', $itemIds)->delete();
        DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();
        DB::table('outlet_order_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('pos_devices')->where('outlet_id', $outletId)->delete();
        DB::table('stock_movements')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_ingredients')->where('outlet_id', $outletId)->delete();
        DB::table('variant_recipes')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('outlet_variant_channel_prices')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('outlet_product_variants')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('product_variants')->where('id', $fixtures['variant']->id)->delete();
        DB::table('products')->where('id', $fixtures['product']->id)->delete();
        DB::table('outlet_sales_channels')->where('id', $fixtures['channelConfig']->id)->delete();
        DB::table('sales_channels')->where('id', $fixtures['channel']->id)->delete();
        DB::table('cashier_shifts')->where('id', $fixtures['cashierShift']->id)->delete();
        DB::table('shifts')->where('id', $fixtures['shift']->id)->delete();
        DB::table('raw_materials')->where('id', $fixtures['material']->id)->delete();
        DB::table('raw_material_categories')->where('id', $fixtures['category']->id)->delete();
        DB::table('units')->where('id', $fixtures['unit']->id)->delete();
        DB::table('users')->whereIn('id', [$fixtures['cashier']->id, $fixtures['admin']->id])->delete();
        DB::table('outlets')->where('id', $outletId)->delete();
    });

    DB::purge('pgsql_offline_probe');
}

describe('offline sync under concurrency', function () {
    it('creates exactly one order and one SALE_OUT when two processes sync the same client_order_uuid', function () {
        $fixtures = offRaceFixtures();
        $workers = [];

        try {
            $request = [
                'device_uuid' => $fixtures['device']->device_uuid,
                'orders' => [$fixtures['order']],
            ];

            DB::beginTransaction();
            DB::table('outlets')->where('id', $fixtures['outlet']->id)->lockForUpdate()->first();

            $workerA = offRaceStartWorker([
                'action' => 'sync',
                'actor_id' => (string) $fixtures['cashier']->id,
                'request' => $request,
            ]);
            $workerB = offRaceStartWorker([
                'action' => 'sync',
                'actor_id' => (string) $fixtures['cashier']->id,
                'request' => $request,
            ]);
            $workers = [$workerA, $workerB];

            offRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [offRaceFinishWorker($workerA), offRaceFinishWorker($workerB)];
            $workers = [];

            expect(collect($results)->where('status', 500)->all())->toBe([], json_encode($results))
                ->and(collect($results)->pluck('status')->all())->toBe([200, 200]);

            $orderResults = collect($results)->flatMap(fn (array $result): array => $result['results'] ?? [])->all();
            $statuses = collect($orderResults)->pluck('status')->sort()->values()->all();

            expect($statuses)->toBe(['already_synced', 'synced'])
                ->and(Order::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe(1)
                ->and(StockMovement::query()
                    ->where('outlet_id', $fixtures['outlet']->id)
                    ->where('movement_type', 'SALE_OUT')
                    ->count())->toBe(1)
                ->and(OutletIngredient::query()
                    ->where('outlet_id', $fixtures['outlet']->id)
                    ->where('raw_material_id', $fixtures['material']->id)
                    ->value('stock_qty'))->toBe('90.0000')
                ->and(OfflineSyncEvent::query()
                    ->where('outlet_id', $fixtures['outlet']->id)
                    ->where('event_type', 'order_synced')
                    ->count())->toBe(1)
                ->and(OfflineSyncEvent::query()
                    ->where('outlet_id', $fixtures['outlet']->id)
                    ->where('event_type', 'order_sync_replayed')
                    ->count())->toBe(1);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            offRaceCleanup($fixtures);
        }
    });

    it('posts exactly one SALE_OUT when two processes retry the same deferred stock deduction', function () {
        $fixtures = offRaceFixtures();
        $workers = [];

        try {
            // First create a deferred order synchronously (baseline blocked).
            $fixtures['balance']->update(['needs_cost_baseline' => true]);

            $syncResult = app(OfflineOrderSyncService::class)->syncOrders([
                'device_uuid' => $fixtures['device']->device_uuid,
                'orders' => [$fixtures['order']],
            ], $fixtures['cashier']);

            $issueId = (int) $syncResult['results'][0]['issues'][0]['id'];
            $orderId = (int) $syncResult['results'][0]['order_id'];

            expect($syncResult['results'][0]['inventory_deduction_status'])->toBe('deferred')
                ->and(Order::query()->whereKey($orderId)->value('inventory_deduction_status'))->toBe('deferred')
                ->and(OfflineSyncIssue::query()->whereKey($issueId)->value('issue_type'))->toBe('baseline_blocked_deferred');

            // Fix the baseline so retry can post.
            $fixtures['balance']->update([
                'needs_cost_baseline' => false,
                'wac_unit_cost' => '2000.00',
                'inventory_value' => '200000.0000',
            ]);

            DB::beginTransaction();
            DB::table('outlets')->where('id', $fixtures['outlet']->id)->lockForUpdate()->first();

            $baseWorker = [
                'action' => 'retry',
                'actor_id' => (string) $fixtures['admin']->id,
                'outlet_id' => (int) $fixtures['outlet']->id,
                'issue_id' => $issueId,
            ];
            $workerA = offRaceStartWorker($baseWorker);
            $workerB = offRaceStartWorker($baseWorker);
            $workers = [$workerA, $workerB];

            offRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [offRaceFinishWorker($workerA), offRaceFinishWorker($workerB)];
            $workers = [];

            expect(collect($results)->where('status', 500)->all())->toBe([], json_encode($results))
                ->and(collect($results)->pluck('status')->all())->toBe([200, 200])
                ->and(collect($results)->pluck('inventory_deduction_status')->all())->toBe(['posted', 'posted'])
                ->and(collect($results)->pluck('issue_status')->all())->toBe(['resolved', 'resolved'])
                ->and(collect($results)->pluck('replayed')->sort()->values()->all())->toBe([false, true])
                ->and(Order::query()->whereKey($orderId)->value('inventory_deduction_status'))->toBe('posted')
                ->and(OfflineSyncIssue::query()->whereKey($issueId)->value('status'))->toBe('resolved')
                ->and(StockMovement::query()
                    ->where('outlet_id', $fixtures['outlet']->id)
                    ->where('movement_type', 'SALE_OUT')
                    ->count())->toBe(1)
                ->and(OutletIngredient::query()
                    ->where('outlet_id', $fixtures['outlet']->id)
                    ->where('raw_material_id', $fixtures['material']->id)
                    ->value('stock_qty'))->toBe('90.0000');
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            offRaceCleanup($fixtures);
        }
    });
});
