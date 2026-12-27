// e2e/11-mixed-split.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

/**
 * PRD-SR-PAY-002: Mixed Split Tunai + QRIS Dinamis, recovery after reload,
 * close-shift guard while partially_paid, QRIS settlement, and multi-leg receipt.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
const RUN = Date.now().toString(36).slice(-5).toUpperCase();
const CASHIER = `e2e_mix_${RUN.toLowerCase()}`;
const ADMIN = `e2e_mix_admin_${RUN.toLowerCase()}`;
const CASHIER_PASSWORD = 'selarasa01';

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

const loginAs = async (page: Page, username: string): Promise<void> => {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });
  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', CASHIER_PASSWORD);
  await page.click('button[type="submit"]');
  await page.waitForURL(/\/home/, { timeout: 20000 });
};

const enterPin = async (page: Page, pin = '123456'): Promise<void> => {
  await expect(page.getByTestId('pin-pad')).toBeVisible();
  for (const digit of pin) {
    await page.locator('[data-testid="pin-pad"] button').filter({ hasText: new RegExp(`^${digit}$`) }).first().click();
  }
};

const setupFixtures = (): void => {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    \\App\\Models\\OutletPaymentSetting::query()->where('outlet_id', $outlet->id)->update([
      'gateway_enabled' => true,
      'gateway_provider' => 'sandbox',
      'credential_profile_key' => 'sandbox_default',
      'qris_mode' => 'both',
      'qris_expiry_seconds' => 300,
      'cash_rounding_mode' => 'none',
      'max_split_payments' => 5,
      'version' => \\Illuminate\\Support\\Facades\\DB::raw('version + 1'),
      'updated_at' => now(),
    ]);
    $user = \\App\\Models\\User::firstOrCreate(
      ['username' => '${CASHIER}'],
      [
        'name' => 'E2E Mixed Split',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('${CASHIER_PASSWORD}'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'cashier',
        'is_active' => true,
      ],
    );
    $user->update([
      'password' => \\Illuminate\\Support\\Facades\\Hash::make('${CASHIER_PASSWORD}'),
      'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
      'is_active' => true,
    ]);
    \\App\\Models\\UserOutlet::query()->updateOrCreate(
      ['user_id' => $user->id, 'outlet_id' => $outlet->id],
      ['is_primary' => true],
    );
    $master = \\App\\Models\\Shift::query()->firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'E2E 24H'],
      ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true],
    );
    \\App\\Models\\CashierShift::query()->where('user_id', $user->id)->where('status', 'open')->update([
      'status' => 'closed',
      'ended_at' => now(),
    ]);
    \\App\\Models\\CashierShift::query()->create([
      'outlet_id' => $outlet->id,
      'user_id' => $user->id,
      'shift_id' => $master->id,
      'opening_balance' => '500000.00',
      'status' => 'open',
      'started_at' => now(),
      'version' => 0,
    ]);
    $admin = \\App\\Models\\User::firstOrCreate(
      ['username' => '${ADMIN}'],
      [
        'name' => 'E2E Refund Restock Admin',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('${CASHIER_PASSWORD}'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'admin',
        'is_active' => true,
      ],
    );
    $admin->update([
      'password' => \\Illuminate\\Support\\Facades\\Hash::make('${CASHIER_PASSWORD}'),
      'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
      'role' => 'admin',
      'is_active' => true,
    ]);
    \\App\\Models\\CashierShift::query()->where('user_id', $admin->id)->where('status', 'open')->update([
      'status' => 'closed',
      'ended_at' => now(),
    ]);
    \\App\\Models\\CashierShift::query()->create([
      'outlet_id' => $outlet->id,
      'user_id' => $admin->id,
      'shift_id' => $master->id,
      'opening_balance' => '500000.00',
      'status' => 'open',
      'started_at' => now(),
      'version' => 0,
    ]);
    \\App\\Models\\Product::query()->where('sku', 'PRD-DEMO-NASGOR')->update(['allow_restock_on_refund' => true]);
    \\App\\Models\\PaymentIntent::query()
      ->where('source_type', 'order_payment')
      ->where('status', 'pending')
      ->update(['status' => 'cancelled', 'cancelled_at' => now()]);
    echo 'ok';
  `);
};

test.describe('Mixed Split Payment multi-tender (PRD-SR-PAY-002)', () => {
  test.beforeAll(() => {
    setupFixtures();
  });

  test.afterAll(() => {
    tinker(`
      $user = \\App\\Models\\User::where('username', '${CASHIER}')->first();
      if ($user) {
        \\App\\Models\\CashierShift::query()->where('user_id', $user->id)->where('status', 'open')->update([
          'status' => 'closed',
          'ended_at' => now(),
        ]);
      }
      $admin = \\App\\Models\\User::where('username', '${ADMIN}')->first();
      if ($admin) {
        \\App\\Models\\CashierShift::query()->where('user_id', $admin->id)->where('status', 'open')->update([
          'status' => 'closed',
          'ended_at' => now(),
        ]);
      }
      \\App\\Models\\Product::query()->where('sku', 'PRD-DEMO-NASGOR')->update(['allow_restock_on_refund' => false]);
      $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
      \\App\\Models\\OutletPaymentSetting::query()->where('outlet_id', $outlet->id)->update([
        'gateway_enabled' => false,
        'gateway_provider' => null,
        'credential_profile_key' => null,
        'qris_mode' => 'manual_static',
        'cash_rounding_mode' => 'none',
      ]);
      echo 'ok';
    `);
  });

  test.afterEach(() => {
    try {
      execSync(`docker exec ${backendContainer} php artisan cache:clear`, { stdio: 'ignore' });
    } catch {
      // ignore cache reset error
    }
  });

  test('Tunai parsial + QRIS Dinamis: reload recovery, close-shift guard, settlement, dan struk multi-leg', async ({ page }) => {
    await loginAs(page, CASHIER);
    await page.selectOption('#pos-channel', { label: 'Dine In' });

    const productCard = page.locator('button', { hasText: 'Air Mineral' }).first();
    await expect(productCard).toBeVisible({ timeout: 15000 });
    await productCard.click();
    await expect(page.locator('text=Cart (1)')).toBeVisible();
    await page.locator('button:has-text("Checkout")').first().click();
    await expect(page.locator('#checkout-title')).toBeVisible();
    await expect(page.locator('[data-testid="checkout-grand-total"]')).toContainText('5.000');

    await page.getByTestId('multi-tender-toggle').setChecked(true);
    await page.getByTestId('multi-payment-amount-0').fill('2000');
    await page.getByTestId('multi-cash-received').fill('5000');
    await expect(page.getByTestId('multi-tender-remaining')).toContainText('3.000');
    await expect(page.getByTestId('multi-tender-change')).toContainText('3.000');

    await page.getByTestId('pay-qris-remaining').click();
    await expect(page.getByTestId('partially-paid-modal')).toBeVisible({ timeout: 20000 });
    await expect(page.getByTestId('partial-active-intent').first()).toBeVisible();
    await expect(page.getByTestId('partial-active-intent').locator('[data-testid="qris-svg"]')).toBeVisible();

    // Reload during partially_paid: session recovery must come from the server.
    await page.reload();
    await expect(page.getByTestId('partially-paid-banner')).toContainText('1', { timeout: 20000 });
    await page.getByTestId('partially-paid-banner').click();
    await expect(page.getByTestId('partially-paid-modal')).toBeVisible();
    await page.getByTestId('partially-paid-modal').locator('button:has-text("Tutup")').first().click();

    // Close-shift guard must show the partially paid order blocker.
    await page.locator('button[aria-label="End shift"]').click();
    await expect(page.locator('text=Count your cash drawer to end shift')).toBeVisible({ timeout: 10000 });
    await page.locator('input[inputmode="numeric"]').first().fill('500000');
    await page.locator('button:has-text("Continue")').click();
    await expect(page.locator('text=Verify your shift details')).toBeVisible();
    await enterPin(page, '123456');
    await expect(page.locator('button:has-text("End Shift Now")')).toBeEnabled();
    await page.locator('button:has-text("End Shift Now")').click();
    await expect(page.getByTestId('partially-paid-orders')).toBeVisible({ timeout: 15000 });
    await expect(page.getByTestId('partially-paid-orders')).toContainText('Sesi pembayaran multi-tender belum selesai');
    await page.locator('button:has-text("Cancel")').first().click();

    // Simulate QRIS capture/settlement at provider, then refresh from the recovery modal.
    await page.getByTestId('partially-paid-banner').click();
    await expect(page.getByTestId('partially-paid-modal')).toBeVisible();
    const settled = tinker(`
      $intent = \\App\\Models\\PaymentIntent::query()
        ->where('source_type', 'order_payment')
        ->where('status', 'pending')
        ->orderByDesc('id')
        ->firstOrFail();
      $result = app(\\App\\Services\\Payment\\PaymentIntentService::class)
        ->applyCapturedStatus($intent->id, (string) $intent->amount, $intent->external_payment_id);
      echo $result?->status ?? 'none';
    `);
    expect(settled).toBe('settled');

    await page.getByTestId('partial-qris-refresh').first().click();
    await expect(page.locator('#receipt-title')).toBeVisible({ timeout: 20000 });

    const receipt = await page.locator('.order-receipt-print').innerText();
    expect(receipt).toContain('Air Mineral');
    expect(receipt).toContain('CASH');
    expect(receipt).toContain('QRIS');
    expect(receipt).toContain('2.000');
    expect(receipt).toContain('3.000');
  });

  test('admin memproses Refund + Auto-Restock dari struk POS', async ({ page }) => {
    await loginAs(page, ADMIN);
    await page.selectOption('#pos-channel', { label: 'Dine In' });

    const productCard = page.locator('button', { hasText: 'Nasi Goreng Spesial' }).first();
    await expect(productCard).toBeVisible({ timeout: 15000 });
    await productCard.click();
    await expect(page.locator('text=Level Pedas').first()).toBeVisible();
    await page.locator('label', { hasText: 'Sedang' }).first().click();
    await page.locator('button:has-text("Add to cart")').click();
    await page.locator('button:has-text("Checkout")').first().click();
    await expect(page.locator('#checkout-title')).toBeVisible();

    await page.locator('input[inputmode="decimal"]').first().fill('100000');
    await page.locator('[data-testid="submit-payment"]').click();
    await expect(page.locator('#receipt-title')).toBeVisible({ timeout: 20000 });

    await page.getByTestId('receipt-refund-btn').click();
    await expect(page.getByTestId('order-refund-modal')).toBeVisible();
    await page.getByTestId('refund-auto-cash-first').click();
    await page.getByTestId('refund-reason').fill('Barang kemasan dikembalikan utuh E2E');

    const restock = page.locator('input[data-testid^="refund-restock-"]').first();
    await expect(restock).toBeVisible();
    await expect(restock).toBeEnabled();
    await restock.setChecked(true);
    await page.getByTestId('refund-submit').click();

    await expect(page.getByTestId('order-refund-modal')).toHaveCount(0);
    await expect(page.locator('text=Refund berhasil diproses.')).toBeVisible({ timeout: 15000 });

    const posted = tinker(`
      echo \\App\\Models\\RefundRestockItem::query()->where('status', 'posted')->orderByDesc('id')->value('status') ?? 'none';
    `);
    expect(posted).toBe('posted');
  });
});
