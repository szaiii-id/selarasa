// e2e/12-reports.spec.ts
import { test, expect, type Page } from '@playwright/test';

/**
 * Golden journey Dashboard & Laporan.
 *
 * Prasyarat: backend berjalan dengan DatabaseSeeder di local/testing
 * (DemoCatalogSeeder + DemoOrderSeeder).
 */

async function loginAs(page: Page, username: string = 'admin') {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });

  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');

  await page.waitForURL(/\/dashboard/, { timeout: 15000 });
}

test.describe('Golden journey: Dashboard & Laporan', () => {

  test('dashboard finansial menampilkan KPI, peringatan dan tren', async ({ page }) => {
    await loginAs(page, 'admin');
    await page.goto('/dashboard');

    await expect(page.locator('h1:has-text("Dashboard")')).toBeVisible();
    await expect(page.locator('text=Grand Total').first()).toBeVisible({ timeout: 15000 });
    await expect(page.locator('text=Tren Penjualan').first()).toBeVisible();
    await expect(page.locator('text=Per Kanal').first()).toBeVisible();
    await expect(page.locator('[data-testid="trend-chart"]')).toBeVisible();
  });

  test('manager membuka tiga tab laporan dan mengekspor CSV', async ({ page }) => {
    await loginAs(page, 'manager');
    await page.goto('/reports');

    await expect(page.locator('h1:has-text("Laporan")')).toBeVisible();
    await expect(page.locator('text=Per Kanal').first()).toBeVisible({ timeout: 15000 });

    await page.click('button:has-text("Produk & Margin")');
    await expect(page.locator('text=Halaman').first()).toBeVisible({ timeout: 15000 });

    await page.click('button:has-text("Rekap Kas Shift")');
    await expect(page.locator('text=Shift Direkonsiliasi').first()).toBeVisible({ timeout: 15000 });

    const download = page.waitForEvent('download');
    await page.click('button:has-text("Ekspor CSV")');
    expect((await download).suggestedFilename()).toContain('.csv');
  });

  test('menu Laporan tidak terlihat untuk staf inventory', async ({ page }) => {
    await loginAs(page, 'inventory');

    await expect(page.locator('a[href="/reports"]')).toHaveCount(0);
    await expect(page.locator('text=Bahan Aktif').first()).toBeVisible({ timeout: 15000 });
  });
});
