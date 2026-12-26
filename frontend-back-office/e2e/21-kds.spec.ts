import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 21 - Pengaturan KDS (PRD-SR-KDS-001 v1.1).
 *
 * Admin membuat stasiun Kitchen, menyimpan routing kategori, lalu
 * menonaktifkan stasiun yang masih dipakai routing (konfirmasi lepas routing).
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
const RUN = uniqueSuffix();
const RUN_LOWER = RUN.toLowerCase();
const STATION_CODE = `e2e-kds-${RUN_LOWER}`;
const STATION_NAME = `Dapur E2E ${RUN}`;
const CATEGORY_NAME = `KDS E2E Cat ${RUN}`;
const CATEGORY_SLUG = `kds-e2e-cat-${RUN_LOWER}`;

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

const setupFixtures = (): void => {
  const output = tinker(`
    $category = \\App\\Models\\ProductCategory::withTrashed()->firstOrCreate(
      ['slug' => '${CATEGORY_SLUG}'],
      ['name' => '${CATEGORY_NAME}', 'parent_id' => null, 'sort_order' => 99, 'is_active' => true],
    );
    if ($category->trashed()) { $category->restore(); }
    echo 'ok';
  `);

  if (!output.includes('ok')) {
    throw new Error(`setupFixtures failed: ${output}`);
  }
};

test.describe('Pengaturan KDS (Back Office)', () => {
  test.afterEach(() => {
    clearBackendCache();
  });

  test.beforeAll(() => {
    setupFixtures();
  });

  test('admin membuat stasiun, menyimpan routing, dan menonaktifkan stasiun dengan lepas routing', async ({ page }) => {
    await loginAs(page, 'admin');

    const sidebarLink = page.getByRole('link', { name: 'KDS' });
    await expect(sidebarLink).toBeVisible();

    await page.goto('/settings/kds', { waitUntil: 'networkidle' });
    await expect(page.locator('[data-testid="kds-outlet-label"]')).toBeVisible();
    await expect(page.locator('[data-testid="kds-stations-section"]')).toBeVisible();

    await page.locator('[data-testid="add-kds-station-btn"]').click();
    const modal = page.locator('[data-testid="kds-station-form-modal"]');
    await expect(modal).toBeVisible();

    await modal.locator('[data-testid="kds-station-code-input"]').fill(STATION_CODE);
    await modal.locator('[data-testid="kds-station-name-input"]').fill(STATION_NAME);
    await modal.locator('[data-testid="kds-station-role-select"]').selectOption('kitchen');
    await modal.locator('[data-testid="kds-station-submit"]').click();
    await expect(modal).toHaveCount(0);
    await expect(page.locator('[data-testid="kds-settings-notice"]')).toContainText('disimpan');

    const stationRow = page
      .locator('[data-testid^="kds-station-row-"]')
      .filter({ hasText: STATION_NAME });
    await expect(stationRow).toBeVisible();
    await expect(stationRow).toContainText(STATION_CODE);

    // Routing override: kategori -> stasiun baru.
    await page.locator('[data-testid="kds-add-route-btn"]').click();
    const routeRow = page.locator('[data-testid="kds-route-row"]').first();
    const targetSelect = routeRow.locator('[data-testid="kds-route-target-select"]');
    const categoryOption = targetSelect.locator('option', { hasText: CATEGORY_NAME }).first();
    await targetSelect.selectOption((await categoryOption.getAttribute('value')) ?? '');
    const stationSelect = routeRow.locator('[data-testid="kds-route-station-select"]');
    const stationOption = stationSelect.locator('option', { hasText: STATION_NAME }).first();
    await stationSelect.selectOption((await stationOption.getAttribute('value')) ?? '');
    await page.locator('[data-testid="kds-save-routes-btn"]').click();
    await expect(page.locator('[data-testid="kds-settings-notice"]')).toContainText(
      'Routing KDS disimpan',
    );

    // Nonaktifkan: backend menolak karena masih dipakai route, UI menawarkan lepas.
    await stationRow.locator('[data-testid="delete-kds-station-btn"]').click();
    const firstDialog = page
      .locator('[role="dialog"]')
      .filter({ hasText: 'Nonaktifkan Stasiun KDS?' });
    await expect(firstDialog).toBeVisible();
    await firstDialog.getByRole('button', { name: 'Nonaktifkan', exact: true }).click();

    const detachDialog = page
      .locator('[role="dialog"]')
      .filter({ hasText: 'Stasiun Masih Dipakai Routing' });
    await expect(detachDialog).toBeVisible({ timeout: 15000 });
    await detachDialog
      .getByRole('button', { name: 'Nonaktifkan & Lepaskan', exact: true })
      .click();

    await expect(page.locator('[data-testid="kds-settings-notice"]')).toContainText(
      'routing terkait dilepas',
    );
    await expect(stationRow).toContainText('Nonaktif');
  });

  test('inventory tidak melihat menu KDS dan dialihkan dari halaman', async ({ page }) => {
    await loginAs(page, 'inventory');

    await expect(page.getByRole('link', { name: 'KDS' })).toHaveCount(0);
    await page.goto('/settings/kds', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/dashboard/, { timeout: 15000 });
  });

  test.afterAll(() => {
    try {
      tinker(`
        $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->first();
        if ($outlet) {
          $stationIds = \\App\\Models\\KdsStation::query()
            ->where('outlet_id', $outlet->id)
            ->where('code', 'like', 'e2e-kds-${RUN_LOWER}%')
            ->pluck('id');
          if ($stationIds->isNotEmpty()) {
            \\App\\Models\\KdsStationRoute::query()->whereIn('station_id', $stationIds)->delete();
            \\App\\Models\\KdsStation::query()->whereIn('id', $stationIds)->delete();
          }
        }
        $category = \\App\\Models\\ProductCategory::withTrashed()
          ->where('slug', '${CATEGORY_SLUG}')
          ->first();
        if ($category) {
          \\App\\Models\\KdsStationRoute::query()->where('category_id', $category->id)->delete();
          $category->forceDelete();
        }
        echo 'ok';
      `);
    } catch {
      // Cleanup best-effort.
    }
  });
});
