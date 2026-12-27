<?php

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\KdsStation;
use App\Models\KdsTicket;
use App\Models\OfflineSyncEvent;
use App\Models\OfflineSyncIssue;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\OutletVariantChannelPrice;
use App\Models\PosDevice;
use App\Models\Shift;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\OfflineCatalogService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\OfflineApiWorld;
use Tests\Support\OrderApiWorld;

uses(RefreshDatabase::class, OrderApiWorld::class, OfflineApiWorld::class);

beforeEach(function () {
    $this->setUpOrderApiWorld();
});

function offlineForbiddenKeyPaths(mixed $payload, array $needles, string $prefix = ''): array
{
    if (! is_array($payload)) {
        return [];
    }

    $found = [];

    foreach ($payload as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

        if (is_string($key)) {
            foreach ($needles as $needle) {
                if (str_contains(strtolower($key), $needle)) {
                    $found[] = $path;
                    break;
                }
            }
        }

        $found = [...$found, ...offlineForbiddenKeyPaths($value, $needles, $path)];
    }

    return array_values(array_unique($found));
}

/**
 * @return array{0: Outlet, 1: User, 2: CashierShift}
 */
function offlineSecondOutletWorld(): array
{
    $outlet = Outlet::factory()->create(['is_active' => true]);
    $cashier = User::factory()->assignedTo($outlet)->create(['role' => Role::Cashier->value]);
    $masterShift = Shift::factory()->create([
        'outlet_id' => $outlet->id,
        'start_time' => '00:00:00',
        'end_time' => '23:59:59',
    ]);
    $shift = CashierShift::factory()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier->id,
        'shift_id' => $masterShift->id,
        'status' => CashierShift::STATUS_OPEN,
    ]);

    return [$outlet, $cashier, $shift];
}

/**
 * @param  array<string, mixed>  $result
 */
function offlineAssertConflictResult(array $result, string $uuid): void
{
    expect(array_keys($result))->toEqualCanonicalizing([
        'client_order_uuid',
        'status',
        'error_code',
        'message',
    ])->and($result['client_order_uuid'])->toBe($uuid)
        ->and($result['status'])->toBe('idempotency_conflict')
        ->and($result['error_code'])->toBe('idempotency_conflict')
        ->and($result['message'])->toBeString();
}

describe('offline device registry & bootstrap', function () {
    it('registers per-outlet device codes, is idempotent by uuid and serves a deterministic zero-cost bootstrap', function () {
        $device1 = $this->registerOfflineDevice($this->cashier, '11111111-1111-4111-8111-111111111111', 'Kasir Depan');
        $device2 = $this->registerOfflineDevice($this->cashier, '22222222-2222-4222-8222-222222222222');
        $sameAgain = $this->registerOfflineDevice($this->cashier, '11111111-1111-4111-8111-111111111111');

        expect($device1['device_code'])->toBe('POS1')
            ->and($device1['label'])->toBe('Kasir Depan')
            ->and($device2['device_code'])->toBe('POS2')
            ->and($sameAgain['id'])->toBe($device1['id'])
            ->and($sameAgain['device_code'])->toBe('POS1')
            ->and(PosDevice::query()->where('outlet_id', $this->outlet->id)->count())->toBe(2);

        Sanctum::actingAs($this->cashier);
        $first = $this->getJson('/api/v1/pos/offline-bootstrap?device_uuid='.$device1['device_uuid'])
            ->assertOk()
            ->assertJsonPath('data.offline_session_max_hours', OfflineCatalogService::SESSION_MAX_HOURS)
            ->assertJsonPath('data.payment_methods', ['cash', 'edc_debit', 'edc_credit']);

        $catalogs = $first->json('data.catalogs');
        $channelCatalog = $catalogs[(string) $this->channel->id] ?? null;

        expect(collect($first->json('data.channels'))->pluck('id'))->toContain($this->channel->id)
            ->and($channelCatalog)->not->toBeNull()
            ->and(collect($channelCatalog['products'] ?? [])->pluck('id'))->toContain($this->product->id);

        $version = (string) $first->json('data.catalog_version');
        expect(strlen($version))->toBe(64)
            ->and($first->json('data.server_time'))->not->toBeNull()
            ->and(offlineForbiddenKeyPaths($first->json(), [
                'cost', 'hpp', 'wac', 'supplier', 'commission', 'margin', 'inventory_value',
            ]))->toBe([]);

        $second = $this->getJson('/api/v1/pos/offline-bootstrap?device_uuid='.$device1['device_uuid'])
            ->assertOk();
        expect($second->json('data.catalog_version'))->toBe($version);

        expect(PosDevice::query()->findOrFail($device1['id'])->last_catalog_version)->toBe($version);

        // A selling-price change changes the deterministic catalog version.
        OutletVariantChannelPrice::query()
            ->where('product_variant_id', $this->variant->id)
            ->update(['price' => '27000.00']);

        $third = $this->getJson('/api/v1/pos/offline-bootstrap')->assertOk();
        expect($third->json('data.catalog_version'))->not->toBe($version);
    });

    it('rejects inventory and kitchen roles on offline endpoints', function () {
        Sanctum::actingAs($this->inventory);

        $this->postJson('/api/v1/pos/offline/devices/register', [
            'device_uuid' => (string) Str::uuid(),
        ])->assertForbidden();
        $this->getJson('/api/v1/pos/offline-bootstrap')->assertForbidden();
        $this->postJson('/api/v1/pos/sync/orders', [
            'device_uuid' => (string) Str::uuid(),
            'orders' => [],
        ])->assertForbidden();

        $kitchen = User::factory()->create(['role' => Role::Kitchen->value]);
        Sanctum::actingAs($kitchen);
        $this->getJson('/api/v1/pos/offline-bootstrap')->assertForbidden();
    });
});

