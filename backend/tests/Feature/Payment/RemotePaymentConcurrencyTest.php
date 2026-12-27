<?php

use App\Enums\Role;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletProductVariant;
use App\Models\OutletSalesChannel;
use App\Models\OutletVariantChannelPrice;
use App\Models\PaymentChannelEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentLink;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RawMaterial;
use App\Models\SalesChannel;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\VariantRecipe;
use App\Services\Payment\PaymentLinkService;
use App\Services\Payment\RemotePaymentIntentService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Multi-process PostgreSQL concurrency tests for remote payment channels
 * (PRD-SR-PAY-003 v1.1). No RefreshDatabase: fixtures are committed and
 * cleaned up explicitly so separate PHP processes race over the same rows.
 */

beforeEach(function () {
    if (! Schema::hasTable('payment_links')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    config()->set('payments.channels.va_enabled', true);
    config()->set('payments.channels.ewallet_enabled', true);
    config()->set('payments.channels.card_3ds_enabled', true);
    config()->set('payments.providers.sandbox.default_webhook_profile', 'sandbox_default');
    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-webhook-secret',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function remoteRacePhpCommand(): array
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
function remoteRaceStartWorker(array $payload): Process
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
            ...remoteRacePhpCommand(),
            base_path('tests/Support/remote_payment_race_worker.php'),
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
function remoteRaceFinishWorker(Process $process): array
{
    $process->wait();
    $output = trim($process->getOutput());
    $lines = array_values(array_filter(
        preg_split('/\R/', $output) ?: [],
        static fn (string $line): bool => trim($line) !== '',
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

function remoteRaceProbe(): ConnectionInterface
{
    $name = 'pgsql_remote_probe';

    if (config("database.connections.{$name}") === null) {
        config(["database.connections.{$name}" => config('database.connections.'.config('database.default'))]);
    }

    return DB::connection($name);
}

function remoteRaceWaitForLockWaiters(int $count, Process ...$processes): void
{
    $deadline = microtime(true) + 10.0;

    while (microtime(true) < $deadline) {
        $waiters = (int) remoteRaceProbe()->scalar(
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
 * @param  array<string, mixed>  $fixtures
 * @param  list<array<string, mixed>>  $payloads
 * @return list<array<string, mixed>>
 */
function remoteRaceRunTogether(array $fixtures, string $lockTable, array $lockWhere, array $payloads): array
{
    $workers = [];

    try {
        DB::beginTransaction();
        $query = DB::table($lockTable);

        foreach ($lockWhere as $column => $value) {
            $query->where($column, $value);
        }

        $query->lockForUpdate()->first();

        foreach ($payloads as $payload) {
            $workers[] = remoteRaceStartWorker(['now' => $fixtures['now']->toIso8601String(), ...$payload]);
        }

        remoteRaceWaitForLockWaiters(count($workers), ...$workers);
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

    return array_map(remoteRaceFinishWorker(...), $workers);
}

/**
 * @return array<string, mixed>
 */
function remoteRaceFixtures(): array
{
    $now = now('Asia/Makassar')->setTime(12, 0);
    Carbon::setTestNow($now);

    $outlet = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->firstOrFail();
    $originalSetting = (array) DB::table('outlet_payment_settings')->where('outlet_id', $outlet->id)->first();

    DB::table('outlet_payment_settings')->where('outlet_id', $outlet->id)->update([
        'gateway_enabled' => true,
        'gateway_provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
        'version' => (int) ($originalSetting['version'] ?? 0) + 1,
        'updated_at' => $now,
    ]);

    $admin = User::factory()->create(['role' => Role::Admin->value, 'is_active' => true]);
    $channel = SalesChannel::factory()->create(['channel_type' => SalesChannel::TYPE_DIRECT]);
    $channelConfig = OutletSalesChannel::factory()->create([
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
        'stock_qty' => '1000.0000',
        'wac_unit_cost' => '2000.00',
        'inventory_value' => '2000000.0000',
        'needs_cost_baseline' => false,
    ]);
    VariantRecipe::factory()->create([
        'product_variant_id' => $variant->id,
        'raw_material_id' => $material->id,
        'unit_id' => $unit->id,
        'net_qty' => '10.0000',
    ]);

    return compact(
        'outlet',
        'originalSetting',
        'admin',
        'channel',
        'channelConfig',
        'product',
        'variant',
        'unit',
        'material',
        'now',
    );
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function remoteRaceCreateLink(array $fixtures): array
{
    $admin = User::query()->findOrFail($fixtures['admin']->id);

    return app(PaymentLinkService::class)->create(
        (int) $fixtures['outlet']->id,
        [
            'idempotency_key' => (string) Str::uuid(),
            'sales_channel_id' => (int) $fixtures['channel']->id,
            'expected_grand_total' => '25000.00',
            'items' => [['variant_id' => (int) $fixtures['variant']->id, 'quantity' => 1]],
            'allowed_channels' => ['va', 'ewallet', 'card_3ds'],
            'fulfillment_mode' => 'preorder',
            'suppress_kds' => true,
        ],
        $admin,
    );
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function remoteRaceCreatePendingIntent(array $fixtures): array
{
    $created = remoteRaceCreateLink($fixtures);
    $link = $created['link'];
    $outcome = app(RemotePaymentIntentService::class)->initiate(
        $link,
        'va',
        'bca',
        (string) Str::uuid(),
        null,
    );

    return ['link' => $link, 'intent' => $outcome['intent']];
}

/**
 * @param  array<string, mixed>  $fixtures
 */
function remoteRaceCleanup(array $fixtures): void
{
    DB::transaction(function () use ($fixtures): void {
        DB::statement('SET LOCAL session_replication_role = replica');

        $outletId = (int) $fixtures['outlet']->id;
        $linkIds = DB::table('payment_links')->where('outlet_id', $outletId)->pluck('id')->all();
        $orderIds = DB::table('orders')->where('outlet_id', $outletId)->where('is_remote_order', true)->pluck('id')->all();
        $intentIds = DB::table('payment_intents')->where('outlet_id', $outletId)->where('is_shift_bound', false)->pluck('id')->all();
        $itemIds = DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id')->all();

        DB::table('payment_channel_events')->whereIn('payment_link_id', $linkIds)->orWhereIn('order_id', $orderIds)->delete();
        DB::table('payment_event_dispatches')->whereIn('payment_intent_id', $intentIds)->delete();
        DB::table('payment_events')->whereIn('payment_intent_id', $intentIds)->delete();
        DB::table('payment_refunds')->whereIn('payment_intent_id', $intentIds)->delete();
        DB::table('order_payments')->whereIn('order_id', $orderIds)->delete();
        DB::table('order_item_modifiers')->whereIn('order_item_id', $itemIds)->delete();
        DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
        DB::table('payment_intents')->whereIn('id', $intentIds)->delete();
        DB::table('payment_links')->whereIn('id', $linkIds)->delete();
        DB::table('orders')->whereIn('id', $orderIds)->delete();
        DB::table('stock_movements')->where('raw_material_id', $fixtures['material']->id)->delete();
        DB::table('outlet_ingredients')->where('raw_material_id', $fixtures['material']->id)->delete();
        DB::table('variant_recipes')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('outlet_variant_channel_prices')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('outlet_product_variants')->where('product_variant_id', $fixtures['variant']->id)->delete();
        DB::table('product_variants')->where('id', $fixtures['variant']->id)->delete();
        DB::table('products')->where('id', $fixtures['product']->id)->delete();
        DB::table('raw_materials')->where('id', $fixtures['material']->id)->delete();
        DB::table('units')->where('id', $fixtures['unit']->id)->delete();
        DB::table('outlet_sales_channels')->where('id', $fixtures['channelConfig']->id)->delete();
        DB::table('sales_channels')->where('id', $fixtures['channel']->id)->delete();
        DB::table('outlet_order_sequences')->where('outlet_id', $outletId)->delete();
        DB::table('users')->where('id', $fixtures['admin']->id)->delete();
    });

    if ($fixtures['originalSetting'] !== []) {
        DB::table('outlet_payment_settings')->where('outlet_id', $fixtures['outlet']->id)->update($fixtures['originalSetting']);
    }

    DB::purge('pgsql_remote_probe');
}

describe('remote payment concurrency', function () {
    it('a) two concurrent captured webhooks settle one remote order and deduct stock once', function () {
        $fixtures = remoteRaceFixtures();

        try {
            $pending = remoteRaceCreatePendingIntent($fixtures);
            $intent = $pending['intent'];

            $results = remoteRaceRunTogether(
                $fixtures,
                'payment_intents',
                ['id' => $intent->id],
                [
                    [
                        'action' => 'remote_webhook_captured',
                        'event_id' => 'evt-remote-race-a1-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                    [
                        'action' => 'remote_webhook_captured',
                        'event_id' => 'evt-remote-race-a2-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                ],
            );

            expect(array_column($results, 'status'))->toBe([200, 200])
                ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_SETTLED)
                ->and(PaymentLink::query()->findOrFail($pending['link']->id)->status)->toBe(PaymentLink::STATUS_PAID)
                ->and(Order::query()->where('outlet_id', $fixtures['outlet']->id)->where('is_remote_order', true)->count())->toBe(1)
                ->and(OrderPayment::query()->where('payment_intent_id', $intent->id)->count())->toBe(1)
                ->and(StockMovement::query()->where('raw_material_id', $fixtures['material']->id)->where('movement_type', 'SALE_OUT')->count())->toBe(1);
        } finally {
            remoteRaceCleanup($fixtures);
        }
    });

    it('b) two concurrent remote channel initiations create exactly one pending intent', function () {
        $fixtures = remoteRaceFixtures();

        try {
            $created = remoteRaceCreateLink($fixtures);
            $link = $created['link'];

            $results = remoteRaceRunTogether(
                $fixtures,
                'payment_links',
                ['id' => $link->id],
                [
                    [
                        'action' => 'remote_initiate',
                        'link_id' => $link->id,
                        'channel' => 'va',
                        'provider' => 'bca',
                        'idempotency_key' => (string) Str::uuid(),
                    ],
                    [
                        'action' => 'remote_initiate',
                        'link_id' => $link->id,
                        'channel' => 'ewallet',
                        'provider' => 'gopay',
                        'idempotency_key' => (string) Str::uuid(),
                    ],
                ],
            );

            $statuses = array_column($results, 'status');
            sort($statuses);

            expect($statuses)->toBe([201, 409])
                ->and(PaymentIntent::query()->where('payment_link_id', $link->id)->count())->toBe(1)
                ->and(PaymentIntent::query()->where('payment_link_id', $link->id)->value('status'))->toBe(PaymentIntent::STATUS_PENDING)
                ->and(PaymentChannelEvent::query()->where('payment_link_id', $link->id)->where('event_type', 'channel_selected')->count())->toBe(1);
        } finally {
            remoteRaceCleanup($fixtures);
        }
    });

    it('c) webhook capture racing link cancel has a deterministic terminal outcome without deadlock', function () {
        $fixtures = remoteRaceFixtures();

        try {
            $pending = remoteRaceCreatePendingIntent($fixtures);
            $link = $pending['link'];
            $intent = $pending['intent'];

            $results = remoteRaceRunTogether(
                $fixtures,
                'payment_links',
                ['id' => $link->id],
                [
                    [
                        'action' => 'remote_webhook_captured',
                        'event_id' => 'evt-remote-race-c-'.Str::lower(Str::random(6)),
                        'merchant_order_id' => $intent->merchant_order_id,
                        'transaction_id' => $intent->external_payment_id,
                        'gross_amount' => '25000.00',
                    ],
                    [
                        'action' => 'remote_cancel_link',
                        'link_id' => $link->id,
                        'actor_id' => $fixtures['admin']->id,
                    ],
                ],
            );

            [$webhook, $cancel] = $results;
            $freshIntent = $intent->fresh();
            $freshLink = $link->fresh();
            $order = Order::query()->findOrFail($link->order_id);

            expect($webhook['status'])->toBe(200);

            if ((int) $cancel['status'] === 409) {
                expect($cancel['code'])->toBe('payment_link_already_paid')
                    ->and($freshLink->status)->toBe(PaymentLink::STATUS_PAID)
                    ->and($freshIntent->status)->toBe(PaymentIntent::STATUS_SETTLED)
                    ->and($order->status)->toBe(Order::STATUS_COMPLETED)
                    ->and(OrderPayment::query()->where('payment_intent_id', $intent->id)->count())->toBe(1);
            } else {
                expect($cancel['status'])->toBe(200)
                    ->and($freshLink->status)->toBe(PaymentLink::STATUS_CANCELLED)
                    ->and($order->status)->toBe(Order::STATUS_CANCELLED)
                    ->and($freshIntent->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
                    ->and(OrderPayment::query()->where('payment_intent_id', $intent->id)->count())->toBe(0)
                    ->and(StockMovement::query()->where('raw_material_id', $fixtures['material']->id)->count())->toBe(0);
            }
        } finally {
            remoteRaceCleanup($fixtures);
        }
    });

    it('d) delayed captured settlement racing link reissue ends captured_unsettled without double settlement', function () {
        $fixtures = remoteRaceFixtures();

        try {
            $pending = remoteRaceCreatePendingIntent($fixtures);
            $link = $pending['link'];
            $intent = $pending['intent'];
            $now = $fixtures['now']->copy()->addDays(2);

            DB::table('payment_intents')->where('id', $intent->id)->update([
                'status' => PaymentIntent::STATUS_CAPTURED,
                'captured_amount' => '25000.00',
                'captured_at' => $now,
                'version' => DB::raw('version + 1'),
                'updated_at' => $now,
            ]);

            Carbon::setTestNow($now);
            $expiredLink = app(PaymentLinkService::class)->lazyExpire($link->fresh());
            expect($expiredLink->status)->toBe(PaymentLink::STATUS_EXPIRED);

            $superseding = PaymentLink::query()->create([
                'outlet_id' => $link->outlet_id,
                'order_id' => $link->order_id,
                'token_hash' => hash('sha256', Str::random(64)),
                'status' => PaymentLink::STATUS_ACTIVE,
                'amount' => $link->amount,
                'allowed_channels' => $link->allowed_channels,
                'fulfillment_mode' => $link->fulfillment_mode,
                'expires_at' => $now->copy()->addHour(),
                'created_by' => $fixtures['admin']->id,
            ]);
            $fixtures['now'] = $now;

            $results = remoteRaceRunTogether(
                $fixtures,
                'payment_links',
                ['id' => $link->id],
                [
                    [
                        'action' => 'remote_settle_captured',
                        'intent_id' => $intent->id,
                    ],
                    [
                        'action' => 'remote_reissue_link',
                        'link_id' => $link->id,
                        'actor_id' => $fixtures['admin']->id,
                    ],
                ],
            );

            [$settlement, $reissue] = $results;
            $freshIntent = $intent->fresh();
            $freshOrder = Order::query()->findOrFail($link->order_id);

            expect($settlement['status'])->toBe(200)
                ->and($settlement['outcome'])->toBe('captured_unsettled')
                ->and($reissue['status'])->toBe(409)
                ->and($reissue['code'])->toBe('payment_link_has_captured_intent')
                ->and($freshIntent->status)->toBe(PaymentIntent::STATUS_CAPTURED_UNSETTLED)
                ->and($freshOrder->status)->toBe(Order::STATUS_AWAITING_REMOTE_PAYMENT)
                ->and($superseding->fresh()->status)->toBe(PaymentLink::STATUS_ACTIVE)
                ->and(OrderPayment::query()->where('order_id', $link->order_id)->count())->toBe(0)
                ->and(StockMovement::query()->where('raw_material_id', $fixtures['material']->id)->where('movement_type', 'SALE_OUT')->count())->toBe(0)
                ->and(PaymentChannelEvent::query()
                    ->where('payment_intent_id', $intent->id)
                    ->where('event_type', 'late_settlement_captured')
                    ->count())->toBe(1);
        } finally {
            remoteRaceCleanup($fixtures);
        }
    });

    it('e) pending_review racing link cancel, reissue and expire sweep stays intact and active', function () {
        $fixtures = remoteRaceFixtures();

        try {
            $pending = remoteRaceCreatePendingIntent($fixtures);
            $link = $pending['link'];
            $intent = $pending['intent'];
            $now = $fixtures['now']->copy()->addDays(2);

            DB::table('payment_intents')->where('id', $intent->id)->update([
                'status' => PaymentIntent::STATUS_PENDING_REVIEW,
                'fraud_status' => 'challenge',
                'version' => DB::raw('version + 1'),
                'updated_at' => $fixtures['now'],
            ]);
            $fixtures['now'] = $now;

            $results = remoteRaceRunTogether(
                $fixtures,
                'payment_links',
                ['id' => $link->id],
                [
                    [
                        'action' => 'remote_cancel_link',
                        'link_id' => $link->id,
                        'actor_id' => $fixtures['admin']->id,
                    ],
                    [
                        'action' => 'remote_reissue_link',
                        'link_id' => $link->id,
                        'actor_id' => $fixtures['admin']->id,
                    ],
                    [
                        'action' => 'remote_expire_links',
                    ],
                ],
            );

            [$cancel, $reissue, $sweep] = $results;

            expect($cancel['status'])->toBe(409)
                ->and($cancel['code'])->toBe('payment_link_has_pending_review_intent')
                ->and($reissue['status'])->toBe(409)
                ->and($reissue['code'])->toBe('payment_link_has_pending_review_intent')
                ->and($sweep['status'])->toBe(200)
                ->and($sweep['expired'])->toBe(0)
                ->and($link->fresh()->status)->toBe(PaymentLink::STATUS_ACTIVE)
                ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_PENDING_REVIEW);
        } finally {
            remoteRaceCleanup($fixtures);
        }
    });
});
