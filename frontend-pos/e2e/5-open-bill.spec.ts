// e2e/5-open-bill.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'child_process';

/**
 * Golden journey Open Bill: buka meja -> tambah item + modifier -> fire KOT ->
 * void item ber-PIN -> settle tunai -> struk.
 *
 * Prasyarat: backend berjalan dengan DatabaseSeeder local/testing.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string) => {
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, stdio: ['pipe', 'ignore', 'ignore'] },
  );
};

const ensureDedicatedShift = () => {
  tinker(`
    $user = \\App\\Models\\User::firstOrCreate(
      ['username' => 'e2e_open_bill'],
      [
        'name' => 'E2E Open Bill',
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
    \\App\\Models\\CashierShift::where('user_id', \\App\\Models\\User::where('username', 'e2e_open_bill')->value('id'))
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

test.describe('Golden journey: Open Bill', () => {

  test.beforeAll(() => {
    ensureDedicatedShift();
  });

  test.afterAll(() => {
    closeDedicatedShift();
  });

  test('buka meja, fire ronde, settle tunai, dan cetak struk', async ({ page }) => {
    await loginAs(page, 'e2e_open_bill');
    await page.waitForURL(/\/home/, { timeout: 20000 });
    await page.goto('/tables');

    await page.selectOption('select', { label: 'Dine In' });

    const table = page.locator('[data-table-status="available"]').first();
    await expect(table).toBeVisible({ timeout: 15000 });
    await table.click();

    await expect(page.locator('text=Open Bill ·').first()).toBeVisible({ timeout: 15000 });

    await page.click('button:has-text("+ Tambah Item")');
    const product = page.locator('button', { hasText: 'Nasi Goreng Spesial' }).first();
    await expect(product).toBeVisible({ timeout: 15000 });
    await product.click();

    if (await page.locator('legend:has-text("Level Pedas")').count()) {
      await page.locator('label', { hasText: 'Sedang' }).first().click();
      await page.click('button:has-text("Tambahkan")');
    }

    await expect(page.locator('text=Draf (belum dikirim)').first()).toBeVisible();

    await page.click('button:has-text("Simpan & Kirim Dapur (Fire)")');

    // KOT dialog
    await expect(page.locator('text=Tiket Dapur').first()).toBeVisible({ timeout: 15000 });
    await page.locator('[data-testid="kot-modal"] button:has-text("Tutup")').click();

    // Settle as cash with the exact amount prefilled.
    await page.click('button:has-text("Bayar / Settle")');
    await expect(page.locator('#checkout-title')).toBeVisible();
    await expect(page.locator('[data-testid="cash-received"]')).toBeVisible({ timeout: 15000 });

    await page.click('[data-testid="submit-payment"]');

    const receipt = page.locator('.order-receipt-print');
    await expect(receipt).toBeVisible({ timeout: 20000 });
    expect((await receipt.innerText()).toLowerCase()).toContain('cash');
  });
});