describe('offline order sync', function () {
    it('syncs a FIFO batch of cash and EDC orders, issues SALE_OUT once and replays idempotently', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);

        $order1 = $this->offlineOrderPayload($device, ['offline_ref_number' => 'OFF-POS1-20261226-0001']);
        $order2 = $this->offlineOrderPayload($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0002',
            'payment_method' => 'edc_debit',
            'reference_number' => 'EDC-0002',
        ]);
        $order3 = $this->offlineOrderPayload($device, ['offline_ref_number' => 'OFF-POS1-20261226-0003']);

        $response = $this->syncOfflineBatch($device, [$order1, $order2, $order3])
            ->assertOk()
            ->assertJsonCount(3, 'data.results')
            ->assertJsonPath('data.results.0.status', 'synced')
            ->assertJsonPath('data.results.1.status', 'synced')
            ->assertJsonPath('data.results.2.status', 'synced');

        $orderNumbers = collect($response->json('data.results'))->pluck('order_number')->all();
        foreach ($orderNumbers as $orderNumber) {
            expect($orderNumber)->toMatch('/^ORD-OUTLET-01-\d{8}-\d{4}$/');
        }

        expect(Order::query()->where('is_offline_order', true)->count())->toBe(3)
            ->and(Order::query()->where('offline_ref_number', 'OFF-POS1-20261226-0002')->value('settled_after_shift_close'))->toBeFalse()
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(3)
            ->and(OutletIngredient::query()->where('raw_material_id', $this->material->id)->value('stock_qty'))->toBe('70.0000')
            ->and(PosDevice::query()->findOrFail($device->id)->last_synced_at)->not->toBeNull();

        expect(OrderPayment::query()->where('payment_method', 'edc_debit')->count())->toBe(1);

        // Replay the exact first order: same order id, no duplicate stock.
        $replay = $this->syncOfflineBatch($device, [$order1])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'already_synced');

        expect($replay->json('data.results.0.order_id'))->toBe($response->json('data.results.0.order_id'))
            ->and(Order::query()->count())->toBe(3)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(3)
            ->and(OfflineSyncEvent::query()->where('event_type', 'order_sync_replayed')->count())->toBe(1);

        // Same client_order_uuid with a different payload is a conflict.
        $conflictPayload = $order1;
        $conflictPayload['items'][0]['quantity'] = 2;
        $conflictPayload['items'][0]['line_subtotal'] = '50000.00';
        $conflictPayload['subtotal_amount'] = '50000.00';
        $conflictPayload['grand_total'] = '50000.00';
        $conflictPayload['payments'][0]['amount'] = '50000.00';
        $conflictPayload['payments'][0]['cash_received'] = '50000.00';

        $this->syncOfflineBatch($device, [$conflictPayload])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected_validation')
            ->assertJsonPath('data.results.0.code', 'idempotency_conflict');

        expect(Order::query()->count())->toBe(3);
    });

    it('replays an online order created under the same UUID after a timeout fallback', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);

        // Simulate the online checkout succeeding before the response timed out.
        $onlinePayload = $this->checkoutPayload();
        $onlineKey = (string) Str::uuid();
        Sanctum::actingAs($this->cashier);
        $this->withHeader('Idempotency-Key', $onlineKey)
            ->postJson($this->posOrdersUrl, $onlinePayload)
            ->assertCreated();
        $this->flushHeaders();

        $existing = Order::query()->where('idempotency_key', $onlineKey)->firstOrFail();

        $offlinePayload = $this->offlineOrderPayload($device, [
            'client_order_uuid' => $onlineKey,
            'offline_ref_number' => 'OFF-POS1-20261226-0099',
        ]);

        $response = $this->syncOfflineBatch($device, [$offlinePayload])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'already_synced')
            ->assertJsonPath('data.results.0.order_id', $existing->id);

        expect(Order::query()->count())->toBe(1)
            ->and($response->json('data.results.0.client_order_uuid'))->toBe($onlineKey)
            ->and(OfflineSyncEvent::query()->where('event_type', 'order_sync_replayed')->count())->toBe(1);
    });

    it('rejects a cross-outlet online timeout replay without leaking order metadata', function () {
        $onlineKey = (string) Str::uuid();

        Sanctum::actingAs($this->cashier);
        $this->withHeader('Idempotency-Key', $onlineKey)
            ->postJson($this->posOrdersUrl, $this->checkoutPayload())
            ->assertCreated();
        $this->flushHeaders();

        $onlineOrder = Order::query()->where('idempotency_key', $onlineKey)->firstOrFail();

        [$outletB, $cashierB, $shiftB] = offlineSecondOutletWorld();
        $deviceB = $this->registerDeviceRecord($outletB, $cashierB);
        $payload = $this->offlineOrderPayload($deviceB, [
            'client_order_uuid' => $onlineKey,
            'cashier_shift_id' => $shiftB->id,
            'cashier_user_id' => $cashierB->id,
            'offline_ref_number' => 'OFF-POS1-20261226-0098',
        ]);

        $response = $this->syncOfflineBatch($deviceB, [$payload], $cashierB)->assertOk();
        /** @var array<string, mixed> $result */
        $result = $response->json('data.results.0');

        offlineAssertConflictResult($result, $onlineKey);

        expect(Order::query()->where('outlet_id', $outletB->id)->count())->toBe(0)
            ->and(Order::query()->count())->toBe(1)
            ->and($response->getContent())->not->toContain((string) $onlineOrder->order_number)
            ->and($onlineOrder->fresh()->outlet_id)->toBe($this->outlet->id);
    });

    it('rejects a cross-outlet offline replay without leaking order metadata', function () {
        $deviceA = $this->registerDeviceRecord($this->outlet, $this->cashier);
        $original = $this->offlineOrderPayload($deviceA, [
            'offline_ref_number' => 'OFF-POS1-20261226-0101',
        ]);
        $uuid = (string) $original['client_order_uuid'];

        $this->syncOfflineBatch($deviceA, [$original], $this->cashier)
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced');

        $originalOrder = Order::query()->where('client_order_uuid', $uuid)->firstOrFail();

        [$outletB, $cashierB, $shiftB] = offlineSecondOutletWorld();
        $deviceB = $this->registerDeviceRecord($outletB, $cashierB);
        $replay = $this->offlineOrderPayload($deviceB, [
            'client_order_uuid' => $uuid,
            'cashier_shift_id' => $shiftB->id,
            'cashier_user_id' => $cashierB->id,
            'offline_ref_number' => 'OFF-POS1-20261226-0102',
        ]);

        $response = $this->syncOfflineBatch($deviceB, [$replay], $cashierB)->assertOk();
        /** @var array<string, mixed> $result */
        $result = $response->json('data.results.0');

        offlineAssertConflictResult($result, $uuid);

        expect(Order::query()->where('outlet_id', $outletB->id)->count())->toBe(0)
            ->and(Order::query()->count())->toBe(1)
            ->and($response->getContent())->not->toContain((string) $originalOrder->order_number)
            ->and($response->getContent())->not->toContain((string) $originalOrder->offline_ref_number)
            ->and($originalOrder->fresh()->outlet_id)->toBe($this->outlet->id);
    });

    it('rejects a same-outlet online replay when the shift or financial fingerprint differs', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);
        $onlineKey = (string) Str::uuid();

        Sanctum::actingAs($this->cashier);
        $this->withHeader('Idempotency-Key', $onlineKey)
            ->postJson($this->posOrdersUrl, $this->checkoutPayload())
            ->assertCreated();
        $this->flushHeaders();

        $otherCashier = $this->cashierForSecondShift();
        $otherShift = $otherCashier->cashierShifts()
            ->where('status', CashierShift::STATUS_OPEN)
            ->firstOrFail();

        $shiftMismatch = $this->offlineOrderPayload($device, [
            'client_order_uuid' => $onlineKey,
            'cashier_shift_id' => $otherShift->id,
            'cashier_user_id' => $otherCashier->id,
            'offline_ref_number' => 'OFF-POS1-20261226-0201',
        ]);
        $shiftResponse = $this->syncOfflineBatch($device, [$shiftMismatch], $otherCashier)->assertOk();
        /** @var array<string, mixed> $shiftResult */
        $shiftResult = $shiftResponse->json('data.results.0');
        offlineAssertConflictResult($shiftResult, $onlineKey);

        $grandTotalMismatch = $this->offlineOrderPayload($device, [
            'client_order_uuid' => $onlineKey,
            'grand_total' => '99999.00',
            'offline_ref_number' => 'OFF-POS1-20261226-0202',
        ]);
        $grandResponse = $this->syncOfflineBatch($device, [$grandTotalMismatch], $this->cashier)->assertOk();
        /** @var array<string, mixed> $grandResult */
        $grandResult = $grandResponse->json('data.results.0');
        offlineAssertConflictResult($grandResult, $onlineKey);

        $itemMismatch = $this->offlineOrderPayload($device, [
            'client_order_uuid' => $onlineKey,
            'offline_ref_number' => 'OFF-POS1-20261226-0203',
        ]);
        $itemMismatch['items'][0]['quantity'] = 2;
        $itemMismatch['items'][0]['line_subtotal'] = '50000.00';
        $itemResponse = $this->syncOfflineBatch($device, [$itemMismatch], $this->cashier)->assertOk();
        /** @var array<string, mixed> $itemResult */
        $itemResult = $itemResponse->json('data.results.0');
        offlineAssertConflictResult($itemResult, $onlineKey);

        $methodMismatch = $this->offlineOrderPayload($device, [
            'client_order_uuid' => $onlineKey,
            'offline_ref_number' => 'OFF-POS1-20261226-0204',
        ]);
        $methodMismatch['payments'][0]['payment_method'] = 'edc_debit';
        $methodMismatch['payments'][0]['cash_received'] = null;
        $methodMismatch['payments'][0]['reference_number'] = 'EDC-REPLAY-0001';
        $methodResponse = $this->syncOfflineBatch($device, [$methodMismatch], $this->cashier)->assertOk();
        /** @var array<string, mixed> $methodResult */
        $methodResult = $methodResponse->json('data.results.0');
        offlineAssertConflictResult($methodResult, $onlineKey);

        expect(Order::query()->count())->toBe(1);
    });

    it('computes BcMath tax/service totals from the snapshot and rejects tampered amounts without poisoning the batch', function () {
        $this->channelConfig->update([
            'tax_rate_percent' => '11.00',
            'service_charge_rate_percent' => '5.00',
            'service_charge_taxable' => true,
        ]);
        $this->channelConfig->refresh();
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);

        $valid = $this->offlineOrderPayload($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0010',
            'tax_config' => $this->offlineTaxConfig(),
        ]);
        $tampered = $this->offlineOrderPayload($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0011',
            'tax_config' => $this->offlineTaxConfig(),
        ]);
        $tampered['grand_total'] = '1.00';
        $valid2 = $this->offlineOrderPayload($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0012',
            'tax_config' => $this->offlineTaxConfig(),
        ]);

        $response = $this->syncOfflineBatch($device, [$valid, $tampered, $valid2])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced')
            ->assertJsonPath('data.results.1.status', 'rejected_validation')
            ->assertJsonPath('data.results.2.status', 'synced');

        $order = Order::query()->findOrFail((int) $response->json('data.results.0.order_id'));
        expect($order->subtotal_amount)->toBe('25000.00')
            ->and($order->service_charge_amount)->toBe('1250.00')
            ->and($order->item_tax_amount)->toBe('2750.00')
            ->and($order->service_charge_tax_amount)->toBe('137.50')
            ->and($order->tax_amount)->toBe('2887.50')
            ->and($order->grand_total)->toBe('29137.50')
            ->and(Order::query()->count())->toBe(2);

        // Also reject a line subtotal that does not match unit_price x qty.
        $badLine = $this->offlineOrderPayload($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0013',
            'tax_config' => $this->offlineTaxConfig(),
            'item' => ['line_subtotal' => '1.00'],
        ]);
        $badLineResponse = $this->syncOfflineBatch($device, [$badLine])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'rejected_validation');

        expect(collect($badLineResponse->json('data.results.0.errors'))->has('items.0.line_subtotal'))->toBeTrue();
    });

    it('defers SALE_OUT on baseline guard and retries idempotently after the baseline is fixed', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);
        OutletIngredient::query()
            ->where('raw_material_id', $this->material->id)
            ->update(['needs_cost_baseline' => true]);

        $response = $this->syncOffline($device)
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced_with_review')
            ->assertJsonPath('data.results.0.inventory_deduction_status', 'deferred')
            ->assertJsonPath('data.results.0.issues.0.issue_type', 'baseline_blocked_deferred')
            ->assertJsonPath('data.results.0.issues.0.severity', 'needs_review');

        $orderId = (int) $response->json('data.results.0.order_id');
        $issueId = (int) $response->json('data.results.0.issues.0.id');

        $order = Order::query()->findOrFail($orderId);
        expect($order->status)->toBe(Order::STATUS_COMPLETED)
            ->and($order->inventory_deduction_status)->toBe('deferred')
            ->and($order->sync_review_status)->toBe('needs_review')
            ->and($order->payments()->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(0)
            ->and(OutletIngredient::query()->where('raw_material_id', $this->material->id)->value('stock_qty'))->toBe('100.0000')
            ->and(OfflineSyncEvent::query()->where('event_type', 'stock_deduction_deferred')->count())->toBe(1);

        OutletIngredient::query()
            ->where('raw_material_id', $this->material->id)
            ->update(['needs_cost_baseline' => false, 'wac_unit_cost' => '2000.00', 'inventory_value' => '200000.0000']);

        Sanctum::actingAs($this->admin);
        $retry = $this->postJson("/api/v1/backoffice/offline-sync/issues/{$issueId}/retry-stock-deduction")
            ->assertOk()
            ->assertJsonPath('data.order.inventory_deduction_status', 'posted')
            ->assertJsonPath('data.order.sync_review_status', 'resolved')
            ->assertJsonPath('data.issue.status', 'resolved');

        expect($order->fresh()->inventory_deduction_status)->toBe('posted')
            ->and($order->fresh()->sync_review_status)->toBe('resolved')
            ->and(OfflineSyncIssue::query()->findOrFail($issueId)->status)->toBe('resolved')
            ->and(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and(OutletIngredient::query()->where('raw_material_id', $this->material->id)->value('stock_qty'))->toBe('90.0000')
            ->and(OfflineSyncEvent::query()->where('event_type', 'stock_deduction_posted')->count())->toBe(1);
    });

    it('defers stock shortage and retries once stock is replenished', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);
        OutletIngredient::query()
            ->where('raw_material_id', $this->material->id)
            ->update(['stock_qty' => '0.0000', 'inventory_value' => '0.0000']);

        $response = $this->syncOffline($device)
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced_with_review')
            ->assertJsonPath('data.results.0.inventory_deduction_status', 'deferred')
            ->assertJsonPath('data.results.0.issues.0.issue_type', 'stock_shortage_deferred');

        $issueId = (int) $response->json('data.results.0.issues.0.id');
        OutletIngredient::query()
            ->where('raw_material_id', $this->material->id)
            ->update(['stock_qty' => '50.0000', 'inventory_value' => '100000.0000', 'wac_unit_cost' => '2000.00']);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/backoffice/offline-sync/issues/{$issueId}/retry-stock-deduction")
            ->assertOk()
            ->assertJsonPath('data.order.inventory_deduction_status', 'posted');

        // Idempotent repeated retry.
        $this->postJson("/api/v1/backoffice/offline-sync/issues/{$issueId}/retry-stock-deduction")
            ->assertOk()
            ->assertJsonPath('data.order.inventory_deduction_status', 'posted');

        expect(StockMovement::query()->where('movement_type', 'SALE_OUT')->count())->toBe(1)
            ->and(OutletIngredient::query()->where('raw_material_id', $this->material->id)->value('stock_qty'))->toBe('40.0000');
    });

    it('accepts snapshot prices with price_mismatch and catalog_item_missing issues', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);
        OutletVariantChannelPrice::query()
            ->where('product_variant_id', $this->variant->id)
            ->update(['price' => '30000.00']);

        $first = $this->syncOffline($device)
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced_with_review')
            ->assertJsonPath('data.results.0.issues.0.issue_type', 'price_mismatch')
            ->assertJsonPath('data.results.0.issues.0.details.items.0.snapshot', '25000.00')
            ->assertJsonPath('data.results.0.issues.0.details.items.0.active', '30000.00');

        $order = Order::query()->findOrFail((int) $first->json('data.results.0.order_id'));
        expect($order->grand_total)->toBe('25000.00')
            ->and($order->items()->firstOrFail()->unit_price)->toBe('25000.00')
            ->and($order->payments()->firstOrFail()->amount)->toBe('25000.00');

        // Soft-delete the variant: withTrashed finds it, order still accepted with catalog_item_missing.
        OutletVariantChannelPrice::query()
            ->where('product_variant_id', $this->variant->id)
            ->update(['price' => '25000.00']);
        $this->variant->delete();

        $second = $this->syncOffline($device, ['offline_ref_number' => 'OFF-POS1-20261226-0021'])
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced_with_review');

        expect(collect($second->json('data.results.0.issues'))->pluck('issue_type')->all())
            ->toContain('catalog_item_missing');
    });

    it('accepts a late order for a closed shift and records late_after_shift_close', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);
        $this->cashierShift->update(['status' => CashierShift::STATUS_CLOSED, 'ended_at' => now()]);

        $response = $this->syncOffline($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0030',
        ])->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced_with_review');

        $order = Order::query()->findOrFail((int) $response->json('data.results.0.order_id'));
        $issueTypes = collect($response->json('data.results.0.issues'))->pluck('issue_type')->all();

        expect($issueTypes)->toContain('late_after_shift_close')
            ->and($order->cashier_shift_id)->toBe($this->cashierShift->id)
            ->and($order->settled_after_shift_close)->toBeTrue()
            ->and($order->status)->toBe(Order::STATUS_COMPLETED);
    });

    it('suppresses KDS for orders older than 15 minutes and creates tickets for fresh orders', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);

        KdsStation::query()->create([
            'outlet_id' => $this->outlet->id,
            'code' => 'kitchen-off',
            'name' => 'Dapur Offline',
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

        $old = $this->syncOffline($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0040',
            'occurred_at' => now()->subMinutes(20)->toIso8601String(),
            'device_occurred_at' => now()->subMinutes(20)->toIso8601String(),
        ])->assertOk();
        // Only info issue: not needs_review.
        expect($old->json('data.results.0.status'))->toBe('synced')
            ->and(collect($old->json('data.results.0.issues'))->pluck('issue_type')->all())->toBe(['kds_suppressed'])
            ->and(collect($old->json('data.results.0.issues'))->pluck('severity')->all())->toBe(['info'])
            ->and(KdsTicket::query()->count())->toBe(0);

        $fresh = $this->syncOffline($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0041',
            'occurred_at' => now()->subMinutes(2)->toIso8601String(),
            'device_occurred_at' => now()->subMinutes(2)->toIso8601String(),
        ])->assertOk();

        expect($fresh->json('data.results.0.status'))->toBe('synced')
            ->and(collect($fresh->json('data.results.0.issues'))->pluck('issue_type')->all())->not->toContain('kds_suppressed')
            ->and(KdsTicket::query()->where('order_id', (int) $fresh->json('data.results.0.order_id'))->count())->toBe(1);
    });

    it('clamps future timestamps beyond 5 minutes and keeps the raw device timestamp', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);
        $future = now()->addMinutes(12);
        $before = now();

        $response = $this->syncOffline($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0050',
            'occurred_at' => $future->toIso8601String(),
            'device_occurred_at' => $future->toIso8601String(),
        ])->assertOk();

        $order = Order::query()->findOrFail((int) $response->json('data.results.0.order_id'));
        expect(collect($response->json('data.results.0.issues'))->pluck('issue_type')->all())->toContain('clock_skew_detected')
            ->and($order->offline_occurred_at->lessThanOrEqualTo($before->copy()->addSeconds(2)))->toBeTrue()
            ->and($order->device_occurred_at->greaterThan($order->offline_occurred_at))->toBeTrue();
    });

    it('blocks inactive outlet/device for normal sync and allows only admin override with reason', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);

        // Deactivate device through BO.
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/backoffice/offline-sync/devices/{$device->id}/deactivate", ['reason' => 'Hilang'])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
        expect($device->fresh()->is_active)->toBeFalse()
            ->and(OfflineSyncEvent::query()->where('event_type', 'device_deactivated')->count())->toBe(1);

        $this->syncOffline($device)
            ->assertForbidden()
            ->assertJsonPath('code', 'device_deactivated');

        // Manager cannot override.
        $this->syncOffline($device, [], $this->manager, true, 'Manager mencoba override')
            ->assertForbidden();

        // Admin override requires a reason (validation) and succeeds with issue.
        $override = $this->syncOffline($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0060',
        ], $this->admin, true, 'Perangkat hilang, unggah darurat')
            ->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced_with_review');

        expect(collect($override->json('data.results.0.issues'))->pluck('issue_type')->all())
            ->toContain('deactivated_device_override')
            ->and(OfflineSyncEvent::query()->where('event_type', 'admin_override_synced')->count())->toBe(1);

        // Inactive outlet rejection via a second active device.
        $device2 = $this->registerOfflineDevice($this->cashier, '33333333-3333-4333-8333-333333333333');
        $this->outlet->update(['is_active' => false]);

        Sanctum::actingAs($this->cashier);
        $payload = $this->offlineOrderPayload(
            PosDevice::query()->findOrFail((int) $device2['id']),
            ['offline_ref_number' => 'OFF-POS1-20261226-0061'],
        );
        $this->postJson('/api/v1/pos/sync/orders', [
            'device_uuid' => $device2['device_uuid'],
            'orders' => [$payload],
        ])->assertStatus(409)->assertJsonPath('code', 'outlet_inactive');

        Sanctum::actingAs($this->admin);
        $adminOverride = $this->postJson('/api/v1/pos/sync/orders', [
            'device_uuid' => $device2['device_uuid'],
            'admin_override' => true,
            'override_reason' => 'Outlet dinonaktifkan sementara',
            'orders' => [$payload],
        ])->assertOk()
            ->assertJsonPath('data.results.0.status', 'synced_with_review');

        expect(collect($adminOverride->json('data.results.0.issues'))->pluck('issue_type')->all())
            ->toContain('inactive_outlet_override');
    });

    it('enforces cashier shift ownership and RBAC on sync', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);
        $otherCashier = $this->cashierForSecondShift();
        $otherShift = $otherCashier->cashierShifts()->where('status', CashierShift::STATUS_OPEN)->firstOrFail();

        $payload = $this->offlineOrderPayload($device, [
            'offline_ref_number' => 'OFF-POS1-20261226-0070',
        ]);
        $payload['cashier_shift_id'] = $otherShift->id;
        $payload['cashier_user_id'] = $otherCashier->id;

        $this->syncOfflineBatch($device, [$payload], $this->cashier)
            ->assertForbidden();

        $this->syncOfflineBatch($device, [$payload], $this->inventory)
            ->assertForbidden();
    });
});

