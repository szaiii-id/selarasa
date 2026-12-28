import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs } from './helpers/session';

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

interface BoSeed {
  table_id: number;
  table_label: string;
  channel_id: number;
}

function seedSelfOrderTables(): BoSeed {
  const output = tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $outlet->update(['is_active' => true]);
    $channel = \\App\\Models\\SalesChannel::query()
      ->where('code', 'dine_in')
      ->orWhere('channel_type', 'direct')
      ->orderByRaw("CASE WHEN code = 'dine_in' THEN 0 ELSE 1 END")
      ->firstOrFail();
    \\App\\Models\\OutletSalesChannel::query()->updateOrCreate(
      ['outlet_id' => $outlet->id, 'sales_channel_id' => $channel->id],
      ['is_active' => true],
    );
    \\App\\Models\\OutletSelfOrderSetting::query()->updateOrCreate(
      ['outlet_id' => $outlet->id],
      [
        'self_order_enabled' => true,
        'self_order_require_confirmation' => true,
        'self_order_sales_channel_id' => $channel->id,
        'max_pending_per_table' => 3,
        'max_items_per_request' => 30,
        'request_ttl_minutes' => 30,
      ],
    );
    $area = \\App\\Models\\DiningArea::query()->firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'Self Order E2E'],
      ['sort_order' => 99, 'is_active' => true, 'version' => 0],
    );
    $table = \\App\\Models\\DiningTable::query()->updateOrCreate(
      ['outlet_id' => $outlet->id, 'code' => 'SO01'],
      [
        'dining_area_id' => $area->id,
        'name' => 'Meja SO01',
        'capacity' => 4,
        'sort_order' => 99,
        'is_active' => true,
      ],
    );
    echo json_encode([
      'table_id' => (int) $table->id,
      'table_label' => $table->code . ' — ' . $table->name,
      'channel_id' => (int) $channel->id,
    ]);
  `);
  const lines = output.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
  return JSON.parse(lines[lines.length - 1] ?? '{}') as BoSeed;
}

function seedHistoryRequest(): string {
  const output = tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $table = \\App\\Models\\DiningTable::query()->where('outlet_id', $outlet->id)->where('code', 'SO01')->firstOrFail();
    $product = \\App\\Models\\Product::query()->where('sku', 'PRD-DEMO-NASGOR')->firstOrFail();
    $variant = \\App\\Models\\ProductVariant::query()->where('product_id', $product->id)->firstOrFail();
    $qr = app(\\App\\Services\\SelfOrder\\TableQrService::class)->generate((int) $outlet->id, (int) $table->id, $admin);
    $qrModel = app(\\App\\Services\\SelfOrder\\TableQrService::class)->findActiveByToken($qr['token']);
    $service = app(\\App\\Services\\SelfOrder\\SelfOrderService::class);
    $group = $variant->product->modifierGroups()->whereHas('options')->first();
    $option = $group?->options()->where('is_active', true)->first();
    $payload = [
      'guest_name' => 'BO E2E',
      'order_note' => 'Riwayat Self Order',
      'items' => [[
        'product_ref' => $product->public_id,
        'variant_ref' => $variant->public_id,
        'qty' => 1,
        'modifiers' => $option ? [$option->public_id] : [],
        'item_note' => null,
      ]],
    ];
    $quote = $service->quote($qrModel, $payload);
    $result = $service->submit($qrModel, [...$payload, 'expected_total' => $quote['pricing']['estimated_total']], (string) \\Illuminate\\Support\\Str::uuid());
    echo $result['request']->request_code;
  `);
  const lines = output.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
  return lines[lines.length - 1] ?? '';
}

