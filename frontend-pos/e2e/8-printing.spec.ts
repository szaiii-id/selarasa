// e2e/8-printing.spec.ts
import { test, expect, type Page, type Route } from '@playwright/test';
import { execSync } from 'node:child_process';

/**
 * Thermal printing POS (PRD-SR-PRT-001).
 *
 * Bridge lokal disimulasikan lewat page.route pada 127.0.0.1:9199:
 * health online, POST /print menangkap header + byte ESC/POS. Alur:
 * set token lokal -> settle struk -> auto-print ke bridge -> Print Center
 * menampilkan Virtual Receipt Preview -> reprint + buka laci dengan PIN.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
const CASHIER_USERNAME = 'e2e_print_pos';
const PRINTER_HOST = '192.168.1.50';

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

const ensurePrintingFixtures = (): void => {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $admin->update(['pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'), 'is_active' => true]);

    $cashier = \\App\\Models\\User::firstOrCreate(
      ['username' => '${CASHIER_USERNAME}'],
      [
        'name' => 'E2E Print POS',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'cashier',
        'is_active' => true,
      ],
    );
    $cashier->update([
      'name' => 'E2E Print POS',
      'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
      'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
      'role' => 'cashier',
      'is_active' => true,
    ]);
    \\App\\Models\\UserOutlet::query()->where('user_id', $cashier->id)->update(['is_primary' => false]);
    \\App\\Models\\UserOutlet::query()->updateOrCreate(
      ['user_id' => $cashier->id, 'outlet_id' => $outlet->id],
      ['is_primary' => true],
    );

    $master = \\App\\Models\\Shift::firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'E2E Print 24H'],
      ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true],
    );
    \\App\\Models\\CashierShift::where('user_id', $cashier->id)->where('status', 'open')
      ->update(['status' => 'closed', 'ended_at' => now()]);
    \\App\\Models\\CashierShift::create([
      'outlet_id' => $outlet->id,
      'user_id' => $cashier->id,
      'shift_id' => $master->id,
      'opening_balance' => '500000.00',
      'status' => 'open',
      'started_at' => now(),
    ]);

    \\App\\Models\\PrintStationRoute::where('outlet_id', $outlet->id)
      ->where('document_type', 'receipt')
      ->delete();
    $printer = \\App\\Models\\OutletPrinter::updateOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'E2E POS Printer'],
      [
        'connection_type' => 'network',
        'host' => '${PRINTER_HOST}',
        'port' => 9100,
        'usb_path' => null,
        'chars_per_line' => 32,
        'supports_cash_drawer' => true,
        'is_active' => true,
        'version' => 1,
        'updated_by' => $admin->id,
      ],
    );
    \\App\\Models\\PrintStationRoute::create([
      'outlet_id' => $outlet->id,
      'station_key' => 'e2e_cashier',
      'name' => 'Kasir E2E',
      'document_type' => 'receipt',
      'product_category_id' => null,
      'printer_id' => $printer->id,
      'is_active' => true,
      'version' => 1,
      'updated_by' => $admin->id,
    ]);
    \\App\\Models\\OutletDiningSetting::updateOrCreate(
      ['outlet_id' => $outlet->id],
      ['require_pin_for_reprint' => true],
    );
    echo 'ok';
  `);
};

const cleanupFixtures = (): void => {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->first();
    if ($outlet) {
      \\App\\Models\\OutletDiningSetting::where('outlet_id', $outlet->id)
        ->update(['require_pin_for_reprint' => false]);
      \\App\\Models\\CashierShift::where('user_id', \\App\\Models\\User::where('username', '${CASHIER_USERNAME}')->value('id'))
        ->where('status', 'open')
        ->update(['status' => 'closed', 'ended_at' => now()]);
    }
    echo 'ok';
  `);
};

async function loginAs(page: Page, username: string): Promise<void> {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.evaluate(() => window.localStorage.clear());
  await page.reload();
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });
  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');
  await page.waitForURL(/\/home/, { timeout: 20000 });
}

interface BridgeRequest {
  method: string;
  path: string;
  headers: Record<string, string>;
  bodyLength: number;
}

const corsHeaders = (origin: string, preflight = false): Record<string, string> => ({
  'Access-Control-Allow-Origin': origin,
  ...(preflight
    ? {
        'Access-Control-Allow-Methods': 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers':
          'Content-Type, X-Bridge-Token, X-Job-Id, X-Printer-Connection, X-Printer-Host, X-Printer-Port, X-Printer-Usb-Path',
        'Access-Control-Allow-Private-Network': 'true',
        'Access-Control-Max-Age': '600',
      }
    : {}),
});

const installMockBridge = async (
  page: Page,
  origin: string,
  requests: BridgeRequest[],
): Promise<void> => {
  await page.route('http://127.0.0.1:9199/**', async (route: Route) => {
    const request = route.request();
    const url = new URL(request.url());
    const method = request.method();

    if (method === 'OPTIONS') {
      await route.fulfill({ status: 204, headers: corsHeaders(origin, true) });
      return;
    }

    if (method === 'GET' && url.pathname === '/health') {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        headers: corsHeaders(origin),
        body: JSON.stringify({
          ok: true,
          service: 'selarasa-print-bridge',
          version: 'test',
          max_body_bytes: 262144,
          mock_printers: [],
        }),
      });
      return;
    }

    if (method === 'POST' && url.pathname === '/print') {
      const body = request.postDataBuffer();
      requests.push({
        method,
        path: url.pathname,
        headers: request.headers(),
        bodyLength: body?.byteLength ?? 0,
      });
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        headers: corsHeaders(origin),
        body: JSON.stringify({
          ok: true,
          job_id: request.headers()['x-job-id'] ?? 'mock',
          bytes: body?.byteLength ?? 0,
          target: 'mock',
          deduplicated: false,
        }),
      });
      return;
    }

    await route.fulfill({ status: 404, headers: corsHeaders(origin) });
  });
};

test.describe('Thermal printing POS', () => {
  test.beforeAll(() => {
    ensurePrintingFixtures();
  });

  test.afterAll(() => {
    cleanupFixtures();
  });

  test('auto-print struk ke bridge, preview riwayat, reprint dan buka laci dengan PIN', async ({ page }) => {
    const baseURL = process.env.PLAYWRIGHT_BASE_URL
      ?? (process.env.CI ? 'http://127.0.0.1:5173' : 'http://selarasa:5173');
    const origin = new URL(baseURL).origin;
    const requests: BridgeRequest[] = [];
    await installMockBridge(page, origin, requests);

    await loginAs(page, CASHIER_USERNAME);
    await expect(page.locator('[data-testid="print-bridge-status"]')).toHaveClass(/bg-success/);

    // Simpan token bridge lewat modal pengaturan lokal.
    await page.locator('[data-testid="print-settings-trigger"]').click();
    const settingsModal = page.locator('[data-testid="print-bridge-settings-modal"]');
    await expect(settingsModal).toBeVisible();
    await settingsModal.locator('[data-testid="bridge-token-input"]').fill('e2e-bridge-token');
    await settingsModal.locator('[data-testid="bridge-save-btn"]').click();
    await expect(settingsModal).toHaveCount(0);

    // Checkout tunai memicu auto-print struk.
    await page.selectOption('#pos-channel', { label: 'Dine In' });
    const productCard = page.locator('button', { hasText: 'Nasi Goreng Spesial' }).first();
    await expect(productCard).toBeVisible({ timeout: 15000 });
    await productCard.click();
    await expect(page.locator('text=Level Pedas').first()).toBeVisible();
    await page.locator('label', { hasText: 'Sedang' }).first().click();
    await page.locator('button:has-text("Add to cart")').click();
    await expect(page.locator('text=Cart (1)')).toBeVisible();
    await page.locator('button:has-text("Checkout")').first().click();
    await expect(page.locator('#checkout-title')).toBeVisible();
    await page.locator('input[inputmode="decimal"]').fill('100000');
    await page.locator('button:has-text("Selesaikan Pembayaran")').click();
    await expect(page.locator('#receipt-title')).toBeVisible({ timeout: 15000 });
    await expect.poll(() => requests.length, { timeout: 15000 }).toBeGreaterThanOrEqual(1);

    const firstPrint = requests[0]!;
    expect(firstPrint.bodyLength).toBeGreaterThan(0);
    expect(firstPrint.headers['x-bridge-token']).toBe('e2e-bridge-token');
    expect(firstPrint.headers['x-printer-connection']).toBe('network');
    expect(firstPrint.headers['x-printer-host']).toBe(PRINTER_HOST);
    expect(firstPrint.headers['x-printer-port']).toBe('9100');

    await page.locator('button:has-text("New Order")').click();

    // Print Center: pratinjau job struk + reprint dengan PIN supervisor.
    await page.locator('[data-testid="print-center-trigger"]').click();
    const center = page.locator('[data-testid="print-center-modal"]');
    await expect(center).toBeVisible();
    await expect(center.locator('[data-testid="print-receipt-preview"]')).toContainText('Nasi Goreng Spesial');

    await center.locator('[data-testid="print-action-reprint"]').click();
    await center.locator('[data-testid="print-action-reason"]').fill('Struk rusak');
    await center.locator('[data-testid="print-action-username"]').fill('admin');
    await center.locator('[data-testid="print-action-pin"]').fill('123456');
    await center.locator('[data-testid="print-action-submit"]').click();
    await expect.poll(() => requests.length, { timeout: 15000 }).toBeGreaterThanOrEqual(2);

    // Buka laci dari job yang sama (tetap butuh PIN kasir).
    await center.locator('[data-testid="print-action-open-drawer"]').click();
    await center.locator('[data-testid="print-action-reason"]').fill('Buka laci kas');
    await center.locator('[data-testid="print-action-username"]').fill('admin');
    await center.locator('[data-testid="print-action-pin"]').fill('123456');
    await center.locator('[data-testid="print-action-submit"]').click();
    await expect.poll(() => requests.length, { timeout: 15000 }).toBeGreaterThanOrEqual(3);
    await expect(center.locator('[data-testid="print-action-form"]')).toHaveCount(0);
  });
});
