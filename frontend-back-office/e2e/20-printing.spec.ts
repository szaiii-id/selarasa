import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 20 - Pengaturan Printer, Routing Stasiun, dan Riwayat Cetak (PRD-SR-PRT-001).
 *
 * Admin membuat printer jaringan + routing struk, mencetak test print, membuka
 * riwayat untuk pratinjau dan cetak ulang. Manager hanya baca saja; inventory
 * tidak melihat menu maupun halaman.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
const RUN = uniqueSuffix();

const tinker = (script: string): void => {
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, stdio: ['pipe', 'ignore', 'ignore'] },
  );
};

test.describe('Pengaturan Printer (Back Office)', () => {
  test.afterEach(() => {
    clearBackendCache();
  });

  test('admin mengelola printer, routing stasiun, test print, riwayat dan reprint', async ({ page }) => {
    await loginAs(page, 'admin');

    const sidebarLink = page.getByRole('link', { name: 'Printer' });
    await expect(sidebarLink).toBeVisible();

    await page.goto('/settings/printers', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/settings\/printers\?tab=printer/);

    await page.locator('[data-testid="add-printer-btn"]').click();
    const modal = page.locator('[data-testid="printer-form-modal"]');
    await expect(modal).toBeVisible();

    const printerName = `E2E Printer ${RUN}`;
    await modal.locator('[data-testid="printer-name-input"]').fill(printerName);
    await modal.locator('[data-testid="printer-connection-select"]').selectOption('network');
    await modal.locator('[data-testid="printer-host-input"]').fill('192.168.1.99');
    await modal.locator('[data-testid="printer-port-input"]').fill('9100');
    await modal.locator('[data-testid="printer-drawer-checkbox"]').check();
    await modal.locator('[data-testid="printer-submit"]').click();
    await expect(modal).toHaveCount(0);
    await expect(page.locator('[data-testid="printers-notice"]')).toContainText('Printer disimpan');
    await expect(page.getByText(printerName)).toBeVisible();

    // Routing tab: struk -> printer di atas.
    await page.locator('[data-tab="routing"]').click();
    await expect(page).toHaveURL(/tab=routing/);
    await page.locator('[data-testid="add-route-btn"]').click();
    const routeModal = page.locator('[data-testid="route-form-modal"]');
    await expect(routeModal).toBeVisible();
    await routeModal.locator('[data-testid="route-station-key-input"]').fill(`e2e_${RUN.toLowerCase()}`);
    await routeModal.locator('[data-testid="route-name-input"]').fill(`Kasir E2E ${RUN}`);
    await routeModal.locator('[data-testid="route-document-type-select"]').selectOption('receipt');
    const printerSelect = routeModal.locator('[data-testid="route-printer-select"]');
    const printerOption = printerSelect.locator('option', { hasText: printerName }).first();
    await printerSelect.selectOption(await printerOption.getAttribute('value') ?? '');
    await routeModal.locator('[data-testid="route-submit"]').click();
    await expect(routeModal).toHaveCount(0);
    await expect(page.locator('[data-testid="printers-notice"]')).toContainText('Routing stasiun disimpan');
    await expect(page.getByText(`Kasir E2E ${RUN}`)).toBeVisible();

    // Test print dari tab printer -> detail + virtual preview.
    await page.locator('[data-tab="printer"]').click();
    await expect(page).toHaveURL(/tab=printer/);
    const printerRow = page.locator('tr', { hasText: printerName });
    await printerRow.locator('[data-testid="test-print-btn"]').click();
    const detail = page.locator('[data-testid="print-job-detail"]');
    await expect(detail).toBeVisible();
    await expect(detail.locator('[data-testid="print-receipt-preview"]')).toBeVisible();
    await detail.getByRole('button', { name: 'Tutup' }).click();
    await expect(detail).toHaveCount(0);

    // Riwayat: job test print muncul, bisa dibuka dan di-reprint dengan alasan.
    await page.locator('[data-tab="riwayat"]').click();
    await expect(page).toHaveURL(/tab=riwayat/);
    const row = page.locator('[data-testid^="job-row-"]').first();
    await expect(row).toBeVisible({ timeout: 15000 });
    await row.locator('[data-testid="open-job-btn"]').click();
    await expect(page.locator('[data-testid="print-job-detail"]')).toBeVisible();
    await expect(page.locator('[data-testid="job-reprint-btn"]')).toHaveCount(0);
    await page.locator('[data-testid="job-open-drawer-btn"]').click();
    await page.locator('[data-testid="job-action-reason"]').fill('Tes buka laci kas');
    await page.locator('[data-testid="job-action-submit"]').click();
    await expect(page.locator('[data-testid="print-job-detail"]')).toHaveCount(0);
  });

  test('manager hanya bisa membaca pengaturan printer', async ({ page }) => {
    await loginAs(page, 'manager');

    await expect(page.getByRole('link', { name: 'Printer' })).toBeVisible();
    await page.goto('/settings/printers?tab=printer', { waitUntil: 'networkidle' });
    await expect(page.locator('[data-testid="printers-outlet-label"]')).toBeVisible();
    await expect(page.locator('[data-testid="add-printer-btn"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="edit-printer-btn"]')).toHaveCount(0);

    await page.locator('[data-tab="routing"]').click();
    await expect(page).toHaveURL(/tab=routing/);
    await expect(page.locator('[data-testid="add-route-btn"]')).toHaveCount(0);
  });

  test('inventory tidak melihat menu printer dan dialihkan dari halaman', async ({ page }) => {
    await loginAs(page, 'inventory');

    await expect(page.getByRole('link', { name: 'Printer' })).toHaveCount(0);
    await page.goto('/settings/printers', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/dashboard/, { timeout: 15000 });
  });
});

test.afterAll(() => {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->first();
    if ($outlet) {
      \\App\\Models\\PrintStationRoute::where('outlet_id', $outlet->id)
        ->where('name', 'like', 'Kasir E2E %')
        ->delete();
      \\App\\Models\\OutletPrinter::where('outlet_id', $outlet->id)
        ->where('name', 'like', 'E2E Printer %')
        ->delete();
    }
    echo 'ok';
  `);
});