function cleanupOutstanding(tableId: number): void {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    \\App\\Models\\SelfOrderRequest::query()
      ->where('outlet_id', $outlet->id)
      ->where('dining_table_id', ${tableId})
      ->where('status', 'pending_confirmation')
      ->update(['status' => 'cancelled']);
    echo 'ok';
  `);
}

test.describe('Self Order QR & Pengaturan (Back Office)', () => {
  test.afterEach(() => {
    clearBackendCache();
  });

  test('admin generate/regenerate/revoke QR, ubah pengaturan, dan lihat riwayat request', async ({
    page,
  }) => {
    const seed = seedSelfOrderTables();
    cleanupOutstanding(seed.table_id);
    const requestCode = seedHistoryRequest();

    try {
      await loginAs(page, 'admin');

      const sidebarLink = page.getByRole('link', { name: 'Self Order QR' });
      await expect(sidebarLink).toBeVisible();

      await page.goto('/self-order', { waitUntil: 'networkidle' });
      await expect(page).toHaveURL(/\/self-order\?tab=meja/);
      await expect(page.locator('[data-testid="self-order-tables-tab"]')).toBeVisible({
        timeout: 15000,
      });

      const row = page.locator(`[data-testid="self-order-table-${seed.table_id}"]`);
      await expect(row).toBeVisible({ timeout: 15000 });
      await expect(row).toContainText('SO01');

      await page.locator(`[data-testid="self-order-generate-qr-${seed.table_id}"]`).click();
      const modal = page.locator('[data-testid="qr-token-modal"]');
      await expect(modal).toBeVisible({ timeout: 15000 });
      await expect(modal.locator('[data-testid="qr-token-preview"] img')).toBeVisible({
        timeout: 15000,
      });
      expect(await modal.locator('[data-testid="qr-token-preview"] img').getAttribute('src')).toMatch(
        /^data:image\/png;base64,/,
      );
      await expect(modal.locator('[data-testid="qr-token-url"]')).toContainText('/order/');
      await expect(modal.getByRole('button', { name: 'Salin Link' })).toBeVisible();
      await expect(modal.getByRole('button', { name: 'Unduh PNG' })).toBeVisible();
      await expect(modal.getByRole('button', { name: 'Cetak QR' })).toBeVisible();
      await modal.locator('[data-testid="qr-token-close"]').click();
      await expect(modal).toBeHidden();
      await expect(page.locator('[data-testid="qr-token-modal"]')).toHaveCount(0);

      const generateButton = page.locator(`[data-testid="self-order-generate-qr-${seed.table_id}"]`);
      await expect(generateButton).toBeVisible({ timeout: 15000 });
      await expect(page.locator(`[data-testid="self-order-revoke-qr-${seed.table_id}"]`)).toBeVisible();
      await page.locator(`[data-testid="self-order-revoke-qr-${seed.table_id}"]`).click();
      await expect(page.locator(`[data-testid="self-order-qr-status-${seed.table_id}"]`)).toContainText(
        'QR Nonaktif',
        { timeout: 15000 },
      );
      await expect(modal).toBeHidden();

      await page.locator('[data-tab="pengaturan"]').click();
      await expect(page).toHaveURL(/tab=pengaturan/);
      await expect(page.locator('[data-testid="self-order-settings-tab"]')).toBeVisible({
        timeout: 15000,
      });
      await page.locator('[data-testid="self-order-enabled"]').check();
      await page.locator('[data-testid="self-order-channel"]').selectOption(String(seed.channel_id));
      await page.locator('[data-testid="self-order-max-pending"]').fill('4');
      await page.locator('[data-testid="self-order-max-items"]').fill('35');
      await page.locator('[data-testid="self-order-ttl"]').fill('45');
      await page.locator('[data-testid="self-order-settings-save"]').click();
      await expect(page.locator('[data-testid="self-order-settings-notice"]')).toBeVisible({
        timeout: 15000,
      });

      await page.locator('[data-tab="riwayat"]').click();
      await expect(page).toHaveURL(/tab=riwayat/);
      const historyTab = page.locator('[data-testid="self-order-history-tab"]');
      await expect(historyTab).toBeVisible({ timeout: 15000 });
      await expect(historyTab).toContainText(requestCode, { timeout: 15000 });
      await page.locator('[data-testid="self-order-history-search"]').fill(requestCode);
      await page.locator('[data-testid="self-order-history-apply"]').click();
      const historyItem = historyTab.locator('.rounded-3xl', { hasText: requestCode }).first();
      await expect(historyItem).toContainText('Menunggu Konfirmasi');
      await historyItem.getByRole('button', { name: 'Lihat Detail' }).click();
      await expect(historyItem).toContainText('Nasi Goreng Spesial');
    } finally {
      cleanupOutstanding(seed.table_id);
    }
  });

  test('manager hanya membaca halaman Self Order QR; inventory tidak melihat menu', async ({
    page,
  }) => {
    const seed = seedSelfOrderTables();
    cleanupOutstanding(seed.table_id);

    await loginAs(page, 'manager');
    await expect(page.getByRole('link', { name: 'Self Order QR' })).toBeVisible();

    await page.goto('/self-order?tab=meja', { waitUntil: 'networkidle' });
    await expect(page.locator(`[data-testid="self-order-table-${seed.table_id}"]`)).toBeVisible({
      timeout: 15000,
    });
    await expect(
      page.locator(`[data-testid="self-order-generate-qr-${seed.table_id}"]`),
    ).toHaveCount(0);

    await page.locator('[data-tab="pengaturan"]').click();
    await expect(page.locator('[data-testid="self-order-settings-tab"]')).toBeVisible({
      timeout: 15000,
    });
    await expect(page.locator('[data-testid="self-order-settings-save"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="self-order-enabled"]')).toBeDisabled();
    await expect(page.locator('[data-testid="self-order-channel"]')).toBeDisabled();

    await loginAs(page, 'inventory');
    await expect(page.getByRole('link', { name: 'Self Order QR' })).toHaveCount(0);
    await page.goto('/self-order', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/dashboard/, { timeout: 15000 });
  });
});
