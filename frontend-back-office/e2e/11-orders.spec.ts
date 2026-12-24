// e2e/11-orders.spec.ts
import { test, expect, type Page } from '@playwright/test';

/**
 * Golden journey Back Office: monitoring pesanan lalu Void Order.
 *
 * Prasyarat: minimal satu order completed (jalankan E2E checkout POS lebih
 * dulu) dan backend dengan DemoCatalogSeeder.
 */

async function loginAs(page: Page, username: string = 'manager') {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });

  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');

  await page.waitForURL(/\/dashboard/, { timeout: 15000 });
}

test.describe('Golden journey: void order di Back Office', () => {

  test('manager membuka detail order, melihat mutasi stok, lalu membatalkannya', async ({ page }) => {
    await loginAs(page, 'manager');
    await page.goto('/orders');

    // Only completed orders can be voided.
    await page.locator('select:has(option[value="completed"])').selectOption('completed');
    await page.locator('button:has-text("Terapkan")').click();

    const firstOrder = page.locator('tbody tr').first();
    const emptyState = page.locator('text=Tidak ada pesanan');

    // Wait for the table to settle: either a row or the empty state.
    await expect(firstOrder.or(emptyState)).toBeVisible({ timeout: 15000 });

    if ((await emptyState.count()) > 0) {
      test.skip(true, 'Tidak ada order completed; jalankan E2E checkout POS lebih dulu.');
    }

    await expect(firstOrder).toBeVisible({ timeout: 15000 });
    await firstOrder.click();

    await expect(page.locator('#order-detail-title')).toBeVisible();
    await expect(page.locator('text=Finansial').first()).toBeVisible();
    await expect(page.locator('text=Mutasi Stok').first()).toBeVisible();
    await expect(page.locator('text=SALE_OUT').first()).toBeVisible();

    const reason = page.locator('textarea');
    await reason.fill('Salah input pesanan E2E');
    await page.locator('button:has-text("Batalkan Pesanan")').click();

    // The void audit replaces the form and the reversal joins the stock trail.
    await expect(page.locator('text=Pembatalan').first()).toBeVisible();
    await expect(page.locator('text=SALE_REVERSAL').first()).toBeVisible({ timeout: 15000 });
    await expect(page.locator('text=Salah input pesanan E2E').first()).toBeVisible();
  });

  test('menu Orders tidak terlihat untuk staf inventory', async ({ page }) => {
    await loginAs(page, 'inventory');

    const ordersLink = page.locator('a[href="/orders"]');
    await expect(ordersLink).toHaveCount(0);
  });
});
