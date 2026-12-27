import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * PRD-SR-PAY-002: Back Office refund-restock queue and REFUND_RESTOCK ledger visibility.
 * Fixtures are seeded via tinker so the spec verifies the BO screens deterministically.
 */

const RUN = uniqueSuffix();
const ORDER_NUMBER = `ORD-E2E-RST-${RUN}`;
const REASON = `E2E refund restock ${RUN}`;
const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string => {
  try {
    return execSync(
      `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
      { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
    ).trim();
  } catch (error: unknown) {
    const details = error as { stderr?: string; stdout?: string };
    throw new Error(`Tinker failed: ${String(details.stderr ?? '')} ${String(details.stdout ?? '')}`);
  }
};

interface Fixtures {
  orderId: number;
  restockId: number;
  movementId: number;
}

const setupFixtures = (): Fixtures => {
  const output = tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $cashier = \\App\\Models\\User::where('username', 'cashier')->firstOrFail();
    $shift = \\App\\Models\\CashierShift::query()->where('outlet_id', $outlet->id)->first();
    if (!$shift) {
      $master = \\App\\Models\\Shift::query()->firstOrCreate(
        ['outlet_id' => $outlet->id, 'name' => 'E2E 24H'],
        ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true],
      );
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
    $channel = \\App\\Models\\SalesChannel::query()->where('code', 'dine_in')->firstOrFail();
    $product = \\App\\Models\\Product::query()->where('sku', 'PRD-DEMO-AIR')->firstOrFail();
    $variant = \\App\\Models\\ProductVariant::query()->where('sku', 'VAR-DEMO-AIR-REG')->firstOrFail();
    $material = \\App\\Models\\RawMaterial::query()->where('sku', 'RM-DEMO-WATER')->firstOrFail();

    $order = \\App\\Models\\Order::query()->create([
      'outlet_id' => $outlet->id,
      'cashier_shift_id' => $shift->id,
      'cashier_user_id' => $cashier->id,
      'sales_channel_id' => $channel->id,
      'order_number' => '${ORDER_NUMBER}',
      'status' => 'completed',
      'idempotency_key' => (string) \\Illuminate\\Support\\Str::uuid(),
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
      'subtotal_amount' => '5000.00',
      'service_charge_amount' => '0.00',
      'item_tax_amount' => '0.00',
      'service_charge_tax_amount' => '0.00',
      'tax_amount' => '0.00',
      'rounding_amount' => '0.00',
      'grand_total' => '5000.00',
      'paid_amount' => '5000.00',
      'remaining_amount' => '0.00',
      'commission_amount' => '0.00',
      'net_proceeds' => '5000.00',
      'merchant_payout_estimate' => '5000.00',
      'total_hpp_snapshot' => null,
      'hpp_status' => 'not_applicable',
      'settled_after_shift_close' => false,
      'version' => 0,
      'completed_at' => now(),
    ]);

    $orderItem = \\App\\Models\\OrderItem::query()->create([
      'order_id' => $order->id,
      'product_id' => $product->id,
      'product_variant_id' => $variant->id,
      'is_equal_split_synthetic' => false,
      'product_name_snapshot' => 'Air Mineral',
      'variant_name_snapshot' => 'Regular',
      'sku_snapshot' => $variant->sku,
      'is_taxable_snapshot' => true,
      'is_service_chargeable_snapshot' => true,
      'unit_base_price' => '5000.00',
      'unit_modifiers_total' => '0.00',
      'unit_price' => '5000.00',
      'quantity' => 1,
      'line_subtotal' => '5000.00',
      'unit_hpp_snapshot' => null,
      'line_hpp_snapshot' => null,
      'hpp_status' => 'not_applicable',
      'notes' => null,
    ]);

    $payment = \\App\\Models\\OrderPayment::query()->create([
      'order_id' => $order->id,
      'payment_method' => 'cash',
      'provider' => 'manual',
      'payment_status' => 'captured',
      'amount' => '5000.00',
      'applied_amount' => '5000.00',
      'tendered_amount' => '5000.00',
      'status' => 'posted',
      'cash_received' => '5000.00',
      'change_amount' => '0.00',
      'recorded_by_user_id' => $cashier->id,
      'paid_at' => now(),
    ]);

    $refund = \\App\\Models\\PaymentRefund::query()->create([
      'uuid' => (string) \\Illuminate\\Support\\Str::uuid(),
      'outlet_id' => $outlet->id,
      'payment_intent_id' => null,
      'order_payment_id' => $payment->id,
      'order_id' => $order->id,
      'provider' => 'manual',
      'refund_type' => 'full',
      'amount' => '5000.00',
      'reason' => '${REASON}',
      'status' => 'succeeded',
      'resolution_mode' => 'manual',
      'refund_key' => 'RF-E2E-${RUN}',
      'idempotency_key' => (string) \\Illuminate\\Support\\Str::uuid(),
      'request_fingerprint' => hash('sha256', 'refund-${RUN}'),
      'requested_by_user_id' => $admin->id,
      'manual_reference' => 'MAN-E2E-${RUN}',
      'manual_settled_at' => now(),
      'manual_settled_by_user_id' => $admin->id,
      'succeeded_at' => now(),
      'last_synced_at' => now(),
    ]);

    $movementResult = app(\\App\\Services\\InventoryService::class)->processStockMovement(
      new \\App\\DTOs\\StockMovementData(
        rawMaterialId: $material->id,
        movementType: 'REFUND_RESTOCK',
        quantity: null,
        reason: '${REASON}',
        referenceId: 'refund_restock:e2e-${RUN}',
        inputQty: '1',
        costInputMode: 'total',
        grossTotalCost: '3000.00',
      ),
      $admin,
      'e2e-restock-${RUN}',
      $outlet,
    );
    $movement = $movementResult->movement;

    $restock = \\App\\Models\\RefundRestockItem::query()->create([
      'outlet_id' => $outlet->id,
      'order_id' => $order->id,
      'order_item_id' => $orderItem->id,
      'refund_id' => $refund->id,
      'restock_qty' => '1.0000',
      'status' => 'posted',
      'deferred_reason' => null,
      'material_snapshots' => [[
        'raw_material_id' => $material->id,
        'qty_base' => '1.0000',
        'unit_cost_snapshot' => '3000.0000',
        'total_cost' => '3000.00',
        'stock_movement_id' => $movement?->id,
      ]],
      'requested_by' => $admin->id,
      'posted_at' => now(),
      'resolved_by' => $admin->id,
      'resolved_at' => now(),
    ]);
    \\App\\Models\\RefundRestockEvent::query()->create([
      'outlet_id' => $outlet->id,
      'refund_restock_item_id' => $restock->id,
      'event_type' => 'posted',
      'actor_id' => $admin->id,
      'payload' => ['restock_qty' => '1.0000', 'order_item_id' => $orderItem->id],
    ]);

    echo json_encode([
      'orderId' => $order->id,
      'restockId' => $restock->id,
      'movementId' => $movement?->id,
    ]);
  `);

  const lastLine = output.split(/\r?\n/).filter((line) => line.trim() !== '').pop() ?? '{}';
  return JSON.parse(lastLine) as Fixtures;
};

test.describe('Refund Restock queue and REFUND_RESTOCK movement (PRD-SR-PAY-002)', () => {
  let fixtures: Fixtures;

  test.beforeAll(() => {
    fixtures = setupFixtures();
  });

  test.afterEach(() => {
    clearBackendCache();
  });

  test('admin melihat antrean refund restock posted dan label REFUND_RESTOCK tanpa reversal generik', async ({ page }) => {
    await loginAs(page, 'admin');

    await page.goto('/inventory/refund-restocks', { waitUntil: 'networkidle' });
    await expect(page.getByTestId('refund-restock-page')).toBeVisible();
    await expect(page.getByTestId(`refund-restock-row-${fixtures.restockId}`)).toContainText(ORDER_NUMBER);
    await expect(page.getByTestId(`refund-restock-row-${fixtures.restockId}`)).toContainText('Posted');
    await expect(page.getByTestId(`refund-restock-row-${fixtures.restockId}`)).toContainText('3.000');

    await page.goto('/inventory/stock-movements?movement_type=REFUND_RESTOCK', { waitUntil: 'networkidle' });
    const row = page.locator(`tr:has-text("${REASON}")`).first();
    await expect(row).toBeVisible({ timeout: 15000 });
    await expect(row).toContainText('REFUND+');
    await expect(row.locator('button[title="Buat Koreksi / Reversal"]')).toHaveCount(0);

    await page.goto('/catalog/products', { waitUntil: 'networkidle' });
    await page.locator('button:has-text("Add Product")').first().click();
    await expect(page.getByTestId('product-allow-restock')).toBeVisible();
  });
});
