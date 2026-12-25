// e2e/8-payment-gateway.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

/**
 * Golden journey Payment Gateway Fase 3 (qris_mode):
 * manual_static, dynamic_gateway dan both pada POS.
 *
 * Capture provider disimulasikan lewat tinker (PaymentIntentService::
 * applyCapturedStatus) agar E2E deterministik tanpa webhook secret eksternal.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

const POS_CASHIER = 'e2e_pay_pos_cashier';

const setQrisMode = (mode: 'manual_static' | 'dynamic_gateway' | 'both'): void => {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $adminId = \\App\\Models\\User::where('username', 'admin')->value('id');
    \\Illuminate\\Support\\Facades\\DB::table('outlet_payment_settings')
      ->where('outlet_id', $outlet->id)
      ->update([
        'gateway_enabled' => ${mode === 'manual_static' ? 'false' : 'true'},
        'gateway_provider' => ${mode === 'manual_static' ? 'null' : "'sandbox'"},
        'credential_profile_key' => ${mode === 'manual_static' ? 'null' : "'sandbox_default'"},
        'qris_mode' => '${mode}',
        'qris_expiry_seconds' => 300,
        'version' => \\Illuminate\\Support\\Facades\\DB::raw('version + 1'),
        'updated_by' => $adminId,
        'updated_at' => now(),
      ]);

    $cashier = \\App\\Models\\User::firstOrCreate(
      ['username' => '${POS_CASHIER}'],
      [
        'name' => 'E2E Payment POS',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'cashier',
        'is_active' => true,
      ],
    );
    $cashier->update([
      'name' => 'E2E Payment POS',
      'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
      'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
      'role' => 'cashier',
      'is_active' => true,
    ]);
    \\App\\Models\\UserOutlet::query()
      ->where('user_id', $cashier->id)
      ->update(['is_primary' => false]);
    \\App\\Models\\UserOutlet::query()->updateOrCreate(
      ['user_id' => $cashier->id, 'outlet_id' => $outlet->id],
      ['is_primary' => true],
    );
    \\Illuminate\\Support\\Facades\\DB::table('cashier_shifts')
      ->where('user_id', $cashier->id)
      ->where('status', 'open')
      ->update(['status' => 'closed', 'ended_at' => now(), 'updated_at' => now()]);
    echo 'ok';
  `);
};

async function loginAs(page: Page, username: string = 'cashier'): Promise<void> {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.evaluate(() => window.localStorage.clear());
  await page.reload();
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });

  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');

  await page.waitForURL(/\/(home|shift\/open)/, { timeout: 15000 });
}

async function enterPin(page: Page, pin: string = '123456'): Promise<void> {
  for (const digit of pin) {
    await page.click(`[data-testid="pin-pad"] button:has-text("${digit}")`);
  }
}

async function ensureShift(page: Page): Promise<void> {
  if (!page.url().includes('/shift/open')) return;

  await page.waitForSelector('button:has-text("Morning Shift")', { timeout: 15000 });
  await page.click('button:has-text("Morning Shift")');
  await page.locator('input[inputmode="numeric"]').fill('500000');
  await page.click('button:has-text("Continue")');

  await expect(page.locator('text=Verify your shift details')).toBeVisible();
  await enterPin(page, '123456');
  await page.click('button:has-text("Start Shift Now")');

  await page.waitForURL(/\/home/, { timeout: 20000 });
}

async function openCheckoutWithProduct(page: Page): Promise<void> {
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
  await expect(page.locator('text=Tagihan').first()).toBeVisible({ timeout: 15000 });
}

test.describe('Payment Gateway QRIS mode (POS)', () => {
  test.afterAll(() => {
    setQrisMode('manual_static');
  });

  test.afterEach(() => {
    try {
      execSync(`docker exec ${backendContainer} php artisan cache:clear`, { stdio: 'ignore' });
    } catch {
      // Ignore cache clear errors.
    }
  });

  test('dynamic_gateway membuat QR, polling status, dan menyelesaikan order', async ({ page }) => {
    setQrisMode('dynamic_gateway');

    await loginAs(page, POS_CASHIER);
    await ensureShift(page);
    await openCheckoutWithProduct(page);

    await expect(page.locator('[data-testid="qris-dynamic-panel"]')).toBeVisible();
    await page.locator('[data-testid="create-dynamic-qris"]').click();

    await expect(page.locator('[data-testid="qris-svg"]')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('[data-testid="qris-status"]')).toContainText('Menunggu pembayaran');
    await expect(page.locator('[data-testid="qris-countdown"]')).toBeVisible();
    await expect(page.locator('[data-testid="qris-check-now"]')).toBeVisible();
    await expect(page.locator('[data-testid="qris-cancel"]')).toBeVisible();

    const settled = tinker(`
      $intent = \\App\\Models\\PaymentIntent::query()
        ->where('status', 'pending')
        ->where('source_type', 'direct_checkout')
        ->orderByDesc('id')
        ->firstOrFail();
      $result = app(\\App\\Services\\Payment\\PaymentIntentService::class)
        ->applyCapturedStatus($intent->id, (string) $intent->amount, $intent->external_payment_id);
      echo $result?->status ?? 'none';
    `);
    expect(settled).toBe('settled');

    // Polling 3 detik mengambil status settled lalu memunculkan struk.
    await expect(page.locator('#receipt-title')).toBeVisible({ timeout: 20000 });
    await expect(page.locator('.order-receipt-print')).toContainText('Nasi Goreng Spesial');
  });

  test('manual_static tidak menampilkan panel QRIS dinamis', async ({ page }) => {
    setQrisMode('manual_static');

    await loginAs(page, POS_CASHIER);
    await ensureShift(page);
    await openCheckoutWithProduct(page);

    await expect(page.locator('[data-testid="qris-dynamic-panel"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="submit-payment"]')).toBeVisible();
  });

  test('both menawarkan pilihan Manual dan QRIS Dinamis', async ({ page }) => {
    setQrisMode('both');

    await loginAs(page, POS_CASHIER);
    await ensureShift(page);
    await openCheckoutWithProduct(page);

    await expect(page.locator('[data-testid="payment-mode-tabs"]')).toBeVisible();
    await page.locator('[data-testid="payment-mode-dynamic"]').click();
    await expect(page.locator('[data-testid="qris-dynamic-panel"]')).toBeVisible();
    await expect(page.locator('[data-testid="create-dynamic-qris"]')).toBeVisible();

    await page.locator('[data-testid="payment-mode-manual"]').click();
    await expect(page.locator('[data-testid="qris-dynamic-panel"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="submit-payment"]')).toBeVisible();
  });
});