describe('backoffice offline sync review queue', function () {
    it('rejects update and delete on the offline_sync_events audit trail', function () {
        $this->registerDeviceRecord($this->outlet, $this->cashier);
        $eventId = (int) OfflineSyncEvent::query()->value('id');

        expect($eventId)->toBeGreaterThan(0);

        $updateRejected = false;
        try {
            DB::transaction(function () use ($eventId): void {
                DB::table('offline_sync_events')->where('id', $eventId)->update(['event_type' => 'order_synced']);
            });
        } catch (QueryException) {
            $updateRejected = true;
        }

        $deleteRejected = false;
        try {
            DB::transaction(function () use ($eventId): void {
                DB::table('offline_sync_events')->where('id', $eventId)->delete();
            });
        } catch (QueryException) {
            $deleteRejected = true;
        }

        expect($updateRejected)->toBeTrue()
            ->and($deleteRejected)->toBeTrue()
            ->and(OfflineSyncEvent::query()->findOrFail($eventId)->event_type)->toBe('device_registered');
    });

    it('lists scoped issues with open count and resolves with a mandatory note', function () {
        $device = $this->registerDeviceRecord($this->outlet, $this->cashier);
        OutletIngredient::query()
            ->where('raw_material_id', $this->material->id)
            ->update(['needs_cost_baseline' => true]);

        $sync = $this->syncOffline($device, ['offline_ref_number' => 'OFF-POS1-20261226-0080'])->assertOk();
        $issueId = (int) $sync->json('data.results.0.issues.0.id');

        Sanctum::actingAs($this->admin);
        $list = $this->getJson('/api/v1/backoffice/offline-sync/issues?severity=needs_review&status=open')
            ->assertOk()
            ->assertJsonPath('meta.open_needs_review', 1)
            ->assertJsonPath('data.0.issue_type', 'baseline_blocked_deferred')
            ->assertJsonPath('data.0.is_retryable', true)
            ->assertJsonPath('data.0.order.offline_ref_number', 'OFF-POS1-20261226-0080');

        expect($list->json('data.0.order.order_number'))->toMatch('/^ORD-OUTLET-01-/');

        // Inventory cannot access the review queue.
        Sanctum::actingAs($this->inventory);
        $this->getJson('/api/v1/backoffice/offline-sync/issues')->assertForbidden();
        $this->getJson('/api/v1/backoffice/offline-sync/devices')->assertForbidden();

        // Resolve requires a note.
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/backoffice/offline-sync/issues/{$issueId}/resolve", ['resolution_note' => ''])
            ->assertUnprocessable();

        $resolved = $this->postJson("/api/v1/backoffice/offline-sync/issues/{$issueId}/resolve", [
            'resolution_note' => 'Stok sudah dihitung ulang manual',
        ])->assertOk()
            ->assertJsonPath('data.issue.status', 'resolved')
            ->assertJsonPath('data.order.sync_review_status', 'resolved');

        expect(OfflineSyncIssue::query()->findOrFail($issueId)->resolution_note)->toBe('Stok sudah dihitung ulang manual')
            ->and(OfflineSyncEvent::query()->where('event_type', 'issue_resolved')->count())->toBe(1)
            ->and($resolved->json('data.order.id'))->not->toBeNull();

        // Retry on a non-deferred issue is a stable conflict.
        Sanctum::actingAs($this->admin);
        $priceIssue = OfflineSyncIssue::query()->create([
            'outlet_id' => $this->outlet->id,
            'order_id' => (int) $sync->json('data.results.0.order_id'),
            'pos_device_id' => $device->id,
            'severity' => OfflineSyncIssue::SEVERITY_NEEDS_REVIEW,
            'issue_type' => OfflineSyncIssue::TYPE_PRICE_MISMATCH,
            'status' => OfflineSyncIssue::STATUS_OPEN,
            'details' => [],
        ]);
        $this->postJson("/api/v1/backoffice/offline-sync/issues/{$priceIssue->id}/retry-stock-deduction")
            ->assertStatus(409)
            ->assertJsonPath('code', 'issue_not_deferred');

        // Another outlet's admin context cannot see the issue.
        $otherOutlet = Outlet::factory()->create(['is_active' => true]);
        $this->withHeader('X-Outlet-Id', (string) $otherOutlet->id)
            ->postJson("/api/v1/backoffice/offline-sync/issues/{$priceIssue->id}/resolve", [
                'resolution_note' => 'Cross outlet attempt',
            ])->assertNotFound();
    });
});
