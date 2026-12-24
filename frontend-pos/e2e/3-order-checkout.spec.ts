// e2e/3-order-checkout.spec.ts
import { test, expect, type Page } from '@playwright/test';

/**
 * Golden journey POS: login -> (shift bila perlu) -> pilih menu + modifier
 * wajib -> quote -> bayar tunai -> struk.
 *
 * Prasyarat: backend berjalan dengan DemoCatalogSeeder (dine_in aktif).
 */

async function loginAs(page: Page, username: string = 'cashier') {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });

  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');

  await page.waitForURL(/\/(home|shift\/open)/, { timeout: 15000 });
}

async function enterPin(page: Page, pin: string = '123456') {
  for (const digit of pin) {
    await page.click(`button:has-text("${digit}")`);
  }
}

async function ensureShift(page: Page) {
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

test.describe('Golden journey: checkout POS', () => {

  test('kasir menambahkan menu ber-modifier, membayar tunai, dan melihat struk', async ({ page }) => {
    await loginAs(page, 'cashier');
    await ensureShift(page);

    // Dine In is the direct channel the demo catalog prices.
    await page.selectOption('#pos-channel', { label: 'Dine In' });

    const productCard = page.locator('button', { hasText: 'Nasi Goreng Spesial' }).first();
    await expect(productCard).toBeVisible({ timeout: 15000 });
    await productCard.click();

    // Required single-select group: pick one option, then add.
    await expect(page.locator('text=Level Pedas').first()).toBeVisible();
    await page.locator('label', { hasText: 'Sedang' }).first().click();
    await page.locator('button:has-text("Add to cart")').click();

    await expect(page.locator('text=Cart (1)')).toBeVisible();
    await page.locator('button:has-text("Checkout")').first().click();

    // Quote drawer (server-computed bill).
    await expect(page.locator('#checkout-title')).toBeVisible();
    await expect(page.locator('text=Bill').first()).toBeVisible({ timeout: 15000 });

    const cashInput = page.locator('input[inputmode="decimal"]');
    await cashInput.fill('100000');

    await page.locator('button:has-text("Selesaikan Pembayaran")').click();

    // Receipt.
    await expect(page.locator('#receipt-title')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('button:has-text("Print Receipt")')).toBeVisible();

    const receiptText = await page.locator('.order-receipt-print').innerText();
    expect(receiptText).toMatch(/ORD-[A-Z0-9-]+-\d{4}/);
    expect(receiptText).toContain('Nasi Goreng Spesial');

    await page.locator('button:has-text("New Order")').click();
    await expect(page.locator('text=Cart (0)')).toBeVisible();
  });
});
