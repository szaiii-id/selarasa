// e2e/13-catalog-images.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

/**
 * Katalog POS visual (PRD-SR-CAT-001):
 * - 5 produk demo menampilkan gambar lokal 4:3 yang benar-benar ter-load.
 * - Fallback placeholder tampil saat gambar 404 dan kartu tetap bisa diklik.
 * - Viewport tablet 1280x720 tetap menampilkan 2 baris penuh kartu menu.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

test.use({ viewport: { width: 1280, height: 720 }, serviceWorkers: 'block' });

const clearBackendCache = (): void => {
  execSync(`docker exec ${backendContainer} php artisan cache:clear`, { stdio: 'ignore' });
};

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

const openDineInCatalog = async (page: Page): Promise<void> => {
  await page.selectOption('#pos-channel', { label: 'Dine In' });
  await expect(page.locator('[data-testid="product-card"]').first()).toBeVisible({
    timeout: 15000,
  });
};

test.describe('Katalog POS: gambar produk 4:3', () => {
  test.beforeEach(() => {
    clearBackendCache();
  });

  test('memuat 5 gambar demo 4:3 dan menampilkan dua baris penuh di 1280x720', async ({
    page,
  }) => {
    await loginAs(page, 'cashier');
    await ensureShift(page);
    await openDineInCatalog(page);

    const demoProducts = [
      'Nasi Goreng Spesial',
      'Kopi Susu',
      'Es Teh Manis',
      'Keripik Singkong',
      'Air Mineral',
    ];

    for (const name of demoProducts) {
      const card = page.locator('[data-testid="product-card"]', { hasText: name }).first();
      await expect(card).toBeVisible();
      await expect(card.locator('[data-testid="product-image"]')).toHaveAttribute('loading', 'lazy');

      await expect
        .poll(
          async () =>
            card.locator('[data-testid="product-image"]').evaluate((element) => {
              const image = element as HTMLImageElement;
              return image.complete && image.naturalWidth > 0 ? image.naturalWidth : 0;
            }),
          { timeout: 15000 },
        )
        .toBe(800);

      const ratio = await card
        .locator('[data-testid="product-image"]')
        .evaluate((element) => {
          const image = element as HTMLImageElement;
          return image.naturalWidth / image.naturalHeight;
        });
      const frame = await card.locator('[data-testid="product-image-frame"]').boundingBox();

      expect(ratio).toBeCloseTo(4 / 3, 2);
      expect(frame).not.toBeNull();
      if (frame !== null) {
        expect(frame.width / frame.height).toBeCloseTo(4 / 3, 2);
      }
    }

    const cards = page.locator('[data-testid="product-card"]');
    await expect(cards).toHaveCount(5);

    for (let index = 0; index < 5; index += 1) {
      const box = await cards.nth(index).boundingBox();
      expect(box).not.toBeNull();
      if (box !== null) {
        expect(box.y + box.height).toBeLessThanOrEqual(720);
      }
    }
  });

  test('menampilkan fallback saat gambar 404 dan kartu tetap bisa ditambahkan ke keranjang', async ({
    page,
  }) => {
    await page.route('**/storage/products/es-teh-manis.jpg', (route) =>
      route.fulfill({ status: 404, contentType: 'text/plain', body: 'not found' }),
    );

    await loginAs(page, 'cashier');
    await ensureShift(page);
    await openDineInCatalog(page);

    const card = page.locator('[data-testid="product-card"]', { hasText: 'Es Teh Manis' }).first();

    await expect(card).toBeVisible();
    await expect(card.locator('[data-testid="product-image-fallback"]')).toBeVisible();
    await expect(card.locator('[data-testid="product-image"]')).toHaveCount(0);

    await card.click();

    await expect(page.locator('text=Cart (1)')).toBeVisible();
    await expect(page.locator('text=Es Teh Manis').last()).toBeVisible();
  });
});
