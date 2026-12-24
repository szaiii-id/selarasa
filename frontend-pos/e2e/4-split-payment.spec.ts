// e2e/4-split-payment.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'child_process';

/**
 * Golden journey split payment: QRIS + cash dengan pembulatan nearest_100.
 *
 * Prasyarat: backend berjalan dengan DatabaseSeeder local/testing
 * (DemoCatalogSeeder + DemoOrderSeeder) dan dapat diakses `docker exec`.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string) => {
  // Feed the script through stdin so $variables and quotes are never
  // interpreted by the outer shell.
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, stdio: ['pipe', 'ignore', 'ignore'] },
  );
};

const setDemoState = (rounding: string, price: string) => {
  tinker(`
    \\App\\Models\\OutletPaymentSetting::query()->update(['cash_rounding_mode' => '${rounding}']);
    $variant = \\App\\Models\\ProductVariant::where('sku', 'VAR-DEMO-NASGOR-REG')->first();
    if ($variant) {
      \\App\\Models\\OutletVariantChannelPrice::where('product_variant_id', $variant->id)->update(['price' => '${price}']);
    }
    echo 'ok';
  `);
};

/**
 * Dedicated cashier + 24h shift: other E2E runs may have consumed the demo
 * shift's grace transaction, which would make this journey flaky.
 */
const ensureDedicatedShift = () => {
  tinker(`
    $user = \\App\\Models\\User::firstOrCreate(
      ['username' => 'e2e_split'],
      [
        'name' => 'E2E Split',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'cashier',
        'is_active' => true,
      ],
    );
    $outletId = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->value('id');
    \\App\\Models\\UserOutlet::query()->updateOrCreate(
      ['user_id' => $user->id, 'outlet_id' => $outletId],
      ['is_primary' => true],
    );
    $master = \\App\\Models\\Shift::firstOrCreate(
      ['outlet_id' => $outletId, 'name' => 'E2E 24H'],
      ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true],
    );
    if (! \\App\\Models\\CashierShift::where('user_id', $user->id)->where('status', 'open')->exists()) {
      \\App\\Models\\CashierShift::create([
        'outlet_id' => $outletId,
        'user_id' => $user->id,
        'shift_id' => $master->id,
        'opening_balance' => '500000.00',
        'status' => 'open',
        'started_at' => now(),
      ]);
    }
    echo 'ok';
  `);
};

const closeDedicatedShift = () => {
  tinker(`
    \\App\\Models\\CashierShift::where('user_id', \\App\\Models\\User::where('username', 'e2e_split')->value('id'))
      ->where('status', 'open')
      ->update(['status' => 'closed', 'ended_at' => now()]);
    echo 'ok';
  `);
};

async function loginAs(page: Page, username: string) {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });

  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');

  await page.waitForURL(/\/(home|shift\/open)/, { timeout: 15000 });
}

test.describe('Golden journey: split payment', () => {

  test.beforeAll(() => {
    setDemoState('nearest_100', '25085.00');
    ensureDedicatedShift();
  });

  test.afterAll(() => {
    closeDedicatedShift();
    setDemoState('none', '25000.00');
  });

  test('kasir membayar QRIS + tunai dengan pembulatan dan melihat struk', async ({ page }) => {
    await loginAs(page, 'e2e_split');
    await page.waitForURL(/\/home/, { timeout: 20000 });

    await page.selectOption('#pos-channel', { label: 'Dine In' });

    const productCard = page.locator('button', { hasText: 'Nasi Goreng Spesial' }).first();
    await expect(productCard).toBeVisible({ timeout: 15000 });
    await productCard.click();

    await page.locator('label', { hasText: 'Sedang' }).first().click();
    await page.locator('button:has-text("Add to cart")').click();

    await page.locator('button:has-text("Checkout")').first().click();
    await expect(page.locator('#checkout-title')).toBeVisible();
    await expect(page.locator('[data-testid="cash-received"]')).toBeVisible({ timeout: 15000 });

    await page.locator('[data-testid="split-toggle"]').check();
    await page.locator('[data-testid="add-payment-line"]').click();

    await page.locator('[data-testid="payment-line-1"] [data-testid="payment-amount"]').fill('10000');
    await page.locator('[data-testid="payment-line-0"] [data-testid="cash-received"]').fill('100000');

    // 25085 - 10000 = 15085 -> nearest 100 = 15100 (+15).
    await expect(page.locator('text=Rp 15').first()).toBeVisible();
    await expect(page.locator('text=Rp 15.100').first()).toBeVisible();

    await page.locator('[data-testid="submit-payment"]').click();

    const receipt = page.locator('.order-receipt-print');
    await expect(receipt).toBeVisible({ timeout: 15000 });

    const text = (await receipt.innerText()).toLowerCase();
    expect(text).toContain('pembulatan tunai');
    expect(text).toContain('qris');
    expect(text).toContain('cash');
  });
});
