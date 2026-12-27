import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 23 - Offline Sync Review Queue & Devices (PRD-SR-OFF-001).
 *
 * Admin reviews offline sync issues, compares snapshot vs active catalog price,
 * retries deferred stock deduction, resolves with a mandatory note, and
 * deactivates a POS device. Inventory is denied by the route guard.
 */

const RUN = uniqueSuffix();
const DEVICE_CODE = `E2E${RUN.slice(-4)}`;
const DEVICE_LABEL = `Perangkat Offline E2E ${RUN}`;
const OFFLINE_REF_1 = `OFF-E2E-${RUN}-0001`;
const OFFLINE_REF_2 = `OFF-E2E-${RUN}-0002`;
const MATERIAL_SKU = `RM-E2E-OFF-${RUN}`;
const MATERIAL_NAME = `Bahan Offline E2E ${RUN}`;
const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string => {
  try {
    return execSync(
      `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
      { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
    ).trim();
  } catch (error: unknown) {
    const details = error as { stderr?: string; stdout?: string };
    throw new Error(
      `Tinker failed: ${String(details.stderr ?? '')} ${String(details.stdout ?? '')} ${String(error)}`,
    );
  }
};

interface Fixtures {
  deviceId: number;
  order1Id: number;
  order2Id: number;
  issue1Id: number;
  issue2Id: number;
  materialId: number;
}

const setupFixtures = (): Fixtures => {
  const output = tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $user = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $cashier = \\App\\Models\\User::where('username', 'cashier')->firstOrFail();
    $shift = \\App\\Models\\CashierShift::query()->first();
    if (!$shift) {
      $master = \\App\\Models\\Shift::query()->firstOrFail();
      $shift = \\App\\Models\\CashierShift::query()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier->id,
        'shift_id' => $master->id,
        'opening_balance' => '0.00',
        'status' => 'closed',
        'version' => 0,
        'reconciliation_status' => 'legacy_unreconciled',
        'started_at' => now()->subDay(),
        'ended_at' => now()->subDay()->addHours(8),
      ]);
    }
    $channel = \\App\\Models\\SalesChannel::query()->firstOrFail();

    $unit = \\App\\Models\\Unit::query()->firstOrCreate(
      ['code' => 'G'],
      ['name' => 'Gram', 'dimension' => 'mass'],
    );
    $rmCategory = \\App\\Models\\RawMaterialCategory::query()->firstOrFail();
    $material = \\App\\Models\\RawMaterial::query()->create([
      'category_id' => $rmCategory->id,
      'sku' => '${MATERIAL_SKU}',
      'name' => '${MATERIAL_NAME}',
      'unit' => 'g',
      'base_unit_id' => $unit->id,
      'current_stock' => 10,
      'minimum_stock' => 0,
      'is_active' => true,
    ]);
    \\App\\Models\\OutletIngredient::query()->create([
      'outlet_id' => $outlet->id,
      'raw_material_id' => $material->id,
      'stock_qty' => '10.0000',
      'minimum_stock' => '0.0000',
      'wac_unit_cost' => '1000.0000',
      'inventory_value' => '10000.0000',
      'needs_cost_baseline' => false,
    ]);

    $productCategory = \\App\\Models\\ProductCategory::query()->firstOrFail();
    $product = \\App\\Models\\Product::query()->create([
      'category_id' => $productCategory->id,
      'name' => 'Produk Offline E2E ${RUN}',
      'sku' => 'PRD-E2E-OFF-${RUN}',
      'stock_mode' => 'recipe',
      'is_taxable' => true,
      'is_service_chargeable' => true,
      'is_active' => true,
      'sort_order' => 0,
    ]);
    $variant = \\App\\Models\\ProductVariant::query()->create([
      'product_id' => $product->id,
      'sku' => 'VAR-E2E-OFF-${RUN}',
      'name' => 'Reguler',
      'default_price' => '25000.00',
      'is_default' => true,
      'is_active' => true,
      'sort_order' => 0,
      'recipe_version' => 1,
    ]);
    \\App\\Models\\VariantRecipe::query()->create([
      'product_variant_id' => $variant->id,
      'raw_material_id' => $material->id,
      'unit_id' => $unit->id,
      'net_qty' => '2.0000',
      'sort_order' => 0,
    ]);

    $device = \\App\\Models\\PosDevice::query()->create([
      'outlet_id' => $outlet->id,
      'device_uuid' => (string) \\Illuminate\\Support\\Str::uuid(),
      'device_code' => '${DEVICE_CODE}',
      'label' => '${DEVICE_LABEL}',
      'is_active' => true,
      'last_catalog_version' => str_repeat('a', 64),
      'last_seen_at' => now(),
      'last_synced_at' => now()->subMinute(),
      'registered_by' => $user->id,
    ]);

    $orderCommon = [
      'outlet_id' => $outlet->id,
      'cashier_shift_id' => $shift->id,
      'cashier_user_id' => $cashier->id,
      'sales_channel_id' => $channel->id,
      'status' => 'completed',
      'request_fingerprint' => hash('sha256', '${RUN}'),
      'is_grace_period_order' => false,
      'has_stock_warning' => false,
      'channel_code_snapshot' => $channel->code,
      'channel_name_snapshot' => $channel->name,
      'channel_type_snapshot' => $channel->channel_type,
      'commission_percent_snapshot' => '0.00',
      'tax_rate_percent_snapshot' => '0.00',
      'service_charge_rate_percent_snapshot' => '0.00',
      'tax_inclusive_snapshot' => false,
      'service_charge_taxable_snapshot' => true,
      'subtotal_amount' => '25000.00',
      'service_charge_amount' => '0.00',
      'item_tax_amount' => '0.00',
      'service_charge_tax_amount' => '0.00',
      'tax_amount' => '0.00',
      'rounding_amount' => '0.00',
      'grand_total' => '25000.00',
      'commission_amount' => '0.00',
      'net_proceeds' => '25000.00',
      'merchant_payout_estimate' => '25000.00',
      'total_hpp_snapshot' => '2000.00',
      'hpp_status' => 'complete',
      'settled_after_shift_close' => false,
      'customer_note' => null,
      'version' => 0,
      'completed_at' => now(),
      'is_offline_order' => true,
      'pos_device_id' => $device->id,
      'device_occurred_at' => now(),
      'offline_occurred_at' => now(),
      'synced_at' => now(),
      'catalog_version_snapshot' => 'e2e-catalog',
    ];

    $order1 = \\App\\Models\\Order::query()->create(array_merge($orderCommon, [
      'order_number' => 'ORD-E2E-OFF-${RUN}-01',
      'idempotency_key' => 'offline:' . \\Illuminate\\Support\\Str::uuid(),
      'client_order_uuid' => (string) \\Illuminate\\Support\\Str::uuid(),
      'offline_ref_number' => '${OFFLINE_REF_1}',
      'inventory_deduction_status' => 'deferred',
      'sync_review_status' => 'needs_review',
    ]));
    $order2 = \\App\\Models\\Order::query()->create(array_merge($orderCommon, [
      'order_number' => 'ORD-E2E-OFF-${RUN}-02',
      'idempotency_key' => 'offline:' . \\Illuminate\\Support\\Str::uuid(),
      'client_order_uuid' => (string) \\Illuminate\\Support\\Str::uuid(),
      'offline_ref_number' => '${OFFLINE_REF_2}',
      'inventory_deduction_status' => 'posted',
      'sync_review_status' => 'needs_review',
    ]));
    \\App\\Models\\OrderItem::query()->create([
      'order_id' => $order1->id,
      'product_id' => $product->id,
      'product_variant_id' => $variant->id,
      'is_equal_split_synthetic' => false,
      'product_name_snapshot' => $product->name,
      'variant_name_snapshot' => $variant->name,
      'sku_snapshot' => $variant->sku,
      'is_taxable_snapshot' => true,
      'is_service_chargeable_snapshot' => true,
      'unit_base_price' => '25000.00',
      'unit_modifiers_total' => '0.00',
      'unit_price' => '25000.00',
      'quantity' => 1,
      'line_subtotal' => '25000.00',
      'unit_hpp_snapshot' => '2000.00',
      'line_hpp_snapshot' => '2000.00',
      'hpp_status' => 'complete',
      'notes' => null,
    ]);

    $issue1 = \\App\\Models\\OfflineSyncIssue::query()->create([
      'outlet_id' => $outlet->id,
      'order_id' => $order1->id,
      'pos_device_id' => $device->id,
      'severity' => 'needs_review',
      'issue_type' => 'stock_shortage_deferred',
      'status' => 'open',
      'details' => ['raw_material_ids' => [$material->id]],
    ]);
    $issue2 = \\App\\Models\\OfflineSyncIssue::query()->create([
      'outlet_id' => $outlet->id,
      'order_id' => $order2->id,
      'pos_device_id' => $device->id,
      'severity' => 'needs_review',
      'issue_type' => 'price_mismatch',
      'status' => 'open',
      'details' => [
        'catalog_version_snapshot' => 'e2e-catalog',
        'items' => [[
          'variant_id' => $variant->id,
          'field' => 'unit_base_price',
          'snapshot' => '25000.00',
          'active' => '30000.00',
        ]],
      ],
    ]);

    echo 'FIXTURE|' . json_encode([
      'deviceId' => $device->id,
      'order1Id' => $order1->id,
      'order2Id' => $order2->id,
      'issue1Id' => $issue1->id,
      'issue2Id' => $issue2->id,
      'materialId' => $material->id,
    ]);
  `);

  const line = output
    .split(/\r?\n/)
    .map((row) => row.trim())
    .reverse()
    .find((row) => row.startsWith('FIXTURE|'));
  if (!line) throw new Error(`setupFixtures failed: ${output}`);

  return JSON.parse(line.slice('FIXTURE|'.length)) as Fixtures;
};

const cleanupFixtures = (): void => {
  tinker(`
    try {
      \\Illuminate\\Support\\Facades\\DB::transaction(function () {
        \\Illuminate\\Support\\Facades\\DB::statement('SET LOCAL session_replication_role = replica');
        $orderIds = \\Illuminate\\Support\\Facades\\DB::table('orders')
          ->whereIn('offline_ref_number', ['${OFFLINE_REF_1}', '${OFFLINE_REF_2}'])
          ->pluck('id');
        if ($orderIds->isNotEmpty()) {
          \\Illuminate\\Support\\Facades\\DB::table('offline_sync_events')->whereIn('order_id', $orderIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('offline_sync_issues')->whereIn('order_id', $orderIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('order_item_modifiers')->whereIn('order_item_id', \\Illuminate\\Support\\Facades\\DB::table('order_items')->whereIn('order_id', $orderIds)->pluck('id'))->delete();
          \\Illuminate\\Support\\Facades\\DB::table('order_payments')->whereIn('order_id', $orderIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('orders')->whereIn('id', $orderIds)->delete();
        }
        $deviceIds = \\Illuminate\\Support\\Facades\\DB::table('pos_devices')->where('device_code', '${DEVICE_CODE}')->pluck('id');
        if ($deviceIds->isNotEmpty()) {
          \\Illuminate\\Support\\Facades\\DB::table('offline_sync_events')->whereRaw("payload->>'device_code' = ?", ['${DEVICE_CODE}'])->delete();
          \\Illuminate\\Support\\Facades\\DB::table('offline_sync_issues')->whereIn('pos_device_id', $deviceIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('pos_devices')->whereIn('id', $deviceIds)->delete();
        }
        $materialIds = \\Illuminate\\Support\\Facades\\DB::table('raw_materials')->where('sku', '${MATERIAL_SKU}')->pluck('id');
        if ($materialIds->isNotEmpty()) {
          \\Illuminate\\Support\\Facades\\DB::table('stock_movements')->whereIn('raw_material_id', $materialIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('outlet_ingredients')->whereIn('raw_material_id', $materialIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('variant_recipes')->whereIn('raw_material_id', $materialIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('raw_materials')->whereIn('id', $materialIds)->delete();
        }
        $variantIds = \\Illuminate\\Support\\Facades\\DB::table('product_variants')->where('sku', 'VAR-E2E-OFF-${RUN}')->pluck('id');
        if ($variantIds->isNotEmpty()) {
          \\Illuminate\\Support\\Facades\\DB::table('variant_recipes')->whereIn('product_variant_id', $variantIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('product_variants')->whereIn('id', $variantIds)->delete();
        }
        \\Illuminate\\Support\\Facades\\DB::table('products')->where('sku', 'PRD-E2E-OFF-${RUN}')->delete();
      });
      echo 'ok';
    } catch (\\Throwable $e) {
      echo 'cleanup skipped: ' . $e->getMessage();
    }
  `);
};

test.describe.configure({ mode: 'serial', timeout: 120_000 });

test.describe('Offline Sync Review (Back Office)', () => {
  let fixtures: Fixtures;

  test.beforeAll(() => {
    fixtures = setupFixtures();
  });

  test.afterEach(() => {
    clearBackendCache();
  });

  test.afterAll(() => {
    cleanupFixtures();
  });

  test('admin retries deferred stock, resolves price mismatch and deactivates a device; inventory is denied', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await page.goto('/operations/offline-sync', { waitUntil: 'networkidle' });

    await expect(page.getByRole('heading', { name: 'Sinkronisasi Offline' })).toBeVisible();
    await expect(page.getByTestId(`offline-issue-row-${fixtures.issue1Id}`)).toContainText(OFFLINE_REF_1);
    await expect(page.getByTestId(`offline-issue-row-${fixtures.issue1Id}`)).toContainText('Stok Kurang (Ditunda)');
    await expect(page.getByTestId(`offline-issue-row-${fixtures.issue2Id}`)).toContainText(OFFLINE_REF_2);
    await expect(page.getByTestId(`offline-issue-row-${fixtures.issue2Id}`)).toContainText('Selisih Harga');

    // Filter by issue type.
    await page.getByTestId('offline-filter-type').selectOption('stock_shortage_deferred');
    await page.getByTestId('offline-sync-apply-filter').click();
    await expect(page.getByTestId(`offline-issue-row-${fixtures.issue1Id}`)).toBeVisible();
    await expect(page.getByTestId(`offline-issue-row-${fixtures.issue2Id}`)).toHaveCount(0);
    await page.getByRole('button', { name: 'Reset' }).click();
    await expect(page.getByTestId(`offline-issue-row-${fixtures.issue2Id}`)).toBeVisible();

    // Deferred stock deduction: detail + retry succeeds and posts SALE_OUT.
    await page.getByTestId(`offline-issue-detail-${fixtures.issue1Id}`).click();
    const modal = page.getByTestId('offline-issue-detail-modal');
    await expect(modal).toContainText(OFFLINE_REF_1);
    await expect(modal).toContainText('Order dengan pemotongan stok tertunda sementara dapat memicu selisih');
    await expect(modal).toContainText(String(fixtures.materialId));

    const [retryResponse] = await Promise.all([
      page.waitForResponse(
        (response) =>
          response.request().method() === 'POST' &&
          response.url().includes(`/offline-sync/issues/${fixtures.issue1Id}/retry-stock-deduction`),
      ),
      page.getByTestId('offline-issue-retry').click(),
    ]);
    expect(retryResponse.status()).toBe(200);
    await expect(page.getByTestId('offline-sync-notice')).toContainText(/berhasil|dipotong|successfully/i);
    await expect(modal).toContainText('Issue sudah selesai.');
    await page.getByTestId('offline-issue-detail-close').click();

    const retryState = JSON.parse(
      tinker(`
        $order = \\App\\Models\\Order::query()->findOrFail(${fixtures.order1Id});
        $issue = \\App\\Models\\OfflineSyncIssue::query()->findOrFail(${fixtures.issue1Id});
        $balance = \\App\\Models\\OutletIngredient::query()->where('raw_material_id', ${fixtures.materialId})->firstOrFail();
        echo json_encode([
          'order_status' => $order->inventory_deduction_status,
          'review_status' => $order->sync_review_status,
          'issue_status' => $issue->status,
          'stock_qty' => $balance->stock_qty,
          'sale_out' => \\App\\Models\\StockMovement::query()->where('raw_material_id', ${fixtures.materialId})->where('movement_type', 'SALE_OUT')->count(),
        ]);
      `),
    );
    expect(retryState.order_status).toBe('posted');
    expect(retryState.review_status).toBe('resolved');
    expect(retryState.issue_status).toBe('resolved');
    expect(retryState.sale_out).toBe(1);
    expect(String(retryState.stock_qty)).toMatch(/^8(\.0+)?$/);

    // Price mismatch: snapshot vs active comparison + resolve requires a note.
    await page.getByTestId(`offline-issue-detail-${fixtures.issue2Id}`).click();
    await expect(modal).toContainText('Perbandingan Snapshot Offline vs Katalog Aktif');
    await expect(page.getByTestId('offline-issue-compare-snapshot')).toHaveText('25000.00');
    await expect(page.getByTestId('offline-issue-compare-active')).toHaveText('30000.00');
    await expect(page.getByTestId('offline-issue-retry')).toHaveCount(0);
    await expect(page.getByTestId('offline-issue-order-link')).toContainText('Lihat order terkait');

    const resolveButton = page.getByTestId('offline-issue-resolve');
    await expect(resolveButton).toBeDisabled();
    await page.getByTestId('offline-issue-resolution-note').fill(`Harga dikonfirmasi ${RUN}`);
    await expect(resolveButton).toBeEnabled();

    const [resolveResponse] = await Promise.all([
      page.waitForResponse(
        (response) =>
          response.request().method() === 'POST' &&
          response.url().includes(`/offline-sync/issues/${fixtures.issue2Id}/resolve`),
      ),
      resolveButton.click(),
    ]);
    expect(resolveResponse.status()).toBe(200);
    await expect(page.getByTestId('offline-sync-notice')).toContainText(/selesai|resolved/i);
    await page.getByTestId('offline-issue-detail-close').click();

    const resolved = JSON.parse(
      tinker(`
        $issue = \\App\\Models\\OfflineSyncIssue::query()->findOrFail(${fixtures.issue2Id});
        $order = \\App\\Models\\Order::query()->findOrFail(${fixtures.order2Id});
        echo json_encode([
          'issue_status' => $issue->status,
          'resolution_note' => $issue->resolution_note,
          'review_status' => $order->sync_review_status,
        ]);
      `),
    );
    expect(resolved.issue_status).toBe('resolved');
    expect(resolved.resolution_note).toBe(`Harga dikonfirmasi ${RUN}`);
    expect(resolved.review_status).toBe('resolved');

    // Device tab: deactivate the POS device.
    await page.getByTestId('offline-sync-tab-devices').click();
    await expect(page.getByTestId(`offline-device-row-${fixtures.deviceId}`)).toContainText(DEVICE_CODE);
    await expect(page.getByTestId(`offline-device-row-${fixtures.deviceId}`)).toContainText(DEVICE_LABEL);
    await expect(page.getByTestId(`offline-device-row-${fixtures.deviceId}`)).toContainText('Aktif');

    const [deactivateResponse] = await Promise.all([
      page.waitForResponse(
        (response) =>
          response.request().method() === 'POST' &&
          response.url().includes(`/offline-sync/devices/${fixtures.deviceId}/deactivate`),
      ),
      page.getByTestId(`offline-device-deactivate-${fixtures.deviceId}`).click(),
    ]);
    expect(deactivateResponse.status()).toBe(200);
    await expect(page.getByTestId(`offline-device-row-${fixtures.deviceId}`)).toContainText('Nonaktif');
    await expect(page.getByTestId('offline-sync-notice')).toContainText(DEVICE_CODE);

    const deviceState = JSON.parse(
      tinker(`
        $device = \\App\\Models\\PosDevice::query()->findOrFail(${fixtures.deviceId});
        echo json_encode([
          'is_active' => $device->is_active,
          'events' => \\App\\Models\\OfflineSyncEvent::query()->where('event_type', 'device_deactivated')->whereRaw("payload->>'device_code' = ?", ['${DEVICE_CODE}'])->count(),
        ]);
      `),
    );
    expect(deviceState.is_active).toBe(false);
    expect(deviceState.events).toBeGreaterThanOrEqual(1);

    // Inventory cannot open the offline sync review route.
    await loginAs(page, 'inventory');
    await page.goto('/operations/offline-sync', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/dashboard/, { timeout: 15000 });
  });
});
