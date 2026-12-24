import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs } from './helpers/session';

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): void => {
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, stdio: ['pipe', 'ignore', 'ignore'] },
  );
};

const setupSecondOutlet = (): void => {
  tinker(`
    $outlet2 = \\App\\Models\\Outlet::updateOrCreate(
      ['code' => 'OUTLET-02'],
      ['name' => 'Outlet Jakarta', 'timezone' => 'Asia/Jakarta', 'is_active' => true],
    );
    foreach ([
      \\App\\Models\\OutletCatalogSetting::class,
      \\App\\Models\\OutletReconciliationSetting::class,
      \\App\\Models\\OutletPaymentSetting::class,
      \\App\\Models\\OutletDiningSetting::class,
    ] as $model) {
      $model::query()->firstOrCreate(['outlet_id' => $outlet2->id]);
    }
    \\App\\Models\\OutletCatalogSetting::query()
      ->where('outlet_id', $outlet2->id)
      ->update(['target_food_cost_percent' => '40.00']);
    echo 'ok';
  `);
};

const setSecondOutletActive = (active: boolean): void => {
  tinker(`
    $outlet2 = \\App\\Models\\Outlet::where('code', 'OUTLET-02')->first();
    if ($outlet2) {
      $outlet2->update(['is_active' => ${active ? 'true' : 'false'}]);
      \\App\\Models\\OutletCatalogSetting::query()
        ->where('outlet_id', $outlet2->id)
        ->update(['target_food_cost_percent' => '35.00']);
    }
    echo 'ok';
  `);
};

test.describe('Pengaturan Outlet terpadu (Back Office)', () => {
  test.afterEach(() => {
    clearBackendCache();
  });

  test('admin bisa berpindah tab kanonik dan form dibuat per outlet; outlet nonaktif read-only', async ({ page }) => {
    setupSecondOutlet();

    try {
      await loginAs(page, 'admin');

      const sidebarLink = page.getByRole('link', { name: 'Pengaturan Outlet' });
      await expect(sidebarLink).toBeVisible();

      await page.goto('/settings/outlet', { waitUntil: 'networkidle' });
      await expect(page).toHaveURL(/\/settings\/outlet\?tab=katalog/);

      const catalogForm = page.locator('[data-testid="catalog-settings-form"]');
      await expect(catalogForm).toBeVisible();
      await expect(catalogForm.locator('#food-cost-target')).toHaveValue('35', { timeout: 15000 });
      await expect(catalogForm.getByRole('button', { name: 'Simpan target' })).toBeVisible();
      await expect(page.locator('[data-testid="outlet-settings-notes"]')).toContainText('Sales Channels');

      await page.locator('[data-tab="pembayaran"]').click();
      await expect(page).toHaveURL(/tab=pembayaran/);
      await expect(page.locator('[data-testid="payment-settings-form"]')).toBeVisible();

      await page.locator('[data-tab="dining"]').click();
      await expect(page).toHaveURL(/tab=dining/);
      await expect(page.locator('[data-testid="dining-settings-form"]')).toBeVisible();

      // Pindah ke OUTLET-02: halaman reload dan form mengambil nilai outlet tersebut.
      const switcher = page.getByLabel('Pilih outlet');
      await expect(switcher).toBeVisible({ timeout: 10000 });
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle', timeout: 15000 }).catch(() => undefined),
        switcher.selectOption('OUTLET-02 — Outlet Jakarta'),
      ]);
      await page.waitForLoadState('networkidle');

      await page.goto('/settings/outlet?tab=katalog', { waitUntil: 'networkidle' });
      await expect(page.locator('#food-cost-target')).toHaveValue('40', { timeout: 15000 });

      // Outlet nonaktif: admin masih boleh GET, tetapi form dipaksa read-only.
      setSecondOutletActive(false);
      await page.reload({ waitUntil: 'networkidle' });

      await expect(page.locator('[data-testid="outlet-inactive-banner"]')).toBeVisible({ timeout: 15000 });
      await expect(page.locator('#food-cost-target')).toBeDisabled();
      await expect(page.getByRole('button', { name: 'Simpan target' })).toHaveCount(0);
    } finally {
      setSecondOutletActive(true);
    }
  });

  test('manager hanya bisa membaca semua tab pengaturan outlet', async ({ page }) => {
    await loginAs(page, 'manager');

    await expect(page.getByRole('link', { name: 'Pengaturan Outlet' })).toBeVisible();

    await page.goto('/settings/outlet?tab=pembayaran', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/settings\/outlet\?tab=pembayaran/);

    const paymentForm = page.locator('[data-testid="payment-settings-form"]');
    await expect(paymentForm).toBeVisible();
    await expect(paymentForm.locator('#payment-rounding-mode')).toBeDisabled();
    await expect(paymentForm.getByRole('button', { name: 'Simpan Pengaturan' })).toHaveCount(0);
    await expect(paymentForm.getByText('Hanya admin dapat mengubah.')).toBeVisible();

    await page.locator('[data-tab="dining"]').click();
    await expect(page).toHaveURL(/tab=dining/);
    await expect(page.locator('#dining-enforce-stock-soft-check')).toBeDisabled();
  });

  test('inventory tidak melihat menu dan dialihkan dari halaman Pengaturan Outlet', async ({ page }) => {
    await loginAs(page, 'inventory');

    await expect(page.getByRole('link', { name: 'Pengaturan Outlet' })).toHaveCount(0);

    await page.goto('/settings/outlet?tab=katalog', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/dashboard/, { timeout: 15000 });
    await expect(page.locator('[data-testid="catalog-settings-form"]')).toHaveCount(0);
  });
});
