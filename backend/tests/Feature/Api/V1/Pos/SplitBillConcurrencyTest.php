<?php

use App\Contracts\Repositories\OutletPaymentSettingRepositoryInterface;
use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillGroup;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemMaterial;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\OutletDiningSetting;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\Dining\OpenBillService;
use App\Services\Dining\OpenBillSettleService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Real PostgreSQL concurrency races: fixtures are committed so two separate
 * PHP processes each get their own database session, then explicit cleanup
 * removes the committed rows. No RefreshDatabase here.
 */

beforeEach(function () {
    if (! Schema::hasTable('open_bill_groups')) {
        Artisan::call('migrate', ['--force' => true]);
    }
});

/**
 * @return list<string>
 */
function splitRacePhpCommand(): array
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
function splitRaceStartWorker(array $payload): Process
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
            ...splitRacePhpCommand(),
            base_path('tests/Support/split_bill_race_worker.php'),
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
function splitRaceFinishWorker(Process $process): array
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

function splitRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function splitRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) splitRaceProbe()->scalar(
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
function splitRaceFixtures(): array
{
    $outlet = Outlet::factory()->create([
        'code' => 'SPL-'.strtoupper(Str::random(6)),
        'name' => 'Split Race Outlet',
    ]);

    OutletDiningSetting::factory()->create(['outlet_id' => $outlet->id]);
    app(OutletPaymentSettingRepositoryInterface::class)->forOutlet((int) $outlet->id);

    $cashier = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]);
    $cashier2 = User::factory()->create(['role' => Role::Cashier->value, 'is_active' => true]);
    $masterShift = Shift::factory()->create([
        'outlet_id' => $outlet->id,
        'start_time' => '00:00:00',
        'end_time' => '23:59:59',
        'is_active' => true,
    ]);
    $cashierShift = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier->id,
        'shift_id' => $masterShift->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);
    $cashierShift2 = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier2->id,
        'shift_id' => $masterShift->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    $area = DiningArea::factory()->create(['outlet_id' => $outlet->id]);
    $table = DiningTable::factory()->create([
        'outlet_id' => $outlet->id,
        'dining_area_id' => $area->id,
        'code' => 'SR01',
    ]);
    $tableB = DiningTable::factory()->create([
        'outlet_id' => $outlet->id,
        'dining_area_id' => $area->id,
        'code' => 'SR02',
    ]);

    $channel = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_DIRECT]);
    OutletSalesChannel::factory()->create([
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

    return [
        'outlet' => $outlet,
        'cashier' => $cashier,
        'cashier2' => $cashier2,
        'cashierShift' => $cashierShift,
        'cashierShift2' => $cashierShift2,
        'area' => $area,
        'table' => $table,
        'tableB' => $tableB,
        'channel' => $channel,
        'product' => $product,
        'variant' => $variant,
        'unit' => $unit,
        'material' => $material,
    ];
}

function splitRaceCreateBill(array $fixtures, int $itemCount = 2, int $itemQuantity = 1): OpenBill
{
    $shift = CashierShift::query()->findOrFail($fixtures['cashierShift']->id);
    $actor = User::query()->findOrFail($fixtures['cashier']->id);
    $openBills = app(OpenBillService::class);

    $bill = $openBills->open($shift, [
        'channel_id' => (int) $fixtures['channel']->id,
        'dining_table_id' => (int) $fixtures['table']->id,
    ], $actor);

    for ($i = 0; $i < $itemCount; $i++) {
        $openBills->addItem($shift, $bill->fresh(), [
            'expected_version' => $bill->fresh()->version,
            'variant_id' => $fixtures['variant']->id,
            'quantity' => $itemQuantity,
            'selected_option_ids' => [],
        ], $actor);
    }

    $openBills->fire(
        $shift,
        $bill->fresh(),
        $bill->fresh()->version,
        (string) Str::uuid(),
        $actor,
    );

    return $bill->fresh();
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function splitRaceSettleBill(array $fixtures, OpenBill $bill): Order
{
    $shift = CashierShift::query()->findOrFail($fixtures['cashierShift']->id);
    $actor = User::query()->findOrFail($fixtures['cashier']->id);
    $openBills = app(OpenBillService::class);
    $fresh = $bill->fresh();
    $grand = $openBills->quote($fresh, (int) $fixtures['outlet']->id)->grandTotal;

    return app(OpenBillSettleService::class)->settle(
        $shift,
        $fresh,
        $fresh->version,
        $grand,
        'none',
        [['payment_method' => 'cash', 'amount' => $grand, 'cash_received' => bcadd($grand, '100000.00', 2)]],
        (string) Str::uuid(),
        $actor,
    );
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function splitRaceCleanup(array $fixtures): void
{
    $outletId = (int) $fixtures['outlet']->id;
    $variantId = (int) $fixtures['variant']->id;
    $productId = (int) $fixtures['product']->id;
    $materialId = (int) $fixtures['material']->id;
    $unitId = (int) $fixtures['unit']->id;
    $channelId = (int) $fixtures['channel']->id;
    $userId = (string) $fixtures['cashier']->id;
    $tableId = (int) $fixtures['table']->id;
    $tableBId = (int) $fixtures['tableB']->id;
    $areaId = (int) $fixtures['area']->id;
    $cashierShiftId = (int) $fixtures['cashierShift']->id;
    $cashierShift2Id = (int) $fixtures['cashierShift2']->id;
    $cashier2Id = (string) $fixtures['cashier2']->id;
    $masterShiftId = (int) $fixtures['cashierShift']->shift_id;
    $productCategoryId = (int) $fixtures['product']->category_id;
    $materialCategoryId = (int) $fixtures['material']->category_id;

    DB::transaction(function () use (
        $outletId, $variantId, $productId, $materialId, $unitId, $channelId, $userId,
        $tableId, $tableBId, $areaId, $cashierShiftId, $cashierShift2Id, $cashier2Id, $masterShiftId, $productCategoryId, $materialCategoryId
    ): void {
        DB::statement('SET LOCAL session_replication_role = replica');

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

        $orderIds = DB::table('orders')->where('outlet_id', $outletId)->pluck('id')->all();

        if ($orderIds !== []) {
            DB::table('order_voids')->whereIn('order_id', $orderIds)->delete();
            DB::table('order_payments')->whereIn('order_id', $orderIds)->delete();
            $orderItemIds = DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id')->all();

            if ($orderItemIds !== []) {
                DB::table('order_item_modifiers')->whereIn('order_item_id', $orderItemIds)->delete();
            }

            DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
            DB::table('orders')->whereIn('id', $orderIds)->delete();
        }

        DB::table('stock_movements')->where('outlet_id', $outletId)->delete();
        DB::table('stock_movement_requests')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_order_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_open_bill_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_ingredients')->where('outlet_id', $outletId)->delete();
        DB::table('variant_recipe_revisions')->where('product_variant_id', $variantId)->delete();
        DB::table('variant_recipes')->where('product_variant_id', $variantId)->delete();
        DB::table('outlet_variant_channel_prices')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_product_variants')->where('outlet_id', $outletId)->delete();
        DB::table('product_variants')->where('id', $variantId)->delete();
        DB::table('products')->where('id', $productId)->delete();
        DB::table('product_categories')->where('id', $productCategoryId)->delete();
        DB::table('raw_materials')->where('id', $materialId)->delete();
        DB::table('raw_material_categories')->where('id', $materialCategoryId)->delete();
        DB::table('units')->where('id', $unitId)->delete();
        DB::table('outlet_sales_channels')->where('outlet_id', $outletId)->delete();
        DB::table('sales_channels')->where('id', $channelId)->delete();
        DB::table('dining_tables')->whereIn('id', [$tableId, $tableBId])->delete();
        DB::table('dining_areas')->where('id', $areaId)->delete();
        DB::table('cashier_shifts')->whereIn('id', [$cashierShiftId, $cashierShift2Id])->delete();
        DB::table('shifts')->where('id', $masterShiftId)->delete();
        DB::table('outlet_dining_settings')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_payment_settings')->where('outlet_id', $outletId)->delete();
        DB::table('outlet_catalog_settings')->where('outlet_id', $outletId)->delete();
        DB::table('users')->whereIn('id', [$userId, $cashier2Id])->delete();
        DB::table('outlets')->where('id', $outletId)->delete();
    });

    DB::purge('pgsql_probe');
}

describe('split bill under concurrency', function () {

    it('serializes two concurrent splits of different lines without deadlock or double occupancy', function () {
        $fixtures = splitRaceFixtures();
        $workers = [];

        try {
            $bill = splitRaceCreateBill($fixtures, 3);
            $items = OpenBillItem::query()
                ->where('open_bill_id', $bill->id)
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->orderBy('id')
                ->get();
            $groupId = (int) $bill->split_group_id;
            $base = [
                'shift_id' => (int) $fixtures['cashierShift']->id,
                'actor_id' => (string) $fixtures['cashier']->id,
                'bill_id' => (int) $bill->id,
                'expected_version' => (int) $bill->version,
            ];

            DB::beginTransaction();
            DB::table('open_bill_groups')->where('id', $groupId)->lockForUpdate()->first();

            $workerA = splitRaceStartWorker([
                ...$base,
                'mode' => 'split',
                'item_ids' => [(int) $items[0]->id],
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workerB = splitRaceStartWorker([
                ...$base,
                'mode' => 'split',
                'item_ids' => [(int) $items[1]->id],
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workers = [$workerA, $workerB];

            splitRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [splitRaceFinishWorker($workerA), splitRaceFinishWorker($workerB)];
            $workers = [];
            $statuses = array_map(static fn (array $r): int => (int) $r['status'], $results);
            sort($statuses);

            $rejected = collect($results)->firstWhere('status', 409);

            expect($statuses)->toBe([201, 409])
                ->and($rejected['code'] ?? null)->toBe('version_conflict')
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and(OpenBill::query()->where('split_group_id', $groupId)->count())->toBe(2)
                ->and(OpenBill::query()->where('split_group_id', $groupId)->where('status', OpenBill::STATUS_OPEN)->count())->toBe(2)
                ->and(OpenBillGroup::query()->findOrFail($groupId)->closed_at)->toBeNull()
                ->and(OpenBillGroup::query()->where('dining_table_id', $fixtures['table']->id)->whereNull('closed_at')->count())->toBe(1)
                ->and(OpenBillItem::query()->where('open_bill_id', $bill->id)->where('status', OpenBillItem::STATUS_FIRED)->count())->toBe(2)
                ->and(OpenBillEvent::query()->where('event_type', OpenBillEvent::BILL_SPLIT_IN)->count())->toBe(1)
                ->and(OpenBillEvent::query()->where('event_type', OpenBillEvent::BILL_SPLIT_OUT)->count())->toBe(1)
                ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            splitRaceCleanup($fixtures);
        }
    });

    it('serializes split against settle on the same bill without deadlock or partial writes', function () {
        $fixtures = splitRaceFixtures();
        $workers = [];

        try {
            $bill = splitRaceCreateBill($fixtures, 2);
            $itemIds = OpenBillItem::query()
                ->where('open_bill_id', $bill->id)
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->orderBy('id')
                ->pluck('id')
                ->all();
            $grand = app(OpenBillService::class)->quote($bill, (int) $fixtures['outlet']->id)->grandTotal;
            $groupId = (int) $bill->split_group_id;
            $base = [
                'shift_id' => (int) $fixtures['cashierShift']->id,
                'actor_id' => (string) $fixtures['cashier']->id,
                'bill_id' => (int) $bill->id,
                'expected_version' => (int) $bill->version,
            ];

            DB::beginTransaction();
            DB::table('open_bill_groups')->where('id', $groupId)->lockForUpdate()->first();

            $splitWorker = splitRaceStartWorker([
                ...$base,
                'mode' => 'split',
                'item_ids' => [(int) $itemIds[0]],
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $settleWorker = splitRaceStartWorker([
                ...$base,
                'mode' => 'settle',
                'expected_grand_total' => $grand,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workers = [$splitWorker, $settleWorker];

            splitRaceWaitForLockWaiters(2, $splitWorker, $settleWorker);
            DB::commit();

            $splitResult = splitRaceFinishWorker($splitWorker);
            $settleResult = splitRaceFinishWorker($settleWorker);
            $workers = [];

            $winner = collect([$splitResult, $settleResult])->where('status', 201)->values();
            $loser = collect([$splitResult, $settleResult])->where('status', 409)->first();

            expect($winner)->toHaveCount(1)
                ->and($loser)->not->toBeNull()
                ->and(collect([$splitResult, $settleResult])->where('status', 500))->toBeEmpty()
                ->and(OpenBillGroup::query()->where('dining_table_id', $fixtures['table']->id)->whereNull('closed_at')->count())
                ->toBeLessThanOrEqual(1);

            if ($splitResult['status'] === 201) {
                expect($settleResult['code'] ?? null)->toBe('version_conflict')
                    ->and(OpenBill::query()->findOrFail($bill->id)->status)->toBe(OpenBill::STATUS_OPEN)
                    ->and(OpenBill::query()->where('split_group_id', $groupId)->count())->toBe(2)
                    ->and(Order::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe(0)
                    ->and(StockMovement::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe(0)
                    ->and(OpenBillItemMaterial::query()->where('outlet_id', $fixtures['outlet']->id)->whereNotNull('released_at')->count())->toBe(0)
                    ->and(OpenBillGroup::query()->findOrFail($groupId)->closed_at)->toBeNull();
            } else {
                $saleOutMovements = StockMovement::query()
                    ->where('outlet_id', $fixtures['outlet']->id)
                    ->where('movement_type', 'SALE_OUT')
                    ->get();
                $balance = OutletIngredient::query()
                    ->where('outlet_id', $fixtures['outlet']->id)
                    ->where('raw_material_id', $fixtures['material']->id)
                    ->firstOrFail();

                // Per-order-item SALE_OUT rows preserve the historical cost
                // snapshot for selective refund restock (2 fired items x 10).
                expect($saleOutMovements)->toHaveCount(2)
                    ->and($saleOutMovements->every(
                        fn (StockMovement $movement): bool => (int) $movement->raw_material_id === (int) $fixtures['material']->id
                            && $movement->order_item_id !== null
                            && bccomp((string) $movement->qty_delta, '-10.0000', 4) === 0
                            && bccomp((string) $movement->quantity, '-10.0000', 4) === 0
                    ))->toBeTrue()
                    ->and($saleOutMovements->pluck('order_item_id')->unique()->count())->toBe(2)
                    ->and(bccomp((string) $balance->stock_qty, '80.0000', 4))->toBe(0)
                    ->and($settleResult['status'])->toBe(201)
                    ->and($splitResult['code'] ?? null)->toBe('open_bill_not_open')
                    ->and(OpenBill::query()->findOrFail($bill->id)->status)->toBe(OpenBill::STATUS_SETTLED)
                    ->and(OpenBill::query()->where('split_group_id', $groupId)->count())->toBe(1)
                    ->and(Order::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe(1)
                    ->and(OpenBillItemMaterial::query()->where('outlet_id', $fixtures['outlet']->id)->whereNull('released_at')->count())->toBe(0)
                    ->and(OpenBillGroup::query()->findOrFail($groupId)->closed_at)->not->toBeNull();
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

            splitRaceCleanup($fixtures);
        }
    });

    it('serializes last-child settle against a new open without deadlock or double occupancy', function () {
        $fixtures = splitRaceFixtures();
        $workers = [];

        try {
            $bill = splitRaceCreateBill($fixtures, 2);
            $items = OpenBillItem::query()
                ->where('open_bill_id', $bill->id)
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->orderBy('id')
                ->pluck('id')
                ->all();
            $split = app(OpenBillService::class)->split(
                CashierShift::query()->findOrFail($fixtures['cashierShift']->id),
                $bill->fresh(),
                [
                    'expected_version' => $bill->fresh()->version,
                    'item_ids' => [$items[0]],
                ],
                (string) Str::uuid(),
                User::query()->findOrFail($fixtures['cashier']->id),
            );
            $child = $split['child_bill'];
            $groupId = (int) $bill->split_group_id;
            $root = $bill->fresh();

            splitRaceSettleBill($fixtures, $root);

            $child = $child->fresh();
            $grand = app(OpenBillService::class)->quote($child, (int) $fixtures['outlet']->id)->grandTotal;

            // Both actions take the shift row lock first, so the shift is the
            // race barrier; release it and let PG serialize the two sessions.
            DB::beginTransaction();
            DB::table('cashier_shifts')->where('id', $fixtures['cashierShift']->id)->lockForUpdate()->first();

            $settleWorker = splitRaceStartWorker([
                'mode' => 'settle',
                'shift_id' => (int) $fixtures['cashierShift']->id,
                'actor_id' => (string) $fixtures['cashier']->id,
                'bill_id' => (int) $child->id,
                'expected_version' => (int) $child->version,
                'expected_grand_total' => $grand,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workers[] = $settleWorker;
            splitRaceWaitForLockWaiters(1, $settleWorker);

            $openWorker = splitRaceStartWorker([
                'mode' => 'open',
                'shift_id' => (int) $fixtures['cashierShift']->id,
                'actor_id' => (string) $fixtures['cashier']->id,
                'channel_id' => (int) $fixtures['channel']->id,
                'dining_table_id' => (int) $fixtures['table']->id,
            ]);
            $workers[] = $openWorker;
            splitRaceWaitForLockWaiters(2, $settleWorker, $openWorker);

            DB::commit();

            $settleResult = splitRaceFinishWorker($settleWorker);
            $openResult = splitRaceFinishWorker($openWorker);
            $workers = [];

            expect($settleResult['status'])->toBe(201)
                ->and(in_array($openResult['status'], [201, 409], true))->toBeTrue()
                ->and(collect([$settleResult, $openResult])->where('status', 500))->toBeEmpty()
                ->and(OpenBillGroup::query()->findOrFail($groupId)->closed_at)->not->toBeNull()
                ->and(OpenBill::query()->findOrFail($child->id)->status)->toBe(OpenBill::STATUS_SETTLED)
                ->and(Order::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe(2)
                ->and(OpenBillGroup::query()->where('dining_table_id', $fixtures['table']->id)->whereNull('closed_at')->count())
                ->toBe($openResult['status'] === 201 ? 1 : 0)
                ->and(OpenBill::query()->where('dining_table_id', $fixtures['table']->id)->where('status', OpenBill::STATUS_OPEN)->count())
                ->toBe($openResult['status'] === 201 ? 1 : 0);

            if ($openResult['status'] === 201) {
                $newBill = OpenBill::query()->findOrFail((int) $openResult['bill_id']);
                expect($newBill->split_group_id)->not->toBe($groupId)
                    ->and(OpenBillGroup::query()->findOrFail($newBill->split_group_id)->closed_at)->toBeNull()
                    ->and(OpenBillGroup::query()->where('dining_table_id', $fixtures['table']->id)->whereNull('closed_at')->count())->toBe(1);
            } else {
                expect($openResult['code'] ?? null)->toBe('table_occupied');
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

            splitRaceCleanup($fixtures);
        }
    });
    it('serializes two concurrent partial-qty splits of the same line without losing reservations', function () {
        $fixtures = splitRaceFixtures();
        $workers = [];

        try {
            $bill = splitRaceCreateBill($fixtures, 1, 3);
            $item = OpenBillItem::query()
                ->where('open_bill_id', $bill->id)
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->sole();
            $reservedBefore = (float) OpenBillItemMaterial::query()
                ->where('open_bill_item_id', $item->id)
                ->whereNull('released_at')
                ->sum('reserved_qty');
            $groupId = (int) $bill->split_group_id;
            $base = [
                'shift_id' => (int) $fixtures['cashierShift']->id,
                'actor_id' => (string) $fixtures['cashier']->id,
                'bill_id' => (int) $bill->id,
                'expected_version' => (int) $bill->version,
                'mode' => 'split',
                'items' => [['open_bill_item_id' => (int) $item->id, 'qty' => 1]],
            ];

            DB::beginTransaction();
            DB::table('open_bill_groups')->where('id', $groupId)->lockForUpdate()->first();

            $workerA = splitRaceStartWorker([
                ...$base,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workerB = splitRaceStartWorker([
                ...$base,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workers = [$workerA, $workerB];

            splitRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [splitRaceFinishWorker($workerA), splitRaceFinishWorker($workerB)];
            $workers = [];
            $statuses = array_map(static fn (array $r): int => (int) $r['status'], $results);
            sort($statuses);
            $rejected = collect($results)->firstWhere('status', 409);

            $activeReserved = (float) OpenBillItemMaterial::query()
                ->whereIn('open_bill_item_id', OpenBillItem::query()
                    ->whereIn('open_bill_id', OpenBill::query()->where('split_group_id', $groupId)->pluck('id'))
                    ->pluck('id'))
                ->whereNull('released_at')
                ->sum('reserved_qty');

            expect($statuses)->toBe([201, 409])
                ->and($rejected['code'] ?? null)->toBe('version_conflict')
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and(OpenBill::query()->where('split_group_id', $groupId)->count())->toBe(2)
                ->and(OpenBillItem::query()->findOrFail($item->id)->status)->toBe(OpenBillItem::STATUS_SPLIT)
                ->and(OpenBillItem::query()->where('open_bill_id', $bill->id)->where('status', OpenBillItem::STATUS_FIRED)->sum('quantity'))->toBe(2)
                ->and(OpenBillItem::query()->where('open_bill_id', $bill->id)->where('status', OpenBillItem::STATUS_SPLIT)->count())->toBe(1)
                ->and(OpenBillItem::query()->whereIn('open_bill_id', OpenBill::query()->where('split_group_id', $groupId)->pluck('id'))->where('status', OpenBillItem::STATUS_FIRED)->sum('quantity'))->toBe(3)
                ->and($activeReserved)->toBeFloat()->toEqualWithDelta($reservedBefore, 0.001)
                ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            splitRaceCleanup($fixtures);
        }
    });

    it('settles two equal-split shares concurrently with one SALE_OUT on the last commit', function () {
        $fixtures = splitRaceFixtures();
        $workers = [];

        try {
            $bill = splitRaceCreateBill($fixtures, 1, 1);
            $shift = CashierShift::query()->findOrFail($fixtures['cashierShift']->id);
            $actor = User::query()->findOrFail($fixtures['cashier']->id);
            app(OpenBillService::class)->equalSplit(
                $shift,
                $bill->fresh(),
                ['expected_version' => (int) $bill->fresh()->version, 'parts' => 2],
                (string) Str::uuid(),
                $actor,
            );

            $shares = OpenBill::query()
                ->where('equal_split_parent_bill_id', $bill->id)
                ->orderBy('equal_split_index')
                ->get();
            $groupId = (int) $bill->split_group_id;
            $payloads = [];

            foreach ($shares as $share) {
                $grand = app(OpenBillService::class)->quote($share, (int) $fixtures['outlet']->id)->grandTotal;
                $payloads[] = [
                    'mode' => 'settle',
                    'shift_id' => (int) $fixtures['cashierShift']->id,
                    'actor_id' => (string) $fixtures['cashier']->id,
                    'bill_id' => (int) $share->id,
                    'expected_version' => (int) $share->version,
                    'expected_grand_total' => $grand,
                    'idempotency_key' => (string) Str::uuid(),
                ];
            }

            DB::beginTransaction();
            DB::table('cashier_shifts')->where('id', $fixtures['cashierShift']->id)->lockForUpdate()->first();

            $workerA = splitRaceStartWorker($payloads[0]);
            $workerB = splitRaceStartWorker($payloads[1]);
            $workers = [$workerA, $workerB];

            splitRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [splitRaceFinishWorker($workerA), splitRaceFinishWorker($workerB)];
            $workers = [];

            $balance = OutletIngredient::query()
                ->where('outlet_id', $fixtures['outlet']->id)
                ->where('raw_material_id', $fixtures['material']->id)
                ->firstOrFail();
            $saleMovements = StockMovement::query()
                ->where('outlet_id', $fixtures['outlet']->id)
                ->where('movement_type', 'SALE_OUT')
                ->get();

            expect(collect($results)->pluck('status')->sort()->values()->all())->toBe([201, 201])
                ->and(OpenBill::query()->where('equal_split_parent_bill_id', $bill->id)->where('status', OpenBill::STATUS_SETTLED)->count())->toBe(2)
                ->and(Order::query()->where('outlet_id', $fixtures['outlet']->id)->count())->toBe(2)
                ->and($saleMovements)->toHaveCount(1)
                ->and(bccomp((string) $saleMovements[0]->qty_delta, '-10.0000', 4))->toBe(0)
                ->and(bccomp((string) $balance->stock_qty, '90.0000', 4))->toBe(0)
                ->and(OpenBillGroup::query()->findOrFail($groupId)->closed_at)->not->toBeNull()
                ->and(OpenBillItemMaterial::query()
                    ->whereIn('open_bill_item_id', OpenBillItem::query()->where('open_bill_id', $bill->id)->pluck('id'))
                    ->whereNull('released_at')->count())->toBe(0)
                ->and(OpenBillItemMaterial::query()
                    ->whereIn('open_bill_item_id', OpenBillItem::query()->where('open_bill_id', $bill->id)->pluck('id'))
                    ->where('release_reason', OpenBillItemMaterial::RELEASE_BILL_SETTLED)->count())->toBeGreaterThan(0);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            splitRaceCleanup($fixtures);
        }
    });

    it('serializes concurrent group moves under the table and group lock order', function () {
        $fixtures = splitRaceFixtures();
        $workers = [];

        try {
            $bill = splitRaceCreateBill($fixtures, 2, 1);
            $items = OpenBillItem::query()
                ->where('open_bill_id', $bill->id)
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->orderBy('id')
                ->pluck('id')
                ->all();
            $split = app(OpenBillService::class)->split(
                CashierShift::query()->findOrFail($fixtures['cashierShift']->id),
                $bill->fresh(),
                ['expected_version' => (int) $bill->fresh()->version, 'item_ids' => [$items[0]]],
                (string) Str::uuid(),
                User::query()->findOrFail($fixtures['cashier']->id),
            );
            $source = $split['source_bill']->fresh();
            $groupId = (int) $source->split_group_id;
            $group = OpenBillGroup::query()->findOrFail($groupId);
            $base = [
                'mode' => 'move_group',
                'bill_id' => (int) $source->id,
                'expected_group_version' => (int) $group->version,
                'expected_bill_version' => (int) $source->version,
                'target_dining_table_id' => (int) $fixtures['tableB']->id,
            ];

            DB::beginTransaction();
            DB::table('open_bill_groups')->where('id', $groupId)->lockForUpdate()->first();

            $workerA = splitRaceStartWorker([
                ...$base,
                'shift_id' => (int) $fixtures['cashierShift']->id,
                'actor_id' => (string) $fixtures['cashier']->id,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workerB = splitRaceStartWorker([
                ...$base,
                'shift_id' => (int) $fixtures['cashierShift2']->id,
                'actor_id' => (string) $fixtures['cashier2']->id,
                'idempotency_key' => (string) Str::uuid(),
            ]);
            $workers = [$workerA, $workerB];

            splitRaceWaitForLockWaiters(2, $workerA, $workerB);
            DB::commit();

            $results = [splitRaceFinishWorker($workerA), splitRaceFinishWorker($workerB)];
            $workers = [];
            $statuses = array_map(static fn (array $r): int => (int) $r['status'], $results);
            sort($statuses);
            $rejected = collect($results)->firstWhere('status', 409);

            expect($statuses)->toBe([200, 409])
                ->and($rejected['code'] ?? null)->toBe('version_conflict')
                ->and(collect($results)->where('status', 500))->toBeEmpty()
                ->and((int) OpenBillGroup::query()->findOrFail($groupId)->dining_table_id)->toBe((int) $fixtures['tableB']->id)
                ->and(OpenBill::query()->where('split_group_id', $groupId)->where('dining_table_id', $fixtures['tableB']->id)->count())->toBe(2)
                ->and(OpenBill::query()->where('split_group_id', $groupId)->where('status', OpenBill::STATUS_OPEN)->count())->toBe(2)
                ->and(OpenBillEvent::query()->where('event_type', OpenBillEvent::TABLE_MOVED)->count())->toBe(2);
        } finally {
            foreach ($workers as $worker) {
                if ($worker instanceof Process && $worker->isRunning()) {
                    $worker->stop(1);
                }
            }

            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            splitRaceCleanup($fixtures);
        }
    });
});
