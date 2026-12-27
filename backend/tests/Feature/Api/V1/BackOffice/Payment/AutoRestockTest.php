<?php

use App\Contracts\Payments\GatewayClientInterface;
use App\DTOs\Payment\ChargeResult;
use App\DTOs\Payment\CreateChargeRequest;
use App\DTOs\Payment\GatewayStatusResult;
use App\DTOs\Payment\RefundRequest;
use App\DTOs\Payment\RefundResult;
use App\DTOs\Payment\WebhookVerificationResult;
use App\DTOs\StockMovementData;
use App\Exceptions\ReversalNotAllowedException;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OutletIngredient;
use App\Models\OutletPaymentSetting;
use App\Models\PaymentIntent;
use App\Models\PaymentRefund;
use App\Models\RefundRestockEvent;
use App\Models\RefundRestockItem;
use App\Models\StockMovement;
use App\Services\InventoryService;
use App\Services\Report\BomVarianceReportService;
use App\Services\Report\ReportDateRangeResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class);

function restockFakeGateway(): object
{
    return new class implements GatewayClientInterface
    {
        public string $refundStatus = RefundResult::STATUS_SUCCEEDED;

        public string $fetchStatus = RefundResult::STATUS_SUCCEEDED;

        public int $refundCalls = 0;

        public function supportsIdempotentRefundRetry(string $credentialProfileKey): bool
        {
            return false;
        }

        public function supportsPartialRefundApi(string $credentialProfileKey, ?string $acquirer = null): bool
        {
            return true;
        }

        public function createQrisCharge(CreateChargeRequest $request): ChargeResult
        {
            return new ChargeResult('SBX-FAKE', 'QR', null, null);
        }

        public function fetchStatus(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
        {
            return new GatewayStatusResult(GatewayStatusResult::STATUS_PENDING);
        }

        public function cancelCharge(string $merchantOrderId, string $credentialProfileKey): GatewayStatusResult
        {
            return new GatewayStatusResult(GatewayStatusResult::STATUS_CANCELLED);
        }

        public function refund(RefundRequest $request): RefundResult
        {
            $this->refundCalls++;

            return new RefundResult($this->refundStatus, 'FAKE-RF-'.Str::upper(Str::random(6)));
        }

        public function fetchRefundStatus(
            string $merchantOrderId,
            string $refundKey,
            ?string $providerRefundId,
            string $credentialProfileKey,
        ): RefundResult {
            return new RefundResult($this->fetchStatus, $providerRefundId ?? 'FAKE-RF-STATUS');
        }

        public function verifyAndParseWebhook(Request $request, string $credentialProfileKey): WebhookVerificationResult
        {
            throw new RuntimeException('not used');
        }
    };
}

beforeEach(function () {
    $this->setUpOrderApiWorld();
    $this->cashier->update(['pin_code' => Hash::make('123456')]);
    $this->manager->update(['pin_code' => Hash::make('123456')]);
    $this->admin->update(['pin_code' => Hash::make('123456')]);

    config()->set('payments.providers.sandbox.default_webhook_profile', 'sandbox_default');
    config()->set('payments.profiles.sandbox_default', [
        'provider' => 'sandbox',
        'server_key' => 'sandbox-server-key',
        'client_key' => 'sandbox-client-key',
        'webhook_secret' => 'sandbox-webhook-secret',
    ]);

    OutletPaymentSetting::query()->where('outlet_id', $this->outlet->id)->firstOrFail()->update([
        'gateway_enabled' => true,
        'gateway_provider' => 'sandbox',
        'credential_profile_key' => 'sandbox_default',
        'qris_mode' => OutletPaymentSetting::QRIS_MODE_DYNAMIC_GATEWAY,
        'qris_expiry_seconds' => 300,
        'max_split_payments' => 5,
    ]);

    $this->product->update(['allow_restock_on_refund' => true]);
    Sanctum::actingAs($this->cashier);
    $this->ordersUrl = '/api/v1/pos/orders';
});

function restockCreateCashOrder($test, array $payload): array
{
    $response = $test->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson($test->ordersUrl, $payload)
        ->assertCreated();

    $order = Order::query()->with(['items', 'payments'])->findOrFail($response->json('data.id'));

    return [$order, $order->items->first(), $order->payments->first()];
}

function restockRefundFixture(Order $order, OrderPayment $payment, string $status, string $actorId): PaymentRefund
{
    $isSucceeded = $status === PaymentRefund::STATUS_SUCCEEDED;
    $isManual = $status === PaymentRefund::STATUS_SUCCEEDED;

    return PaymentRefund::query()->create([
        'uuid' => (string) Str::uuid(),
        'outlet_id' => $order->outlet_id,
        'payment_intent_id' => null,
        'order_payment_id' => $payment->id,
        'order_id' => $order->id,
        'provider' => 'manual',
        'refund_type' => 'partial',
        'amount' => '1000.00',
        'reason' => 'Fixture refund '.$status,
        'status' => $status,
        'resolution_mode' => $isManual ? 'manual' : null,
        'refund_key' => 'RF-TEST-'.Str::upper(Str::random(12)),
        'idempotency_key' => (string) Str::uuid(),
        'request_fingerprint' => hash('sha256', 'fixture-'.$status.'-'.Str::random(6)),
        'requested_by_user_id' => $actorId,
        'manual_reference' => $isSucceeded ? 'MAN-FIX-'.Str::upper(Str::random(6)) : null,
        'manual_settled_at' => $isSucceeded ? now() : null,
        'manual_settled_by_user_id' => $isSucceeded ? $actorId : null,
        'succeeded_at' => $isSucceeded ? now() : null,
        'last_synced_at' => $isSucceeded ? now() : null,
    ]);
}

function restockChangeWac($material, $admin): void
{
    app(InventoryService::class)->processStockMovement(
        new StockMovementData(
            rawMaterialId: (int) $material->id,
            movementType: 'PURCHASE_IN',
            quantity: null,
            reason: 'Restock test price change',
            referenceId: 'purchase:test-restock',
            inputQty: '100',
            costInputMode: 'total',
            grossTotalCost: '900000.00',
            anomalyAcknowledged: true,
        ),
        $admin,
    );
}

function restockRefundPayload(Order $order, int $paymentId, int $orderItemId, array $extra = []): array
{
    return array_merge([
        'refund_type' => 'full',
        'amount' => (string) $order->grand_total,
        'reason' => 'Produk dikembalikan utuh',
        'allocations' => [
            ['payment_id' => $paymentId, 'amount' => (string) $order->grand_total],
        ],
        'items' => [
            ['order_item_id' => $orderItemId, 'quantity' => 1, 'amount' => (string) $order->grand_total],
        ],
    ], $extra);
}

describe('selective auto restock on refund', function () {
    it('restocks a sync cash refund using historical SALE_OUT cost with zero closing drift', function () {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());

        expect((string) OutletIngredient::query()->where('raw_material_id', $this->material->id)->value('stock_qty'))->toBe('90.0000');
        restockChangeWac($this->material, $this->admin);

        $afterPurchase = OutletIngredient::query()->where('raw_material_id', $this->material->id)->firstOrFail();
        $wacAfterPurchase = (string) $afterPurchase->wac_unit_cost;
        expect($wacAfterPurchase)->not->toBe('2000.0000');

        Sanctum::actingAs($this->manager);

        $response = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", restockRefundPayload($order, (int) $payment->id, (int) $item->id, [
                'restock_items' => [
                    ['order_item_id' => $item->id, 'quantity' => 1],
                ],
            ]))->assertCreated();

        expect($response->json('data.provider'))->toBe('manual')
            ->and($response->json('data.status'))->toBe('succeeded');

        $restockItem = RefundRestockItem::query()->where('order_item_id', $item->id)->sole();
        expect($restockItem->status)->toBe('posted')
            ->and((string) $restockItem->restock_qty)->toBe('1.0000');

        $movement = StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->sole();
        expect((string) $movement->qty_delta)->toBe('10.0000')
            ->and((string) $movement->value_delta)->toBe('20000.0000')
            ->and((string) $movement->cost_source)->toBe('refund_restock')
            ->and((int) $movement->order_item_id)->toBe((int) $item->id)
            ->and((string) $movement->reference_id)->toBe('refund_restock:'.$restockItem->id);

        $balance = OutletIngredient::query()->where('raw_material_id', $this->material->id)->firstOrFail();
        // Stock is back to 200 (100 sold from 200 after purchase, then +10);
        // exact original cost was restored without rounding drift.
        expect((string) $balance->stock_qty)->toBe('200.0000')
            ->and((string) $movement->value_delta)->toBe('20000.0000');

        // generic reversal is blocked
        expect(fn () => app(InventoryService::class)->reverseStockMovement(
            (int) $movement->id,
            $this->admin,
            'Mencoba reversal generik',
            (string) Str::uuid(),
        ))->toThrow(ReversalNotAllowedException::class);
    });

    it('rejects restock when product flag is off, actor is cashier, or order is offline deferred', function () {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());

        $this->product->update(['allow_restock_on_refund' => false]);
        Sanctum::actingAs($this->manager);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", restockRefundPayload($order, (int) $payment->id, (int) $item->id, [
                'restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            ]))->assertStatus(422)->assertJsonPath('code', 'product_not_restockable');

        expect(PaymentRefund::query()->where('order_id', $order->id)->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(0);

        $this->product->update(['allow_restock_on_refund' => true]);

        Sanctum::actingAs($this->cashier);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", restockRefundPayload($order, (int) $payment->id, (int) $item->id, [
                'restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            ]))->assertStatus(403);

        Sanctum::actingAs($this->admin);

        DB::transaction(function () use ($order): void {
            DB::statement('SET LOCAL session_replication_role = replica');
            DB::table('orders')->where('id', $order->id)->update(['inventory_deduction_status' => 'deferred']);
        });

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", restockRefundPayload($order, (int) $payment->id, (int) $item->id, [
                'restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            ]))->assertStatus(409)->assertJsonPath('code', 'restock_blocked_offline_deferred');
    });

    it('keeps async QRIS restock pending until refund success, cancels on failure and is idempotent on replay', function () {
        // partial cash leg + QRIS settled order
        $create = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($this->ordersUrl, $this->checkoutPayload([
                'payments' => [['payment_method' => 'cash', 'amount' => '15000.00', 'cash_received' => '15000.00']],
            ]))->assertCreated();
        $order = Order::query()->with('items')->findOrFail($create->json('data.id'));

        $qris = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order->id}/payments", [
                'payment_method' => 'qris_dynamic',
                'amount' => '10000.00',
            ])->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $qris->json('data.active_payment_intent.uuid'))->firstOrFail();

        $raw = json_encode([
            'event_id' => 'evt-'.Str::lower(Str::random(10)),
            'event_type' => 'payment.captured',
            'order_id' => $intent->merchant_order_id,
            'transaction_id' => $intent->external_payment_id,
            'gross_amount' => '10000.00',
            'status' => 'settlement',
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payments/sandbox/sandbox_default', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $raw, 'sandbox-webhook-secret'),
        ], $raw)->assertOk();

        $order->refresh()->load(['items', 'payments']);
        $qrisLeg = $order->payments->firstWhere('payment_method', 'qris');
        $cashLeg = $order->payments->firstWhere('payment_method', 'cash');
        $item = $order->items->first();

        $fake = restockFakeGateway();
        $this->app->instance(GatewayClientInterface::class, $fake);

        // 1) Bank transfer/EDC manual leg is sync; QRIS leg uses fake gateway returning processing.
        $fake->refundStatus = RefundResult::STATUS_PROCESSING;
        Sanctum::actingAs($this->admin);

        $uuid = Str::uuid();
        $payload = [
            'refund_type' => 'partial',
            'amount' => '22000.00',
            'reason' => 'Sebagian barang kembali',
            'allocations' => [
                ['payment_id' => $qrisLeg->id, 'amount' => '10000.00'],
                ['payment_id' => $cashLeg->id, 'amount' => '12000.00'],
            ],
            'items' => [
                ['order_item_id' => $item->id, 'quantity' => 1, 'amount' => '22000.00'],
            ],
            'restock_items' => [
                ['order_item_id' => $item->id, 'quantity' => 1],
            ],
        ];

        $response = $this->withHeader('Idempotency-Key', (string) $uuid)
            ->postJson("/api/v1/backoffice/payments/intents/{$intent->uuid}/refunds", $payload)
            ->assertCreated();

        $refundStatuses = collect($response->json('refunds'))->pluck('status', 'provider')->all();
        expect($refundStatuses['manual'] ?? null)->toBe('succeeded')
            ->and($refundStatuses['sandbox'] ?? null)->toBe('processing');

        // Mixed request attaches restock to the gateway refund -> still pending, stock unchanged.
        $restockItem = RefundRestockItem::query()->where('order_item_id', $item->id)->sole();
        expect($restockItem->status)->toBe('pending_gateway')
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(0);

        // Replay same key returns same rows, no duplicate refund or restock.
        $this->withHeader('Idempotency-Key', (string) $uuid)
            ->postJson("/api/v1/backoffice/payments/intents/{$intent->uuid}/refunds", $payload)
            ->assertCreated()
            ->assertHeader('Idempotent-Replay', 'true');
        expect(PaymentRefund::query()->where('order_id', $order->id)->count())->toBe(2)
            ->and(RefundRestockItem::query()->count())->toBe(1);

        // 2) Gateway sync resolves processing -> succeeded and posts restock once.
        $fake->fetchStatus = RefundResult::STATUS_SUCCEEDED;
        $this->artisan('payment:refunds:sync')->assertExitCode(0);

        expect($restockItem->fresh()->status)->toBe('posted')
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(1);

        // Replay sync command does not double-post.
        $this->artisan('payment:refunds:sync')->assertExitCode(0);
        expect(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(1);

        // 3) New failed QRIS refund on a fresh order cancels the pending restock intent.
        Sanctum::actingAs($this->cashier);
        $create2 = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($this->ordersUrl, $this->checkoutPayload([
                'payments' => [['payment_method' => 'cash', 'amount' => '15000.00', 'cash_received' => '15000.00']],
            ]))->assertCreated();
        $order2 = Order::query()->with('items')->findOrFail($create2->json('data.id'));
        $qris2 = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order2->id}/payments", [
                'payment_method' => 'qris_dynamic',
                'amount' => '10000.00',
            ])->assertCreated();
        $intent2 = PaymentIntent::query()->where('uuid', $qris2->json('data.active_payment_intent.uuid'))->firstOrFail();
        $raw2 = json_encode([
            'event_id' => 'evt-'.Str::lower(Str::random(10)),
            'event_type' => 'payment.captured',
            'order_id' => $intent2->merchant_order_id,
            'transaction_id' => $intent2->external_payment_id,
            'gross_amount' => '10000.00',
            'status' => 'settlement',
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payments/sandbox/sandbox_default', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $raw2, 'sandbox-webhook-secret'),
        ], $raw2)->assertOk();
        $order2->refresh()->load(['items', 'payments']);
        $qrisLeg2 = $order2->payments->firstWhere('payment_method', 'qris');
        $item2 = $order2->items->first();

        $fake->refundStatus = RefundResult::STATUS_FAILED;
        Sanctum::actingAs($this->admin);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/payments/intents/{$intent2->uuid}/refunds", [
                'refund_type' => 'partial',
                'amount' => '10000.00',
                'reason' => 'Refund QRIS gagal',
                'allocations' => [['payment_id' => $qrisLeg2->id, 'amount' => '10000.00']],
                'items' => [['order_item_id' => $item2->id, 'quantity' => 1, 'amount' => '10000.00']],
                'restock_items' => [['order_item_id' => $item2->id, 'quantity' => 1]],
            ])->assertCreated();

        expect(RefundRestockItem::query()->where('order_id', $order2->id)->sole()->status)->toBe('cancelled');
    });

    it('defers async QRIS restock when WAC baseline is blocked, keeps refund succeeded, and retries after baseline fix', function () {
        $create = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($this->ordersUrl, $this->checkoutPayload([
                'payments' => [['payment_method' => 'cash', 'amount' => '15000.00', 'cash_received' => '15000.00']],
            ]))->assertCreated();
        $order = Order::query()->with('items')->findOrFail($create->json('data.id'));

        $qris = $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->ordersUrl}/{$order->id}/payments", [
                'payment_method' => 'qris_dynamic',
                'amount' => '10000.00',
            ])->assertCreated();
        $intent = PaymentIntent::query()->where('uuid', $qris->json('data.active_payment_intent.uuid'))->firstOrFail();

        $raw = json_encode([
            'event_id' => 'evt-'.Str::lower(Str::random(10)),
            'event_type' => 'payment.captured',
            'order_id' => $intent->merchant_order_id,
            'transaction_id' => $intent->external_payment_id,
            'gross_amount' => '10000.00',
            'status' => 'settlement',
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/webhooks/payments/sandbox/sandbox_default', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SANDBOX_SIGNATURE' => hash_hmac('sha256', $raw, 'sandbox-webhook-secret'),
        ], $raw)->assertOk();

        $order->refresh()->load(['items', 'payments']);
        $qrisLeg = $order->payments->firstWhere('payment_method', 'qris');
        $item = $order->items->first();

        $fake = restockFakeGateway();
        $fake->refundStatus = RefundResult::STATUS_PROCESSING;
        $fake->fetchStatus = RefundResult::STATUS_SUCCEEDED;
        $this->app->instance(GatewayClientInterface::class, $fake);

        // Baseline blocked on the target balance (stock > 0, needs_cost_baseline = true).
        DB::table('outlet_ingredients')->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->update(['needs_cost_baseline' => true]);

        Sanctum::actingAs($this->admin);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/payments/intents/{$intent->uuid}/refunds", [
                'refund_type' => 'partial',
                'amount' => '10000.00',
                'reason' => 'Refund QRIS dengan restock tertunda',
                'allocations' => [['payment_id' => $qrisLeg->id, 'amount' => '10000.00']],
                'items' => [['order_item_id' => $item->id, 'quantity' => 1, 'amount' => '10000.00']],
                'restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            ])->assertCreated();

        $this->artisan('payment:refunds:sync')->assertExitCode(0);

        $refund = PaymentRefund::query()->where('order_payment_id', $qrisLeg->id)->firstOrFail();
        $restockItem = RefundRestockItem::query()->where('order_item_id', $item->id)->sole();

        expect($refund->status)->toBe('succeeded')
            ->and($restockItem->status)->toBe('deferred')
            ->and($restockItem->deferred_reason)->toBe('baseline_blocked')
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(0);

        // Fix baseline and retry from BO.
        DB::table('outlet_ingredients')->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->update(['needs_cost_baseline' => false]);

        $this->postJson("/api/v1/backoffice/inventory/refund-restocks/{$restockItem->id}/retry")
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');

        expect(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(1);

        // idempotent retry after posted does not double-post
        $this->postJson("/api/v1/backoffice/inventory/refund-restocks/{$restockItem->id}/retry")
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');
        expect(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(1);
    });

    it('rejects sync restock atomically when baseline is blocked, keeps BOM variance neutral, supports soft-deleted materials and enforces triggers', function () {
        // Sync baseline rollback
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());

        DB::table('outlet_ingredients')->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->update(['needs_cost_baseline' => true]);

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", restockRefundPayload($order, (int) $payment->id, (int) $item->id, [
                'restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            ]))->assertStatus(409)->assertJsonPath('code', 'inventory_target_needs_cost_baseline');

        expect(PaymentRefund::query()->where('order_id', $order->id)->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(0);

        // Fix baseline, soft-delete material, and attach restock to an item-level refund item
        DB::table('outlet_ingredients')->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->update(['needs_cost_baseline' => false]);
        DB::table('raw_materials')->where('id', $this->material->id)->update(['deleted_at' => now()]);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", restockRefundPayload($order, (int) $payment->id, (int) $item->id, [
                'restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            ]))->assertCreated();

        expect(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(1);

        // Restore the material for the current-recipe BOM report (restock itself
        // already succeeded while it was soft-deleted above).
        DB::table('raw_materials')->where('id', $this->material->id)->update(['deleted_at' => null]);

        // BOM variance neutral: sale usage remains theoretical 10, unexplained 0
        $outlet = $this->outlet->fresh();
        $range = app(ReportDateRangeResolver::class)->resolve([
            'date_from' => now($outlet->timezone)->subDay()->format('Y-m-d'),
            'date_to' => now($outlet->timezone)->addDay()->format('Y-m-d'),
        ], $outlet);
        $variance = app(BomVarianceReportService::class)->variance($range, $outlet, [], true);
        $row = collect($variance['data'])->firstWhere('raw_material_id', $this->material->id);
        expect((string) $row['sale_usage_qty'])->toBe('10.0000')
            ->and((string) $row['actual_usage_qty'])->toBe('10.0000')
            ->and((string) $row['theoretical_qty'])->toBe('10.0000')
            ->and((string) $row['unexplained_variance_qty'])->toBe('0.0000');

        // Append-only event trigger and posted item trigger
        $restockItem = RefundRestockItem::query()->sole();
        $event = RefundRestockEvent::query()->orderBy('id')->firstOrFail();

        expect(fn () => DB::transaction(fn () => DB::table('refund_restock_events')->where('id', $event->id)->update(['event_type' => 'posted'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('refund_restock_events')->where('id', $event->id)->delete()))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('refund_restock_items')->where('id', $restockItem->id)->update(['status' => 'deferred'])))
            ->toThrow(QueryException::class);
        expect(fn () => DB::transaction(fn () => DB::table('refund_restock_items')->where('id', $restockItem->id)->delete()))
            ->toThrow(QueryException::class);

        // dismiss requires note and only works on non-terminal queue rows
        $secondRefund = PaymentRefund::query()->create([
            'uuid' => (string) Str::uuid(),
            'outlet_id' => $outlet->id,
            'payment_intent_id' => null,
            'order_payment_id' => $payment->id,
            'order_id' => $order->id,
            'provider' => 'manual',
            'refund_type' => 'full',
            'amount' => '1.00',
            'reason' => 'Second restock fixture',
            'status' => 'failed',
            'resolution_mode' => null,
            'refund_key' => 'RF-TEST-'.Str::upper(Str::random(12)),
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', 'fixture'),
            'requested_by_user_id' => $this->manager->id,
        ]);

        $deferred = RefundRestockItem::query()->create([
            'outlet_id' => $outlet->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'refund_id' => $secondRefund->id,
            'restock_qty' => '1.0000',
            'status' => 'deferred',
            'deferred_reason' => 'baseline_blocked',
            'material_snapshots' => [],
            'requested_by' => $this->manager->id,
        ]);

        $this->postJson("/api/v1/backoffice/inventory/refund-restocks/{$deferred->id}/dismiss", [
            'resolution_note' => '',
        ])->assertStatus(422);

        $this->postJson("/api/v1/backoffice/inventory/refund-restocks/{$deferred->id}/dismiss", [
            'resolution_note' => 'Barang sudah rusak, tidak dikembalikan ke stok',
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('blocks void after a refund with posted restock and keeps stock unchanged', function () {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", restockRefundPayload(
                $order,
                (int) $payment->id,
                (int) $item->id,
                ['restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]]],
            ))->assertCreated();

        expect((string) OutletIngredient::query()
            ->where('outlet_id', $this->outlet->id)
            ->where('raw_material_id', $this->material->id)
            ->value('stock_qty'))->toBe('100.0000');

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 0,
                'reason' => 'Coba void setelah restock',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'order_has_refund_restock');

        expect(Order::query()->findOrFail($order->id)->status)->toBe(Order::STATUS_COMPLETED)
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(1)
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('100.0000');
    });

    it('blocks void while a non-cancelled restock row is pending or deferred', function (string $status) {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());
        $refund = restockRefundFixture($order, $payment, PaymentRefund::STATUS_FAILED, $this->manager->id);

        RefundRestockItem::query()->create([
            'outlet_id' => $this->outlet->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'refund_id' => $refund->id,
            'restock_qty' => '1.0000',
            'status' => $status,
            'deferred_reason' => $status === RefundRestockItem::STATUS_DEFERRED ? 'baseline_blocked' : null,
            'material_snapshots' => [],
            'requested_by' => $this->manager->id,
        ]);

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 0,
                'reason' => 'Coba void saat restock aktif',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'order_has_refund_restock');

        expect(Order::query()->findOrFail($order->id)->status)->toBe(Order::STATUS_COMPLETED)
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(0)
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('90.0000');
    })->with([RefundRestockItem::STATUS_PENDING_GATEWAY, RefundRestockItem::STATUS_DEFERRED]);

    it('blocks void after an active or succeeded refund even without restock', function (string $status) {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());
        restockRefundFixture($order, $payment, $status, $this->manager->id);

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 0,
                'reason' => 'Coba void saat refund aktif',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'order_has_active_or_succeeded_refund');

        expect(Order::query()->findOrFail($order->id)->status)->toBe(Order::STATUS_COMPLETED)
            ->and(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(0)
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('90.0000');
    })->with([PaymentRefund::STATUS_PROCESSING, PaymentRefund::STATUS_SUCCEEDED]);

    it('still allows void after a failed refund and cancelled restock', function () {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());
        $refund = restockRefundFixture($order, $payment, PaymentRefund::STATUS_FAILED, $this->manager->id);

        RefundRestockItem::query()->create([
            'outlet_id' => $this->outlet->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'refund_id' => $refund->id,
            'restock_qty' => '1.0000',
            'status' => RefundRestockItem::STATUS_CANCELLED,
            'deferred_reason' => null,
            'material_snapshots' => [],
            'requested_by' => $this->manager->id,
            'resolved_by' => $this->manager->id,
            'resolved_at' => now(),
            'resolution_note' => 'Refund gagal',
        ]);

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("{$this->backOfficeOrdersUrl}/{$order->id}/void", [
                'expected_version' => 0,
                'reason' => 'Void setelah refund gagal',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'voided');

        expect(StockMovement::query()->where('movement_type', 'SALE_REVERSAL')->count())->toBe(1)
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('100.0000');
    });

    it('rejects a full refund label whose amount is partial before creating refund or restock', function () {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", [
                'refund_type' => 'full',
                'amount' => '1.00',
                'reason' => 'Klaim full nominal parsial',
                'allocations' => [['payment_id' => $payment->id, 'amount' => '1.00']],
                'restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'full_refund_amount_mismatch');

        expect(PaymentRefund::query()->where('order_id', $order->id)->count())->toBe(0)
            ->and(RefundRestockItem::query()->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(0)
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('90.0000');
    });

    it('rejects a partial refund restock request without explicit refund items', function () {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());

        Sanctum::actingAs($this->manager);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", [
                'refund_type' => 'partial',
                'amount' => '10000.00',
                'reason' => 'Refund parsial tanpa item',
                'allocations' => [['payment_id' => $payment->id, 'amount' => '10000.00']],
                'restock_items' => [['order_item_id' => $item->id, 'quantity' => 1]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'restock_requires_refund_items_for_partial_refund');

        expect(PaymentRefund::query()->where('order_id', $order->id)->count())->toBe(0)
            ->and(RefundRestockItem::query()->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->count())->toBe(0)
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('90.0000');
    });

    it('keeps partial refund with explicit items working and rejects restock above refunded quantity', function () {
        [$order, $item, $payment] = restockCreateCashOrder($this, $this->checkoutPayload());

        Sanctum::actingAs($this->manager);
        $payload = [
            'refund_type' => 'partial',
            'amount' => '10000.00',
            'reason' => 'Refund parsial item',
            'allocations' => [['payment_id' => $payment->id, 'amount' => '10000.00']],
            'items' => [['order_item_id' => $item->id, 'quantity' => 1, 'amount' => '10000.00']],
            'restock_items' => [['order_item_id' => $item->id, 'quantity' => 2]],
        ];

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", $payload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'restock_exceeds_refunded');

        expect(PaymentRefund::query()->where('order_id', $order->id)->count())->toBe(0)
            ->and(RefundRestockItem::query()->count())->toBe(0);

        $payload['restock_items'][0]['quantity'] = 1;

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/backoffice/orders/{$order->id}/refunds", $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.refund_type', 'partial');

        expect(RefundRestockItem::query()->sole()->status)->toBe(RefundRestockItem::STATUS_POSTED)
            ->and(StockMovement::query()->where('movement_type', 'REFUND_RESTOCK')->sole()->qty_delta)->toBe('10.0000')
            ->and((string) OutletIngredient::query()
                ->where('outlet_id', $this->outlet->id)
                ->where('raw_material_id', $this->material->id)
                ->value('stock_qty'))->toBe('100.0000');
    });
});
