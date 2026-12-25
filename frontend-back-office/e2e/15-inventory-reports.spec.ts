import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 15 - Laporan Operasional Inventory (PRD-SR-REP-002).
 *
 * Seed E2E deterministik lewat tinker dengan sufiks unik per run:
 * - OUTLET-01: bahan utama (purchase, adjustment, manual/sale out, waste +
 *   reversal, semua bernilai) + bahan legacy_unvalued/NULL + bahan zero movement.
 * - OUTLET-02: satu bahan bernilai untuk verifikasi pindah cabang.
 *
 * Semua data unik per run sehingga aman dijalankan ulang; OUTLET-02 selalu
 * dikembalikan aktif di finally.
 */

test.describe.configure({ mode: 'serial', timeout: 180_000 });

const RUN = uniqueSuffix();
const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

const setOutlet2Active = (active: boolean): void => {
  tinker(`
    $outlet2 = \\App\\Models\\Outlet::where('code', 'OUTLET-02')->first();
    if ($outlet2) {
      $outlet2->update(['is_active' => ${active ? 'true' : 'false'}]);
    }
    echo 'ok';
  `);
};

interface E2ESeed {
  category_id: number;
  category_name: string;
  main_id: number;
  main_sku: string;
  main_name: string;
  legacy_sku: string;
  legacy_name: string;
  zero_sku: string;
  zero_name: string;
  outlet2_id: number;
  outlet2_sku: string;
  outlet2_name: string;
}

let seed: E2ESeed;

const seedInventoryReports = (): E2ESeed => {
  const script = `
    $run = '${RUN}';
    $category = \\App\\Models\\RawMaterialCategory::firstOrCreate(
      ['name' => 'E2E InvRep '.$run],
      ['description' => 'E2E laporan inventory'],
    );
    $outlet1 = \\App\\Models\\Outlet::where('code', 'OUTLET-01')->firstOrFail();
    $outlet2 = \\App\\Models\\Outlet::updateOrCreate(
      ['code' => 'OUTLET-02'],
      ['name' => 'Outlet Jakarta', 'timezone' => 'Asia/Jakarta', 'is_active' => true],
    );
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $now = now()->format('Y-m-d H:i:s');

    $makeMaterial = function (string $sku, string $name) use ($category) {
      return \\App\\Models\\RawMaterial::firstOrCreate(
        ['sku' => $sku],
        [
          'category_id' => $category->id,
          'name' => $name,
          'unit' => 'kg',
          'current_stock' => 0,
          'minimum_stock' => 0,
          'is_active' => true,
        ],
      );
    };

    $main = $makeMaterial('RM-E2E-REP-M-'.$run, 'Bahan Utama E2E '.$run);
    $legacy = $makeMaterial('RM-E2E-REP-L-'.$run, 'Bahan Legacy E2E '.$run);
    $zero = $makeMaterial('RM-E2E-REP-Z-'.$run, 'Bahan Zero E2E '.$run);
    $outlet2Material = $makeMaterial('RM-E2E-REP-B-'.$run, 'Bahan Cabang E2E '.$run);

    $setBalance = function ($outlet, $material, string $stock, string $wac, string $value) {
      \\App\\Models\\OutletIngredient::updateOrCreate(
        ['outlet_id' => $outlet->id, 'raw_material_id' => $material->id],
        [
          'stock_qty' => $stock,
          'minimum_stock' => '0.0000',
          'wac_unit_cost' => $wac,
          'inventory_value' => $value,
          'needs_cost_baseline' => false,
        ],
      );
    };

    $setBalance($outlet1, $main, '7.0000', '1000.0000', '7000.0000');
    $setBalance($outlet1, $legacy, '4.0000', '99999.0000', '99999.0000');
    $setBalance($outlet1, $zero, '0.0000', '0.0000', '0.0000');
    $setBalance($outlet2, $outlet2Material, '4.0000', '1000.0000', '4000.0000');

    $insertMovement = function (array $attributes) use ($admin, $now) {
      return \\Illuminate\\Support\\Facades\\DB::table('stock_movements')->insertGetId(array_merge([
        'raw_material_id' => null,
        'user_id' => $admin->id,
        'outlet_id' => null,
        'movement_type' => 'MANUAL_OUT',
        'quantity' => '0.0000',
        'qty_delta' => '0.0000',
        'balance_before' => '0.0000',
        'balance_after' => '0.0000',
        'reason' => 'E2E',
        'reference_id' => null,
        'cost_input_mode' => null,
        'gross_total_cost' => null,
        'discount_amount' => null,
        'allocated_extra_cost' => null,
        'net_total_cost' => null,
        'unit_cost_snapshot' => null,
        'wac_before' => null,
        'wac_after' => null,
        'value_before' => null,
        'value_delta' => null,
        'value_after' => null,
        'cost_source' => null,
        'reference_movement_id' => null,
        'created_at' => $now,
      ], $attributes));
    };

    $insertMovement([
      'raw_material_id' => $main->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'PURCHASE_IN',
      'quantity' => '10.0000',
      'qty_delta' => '10.0000',
      'balance_before' => '0.0000',
      'balance_after' => '10.0000',
      'reason' => 'Pembelian E2E '.$run,
      'reference_id' => 'REF-BUY-'.$run,
      'cost_input_mode' => 'total',
      'gross_total_cost' => '10000.00',
      'discount_amount' => '0.00',
      'allocated_extra_cost' => '0.00',
      'net_total_cost' => '10000.00',
      'unit_cost_snapshot' => '1000.0000',
      'wac_before' => '0.0000',
      'wac_after' => '1000.0000',
      'value_before' => '0.0000',
      'value_delta' => '10000.0000',
      'value_after' => '10000.0000',
      'cost_source' => 'purchase',
    ]);
    $insertMovement([
      'raw_material_id' => $main->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'MANUAL_ADJUST',
      'quantity' => '2.0000',
      'qty_delta' => '2.0000',
      'balance_before' => '10.0000',
      'balance_after' => '12.0000',
      'reason' => 'Penyesuaian E2E '.$run,
      'reference_id' => 'REF-ADJ-'.$run,
      'unit_cost_snapshot' => '1000.0000',
      'wac_before' => '1000.0000',
      'wac_after' => '1000.0000',
      'value_before' => '10000.0000',
      'value_delta' => '2000.0000',
      'value_after' => '12000.0000',
      'cost_source' => 'manual',
    ]);
    $insertMovement([
      'raw_material_id' => $main->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'MANUAL_OUT',
      'quantity' => '-2.0000',
      'qty_delta' => '-2.0000',
      'balance_before' => '12.0000',
      'balance_after' => '10.0000',
      'reason' => 'Keluar Manual E2E '.$run,
      'unit_cost_snapshot' => '1000.0000',
      'wac_before' => '1000.0000',
      'wac_after' => '1000.0000',
      'value_before' => '12000.0000',
      'value_delta' => '-2000.0000',
      'value_after' => '10000.0000',
      'cost_source' => 'wac',
    ]);
    $insertMovement([
      'raw_material_id' => $main->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'SALE_OUT',
      'quantity' => '-2.0000',
      'qty_delta' => '-2.0000',
      'balance_before' => '10.0000',
      'balance_after' => '8.0000',
      'reason' => 'Penjualan E2E '.$run,
      'unit_cost_snapshot' => '1000.0000',
      'wac_before' => '1000.0000',
      'wac_after' => '1000.0000',
      'value_before' => '10000.0000',
      'value_delta' => '-2000.0000',
      'value_after' => '8000.0000',
      'cost_source' => 'wac',
    ]);
    $insertMovement([
      'raw_material_id' => $main->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'WASTE_OUT',
      'quantity' => '-1.0000',
      'qty_delta' => '-1.0000',
      'balance_before' => '8.0000',
      'balance_after' => '7.0000',
      'reason' => 'Waste E2E '.$run,
      'unit_cost_snapshot' => '1000.0000',
      'wac_before' => '1000.0000',
      'wac_after' => '1000.0000',
      'value_before' => '8000.0000',
      'value_delta' => '-1000.0000',
      'value_after' => '7000.0000',
      'cost_source' => 'wac',
    ]);
    $wasteReversedId = $insertMovement([
      'raw_material_id' => $main->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'WASTE_OUT',
      'quantity' => '-3.0000',
      'qty_delta' => '-3.0000',
      'balance_before' => '7.0000',
      'balance_after' => '4.0000',
      'reason' => 'Waste Dikoreksi E2E '.$run,
      'unit_cost_snapshot' => '1000.0000',
      'wac_before' => '1000.0000',
      'wac_after' => '1000.0000',
      'value_before' => '7000.0000',
      'value_delta' => '-3000.0000',
      'value_after' => '4000.0000',
      'cost_source' => 'wac',
    ]);
    $insertMovement([
      'raw_material_id' => $main->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'REVERSAL',
      'quantity' => '3.0000',
      'qty_delta' => '3.0000',
      'balance_before' => '4.0000',
      'balance_after' => '7.0000',
      'reason' => 'Reversal Waste E2E '.$run,
      'reference_movement_id' => $wasteReversedId,
      'unit_cost_snapshot' => '1000.0000',
      'wac_before' => '1000.0000',
      'wac_after' => '1000.0000',
      'value_before' => '4000.0000',
      'value_delta' => '3000.0000',
      'value_after' => '7000.0000',
      'cost_source' => 'reversal',
    ]);

    // Bahan legacy: satu baris cost_source legacy_unvalued, satu SQL NULL.
    $insertMovement([
      'raw_material_id' => $legacy->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'PURCHASE_IN',
      'quantity' => '5.0000',
      'qty_delta' => '5.0000',
      'balance_before' => '0.0000',
      'balance_after' => '5.0000',
      'reason' => 'Legacy Masuk E2E '.$run,
      'cost_source' => 'legacy_unvalued',
      'cost_input_mode' => 'total',
      'gross_total_cost' => '10000.00',
      'net_total_cost' => '10000.00',
    ]);
    $insertMovement([
      'raw_material_id' => $legacy->id,
      'outlet_id' => $outlet1->id,
      'movement_type' => 'MANUAL_OUT',
      'quantity' => '-1.0000',
      'qty_delta' => '-1.0000',
      'balance_before' => '5.0000',
      'balance_after' => '4.0000',
      'reason' => 'Legacy Keluar E2E '.$run,
      'cost_source' => null,
    ]);

    // Cabang tujuan untuk uji multi-outlet.
    $insertMovement([
      'raw_material_id' => $outlet2Material->id,
      'outlet_id' => $outlet2->id,
      'movement_type' => 'PURCHASE_IN',
      'quantity' => '4.0000',
      'qty_delta' => '4.0000',
      'balance_before' => '0.0000',
      'balance_after' => '4.0000',
      'reason' => 'Pembelian Cabang E2E '.$run,
      'reference_id' => 'REF-BRANCH-'.$run,
      'cost_input_mode' => 'total',
      'gross_total_cost' => '4000.00',
      'net_total_cost' => '4000.00',
      'unit_cost_snapshot' => '1000.0000',
      'wac_before' => '0.0000',
      'wac_after' => '1000.0000',
      'value_before' => '0.0000',
      'value_delta' => '4000.0000',
      'value_after' => '4000.0000',
      'cost_source' => 'purchase',
    ]);

    echo json_encode([
      'category_id' => $category->id,
      'category_name' => $category->name,
      'main_id' => $main->id,
      'main_sku' => $main->sku,
      'main_name' => $main->name,
      'legacy_sku' => $legacy->sku,
      'legacy_name' => $legacy->name,
      'zero_sku' => $zero->sku,
      'zero_name' => $zero->name,
      'outlet2_id' => $outlet2->id,
      'outlet2_sku' => $outlet2Material->sku,
      'outlet2_name' => $outlet2Material->name,
    ]);
  `;

  const output = tinker(script);
  const jsonLine = output
    .split(/\r?\n/)
    .map((line) => line.trim())
    .reverse()
    .find((line) => line.startsWith('{') && line.endsWith('}'));
  if (!jsonLine) throw new Error(`Invalid seed output: ${output}`);
  return JSON.parse(jsonLine) as E2ESeed;
};

const localTodayMakassar = (): string =>
  new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Makassar',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(new Date());

const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null;

const findForbiddenKeys = (payload: unknown): string[] => {
  const forbidden = new Set([
    'unit_cost_snapshot',
    'gross_total_cost',
    'discount_amount',
    'allocated_extra_cost',
    'net_total_cost',
    'cost_source',
    'cost_input_mode',
    'opening_value',
    'closing_value',
    'net_waste_value',
    'gross_waste_value',
    'reversed_waste_value',
    'period_opening_value',
    'period_closing_value',
    'unvalued_movements_count',
    'has_legacy_unvalued',
    'is_unvalued',
  ]);
  const found = new Set<string>();

  const walk = (value: unknown): void => {
    if (Array.isArray(value)) {
      value.forEach(walk);
      return;
    }
    if (!isRecord(value)) return;

    for (const [key, child] of Object.entries(value)) {
      if (
        forbidden.has(key) ||
        key.startsWith('value_') ||
        key.startsWith('wac_') ||
        key.startsWith('cost_')
      ) {
        found.add(key);
      }
      walk(child);
    }
  };

  walk(payload);
  return [...found];
};

const bodyText = (page: Page): Promise<string> => page.locator('body').innerText();

const applyReportFilter = async (page: Page, selectLabel: string): Promise<void> => {
  const section = page.locator('section').filter({ has: page.getByLabel(selectLabel) });
  await section.getByRole('button', { name: 'Terapkan' }).click();
};

test.beforeAll(async () => {
  test.setTimeout(240_000);
  clearBackendCache();
  seed = seedInventoryReports();
});

test.beforeEach(() => {
  clearBackendCache();
});

test.afterEach(() => {
  clearBackendCache();
});

test.describe('Laporan Inventory - admin/manager & multi-outlet', () => {
  test('admin melihat 4 tab, filter, legacy unvalued/null, ekspor CSV, drill-down, dan detail movement', async ({
    page,
  }) => {
    await loginAs(page, 'admin');

    await expect(page.getByRole('link', { name: 'Laporan Inventory' })).toBeVisible();
    await page.goto('/reports/inventory', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/reports\/inventory\?tab=ringkasan/);
    await expect(page.locator('h1')).toContainText('Laporan Inventory');

    // Filter kategori unik: 3 bahan (utama, legacy, zero movement).
    await page.getByLabel('Filter kategori ringkasan').selectOption(String(seed.category_id));
    await applyReportFilter(page, 'Filter kategori ringkasan');
    await expect(page.locator('[data-testid="summary-row"]')).toHaveCount(3);
    await expect(
      page.locator('[data-testid="summary-row"]').filter({ hasText: seed.main_sku }),
    ).toBeVisible();

    // Banner legacy_unvalued + nilai null tampil em dash, bukan Rp 0 palsu.
    await expect(page.locator('[data-testid="legacy-unvalued-banner"]')).toContainText(
      '2 mutasi historis',
    );
    const legacyRow = page
      .locator('[data-testid="summary-row"]')
      .filter({ hasText: seed.legacy_sku });
    await expect(legacyRow).toBeVisible();
    const legacyCells = legacyRow.locator('td');
    await expect(legacyCells.nth(-2)).toHaveText('—');
    await expect(legacyCells.nth(-1)).toHaveText('—');
    await expect(legacyRow.locator('td[title="Belum bernilai"]')).toHaveCount(2);

    // only_with_movements menyembunyikan bahan zero-movement.
    await page.getByLabel('Hanya bahan bermutasi').check();
    await expect(page.locator('[data-testid="summary-row"]')).toHaveCount(2);
    await expect(
      page.locator('[data-testid="summary-row"]').filter({ hasText: seed.zero_sku }),
    ).toHaveCount(0);

    // Search SKU utama.
    const searchInput = page.getByLabel('Cari bahan ringkasan');
    await searchInput.fill(seed.main_sku);
    await searchInput.press('Enter');
    await expect(page.locator('[data-testid="summary-row"]')).toHaveCount(1);
    await expect(page.locator('[data-testid="summary-row"]').first()).toContainText(seed.main_name);

    // Rentang custom dipertahankan saat drill-down ke Kartu Stok.
    const today = localTodayMakassar();
    await page.getByRole('button', { name: 'Custom' }).click();
    const dateInputs = page.locator('input[type="date"]');
    await dateInputs.nth(0).fill(today);
    await dateInputs.nth(1).fill(today);
    await page.getByRole('button', { name: 'Terapkan' }).first().click();
    await expect(page.locator('[data-testid="summary-row"]').first()).toContainText(seed.main_name);

    // Download CSV memakai filename dari Content-Disposition.
    const downloadPromise = page.waitForEvent('download');
    await page.getByTestId('inventory-export-csv').click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toMatch(
      /^laporan-inventory-summary-OUTLET-01-\d{4}-\d{2}-\d{2}_\d{4}-\d{2}-\d{2}\.csv$/,
    );
    const csvPath = await download.path();
    if (csvPath) {
      const csv = readFileSync(csvPath, 'utf8');
      expect(csv).toContain('value_delta');
      expect(csv).toContain(seed.main_sku);
    }

    // Drill-down Ringkasan -> Kartu Stok.
    const summaryRow = page
      .locator('[data-testid="summary-row"]')
      .filter({ hasText: seed.main_sku });
    await summaryRow.getByRole('button').click();
    await expect(page).toHaveURL(
      new RegExp(`/reports/inventory\\?tab=kartu-stok&raw_material_id=${seed.main_id}`),
    );
    await expect(dateInputs.nth(0)).toHaveValue(today);
    const purchaseRow = page
      .locator('[data-testid="stock-card-row"]')
      .filter({ hasText: `Pembelian E2E ${RUN}` });
    await expect(purchaseRow).toBeVisible();
    await purchaseRow.click();
    const dialog = page.locator('[role="dialog"]');
    await expect(dialog).toContainText('Movement #');
    await expect(dialog).toContainText(`Pembelian E2E ${RUN}`);
    await expect(dialog).toContainText('Sumber biaya');
    await dialog.getByRole('button', { name: 'Close dialog' }).click();

    // Tab Opname & Penyesuaian.
    await page.locator('[data-tab="opname"]').click();
    await expect(page).toHaveURL(/tab=opname/);
    await expect(page.getByText(/Data disajikan per mutasi/)).toBeVisible();
    await page.getByLabel('Filter kategori opname').selectOption(String(seed.category_id));
    await applyReportFilter(page, 'Filter kategori opname');
    const adjustmentRow = page.locator('tr').filter({ hasText: `Penyesuaian E2E ${RUN}` });
    await expect(adjustmentRow).toBeVisible();
    await expect(adjustmentRow).toContainText('Surplus');

    // Tab Waste & Shrinkage + TrendChart + drill-down Top Waste Drivers.
    await page.locator('[data-tab="waste"]').click();
    await expect(page).toHaveURL(/tab=waste/);
    await page.getByLabel('Filter kategori waste').selectOption(String(seed.category_id));
    await applyReportFilter(page, 'Filter kategori waste');
    await expect(page.locator('[data-testid="trend-chart"]')).toBeVisible();
    await expect(page.locator('body')).toContainText('50.00%');

    const driverSection = page
      .locator('section')
      .filter({ has: page.getByRole('heading', { name: 'Top Waste Drivers' }) });
    await expect(driverSection).toContainText(seed.main_name);
    await driverSection.getByRole('button', { name: seed.main_name, exact: true }).click();
    await expect(page).toHaveURL(
      new RegExp(`/reports/inventory\\?tab=kartu-stok&raw_material_id=${seed.main_id}`),
    );
    await expect(page.locator('input[type="date"]').nth(0)).toHaveValue(today);
  });

  test('manager melihat nilai Rp pada Laporan Inventory', async ({ page }) => {
    await loginAs(page, 'manager');

    await expect(page.getByRole('link', { name: 'Laporan Inventory' })).toBeVisible();
    await page.goto('/reports/inventory?tab=waste', { waitUntil: 'networkidle' });
    await page.getByLabel('Filter kategori waste').selectOption(String(seed.category_id));
    await applyReportFilter(page, 'Filter kategori waste');

    await expect(page.getByText('Net Waste Value').first()).toBeVisible();
    await expect(page.locator('body')).toContainText('Rp 1.000');
  });

  test('pindah cabang lewat OutletSwitcher mempertahankan tab aktif; admin audit outlet nonaktif', async ({
    page,
  }) => {
    try {
      await loginAs(page, 'admin');
      await page.goto('/reports/inventory?tab=ringkasan', { waitUntil: 'networkidle' });
      await page.getByLabel('Filter kategori ringkasan').selectOption(String(seed.category_id));
      await applyReportFilter(page, 'Filter kategori ringkasan');
      await expect(
        page.locator('[data-testid="summary-row"]').filter({ hasText: seed.main_sku }),
      ).toBeVisible();

      const switcher = page.getByLabel('Pilih outlet');
      await expect(switcher).toBeVisible({ timeout: 10000 });
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle', timeout: 15000 }).catch(() => undefined),
        switcher.selectOption({ label: 'OUTLET-02 — Outlet Jakarta' }),
      ]);
      await page.waitForLoadState('networkidle');

      await expect(page).toHaveURL(/\/reports\/inventory\?tab=ringkasan/);
      await expect(page.getByTestId('inventory-active-outlet')).toContainText('OUTLET-02');

      await page.getByLabel('Filter kategori ringkasan').selectOption(String(seed.category_id));
      await applyReportFilter(page, 'Filter kategori ringkasan');
      await expect(
        page.locator('[data-testid="summary-row"]').filter({ hasText: seed.outlet2_sku }),
      ).toBeVisible();
      await expect(
        page.locator('[data-testid="summary-row"]').filter({ hasText: seed.main_sku }),
      ).toHaveCount(0);

      // Outlet nonaktif: admin tetap bisa membaca audit dan mengekspor.
      setOutlet2Active(false);
      await page.reload({ waitUntil: 'networkidle' });
      await expect(page.getByTestId('inventory-outlet-inactive-notice')).toBeVisible();
      await expect(page.getByTestId('inventory-active-outlet')).toContainText('Nonaktif');

      const searchInput = page.getByLabel('Cari bahan ringkasan');
      await searchInput.fill(seed.outlet2_sku);
      await searchInput.press('Enter');
      await expect(
        page.locator('[data-testid="summary-row"]').filter({ hasText: seed.outlet2_sku }),
      ).toBeVisible();

      const auditDownload = page.waitForEvent('download');
      await page.getByTestId('inventory-export-csv').click();
      expect((await auditDownload).suggestedFilename()).toContain(
        'laporan-inventory-summary-OUTLET-02-',
      );
    } finally {
      setOutlet2Active(true);
    }
  });
});

test.describe('Laporan Inventory - inventory Qty-only anti-leak', () => {
  test('menu inventory tersedia, /reports finansial tersembunyi, dan 4 tab bebas field biaya', async ({
    page,
  }) => {
    await loginAs(page, 'inventory');

    await expect(page.getByRole('link', { name: 'Laporan Inventory' })).toBeVisible();
    await expect(page.locator('a[href="/reports"]')).toHaveCount(0);
    await page.goto('/reports', { waitUntil: 'networkidle' });
    await expect(page).toHaveURL(/\/dashboard/, { timeout: 15000 });

    const bodies: unknown[] = [];

    const summaryPromise = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith('/backoffice/reports/inventory/summary') &&
        r.request().method() === 'GET',
    );
    await page.goto('/reports/inventory?tab=ringkasan', { waitUntil: 'domcontentloaded' });
    bodies.push(await (await summaryPromise).json());
    await expect(page.locator('[data-testid="summary-row"]').first()).toBeVisible();
    expect(await bodyText(page)).not.toContain('Rp');
    expect(await bodyText(page)).not.toContain('cost_source');
    await expect(page.locator('[data-testid="legacy-unvalued-banner"]')).toHaveCount(0);

    const adjustmentsPromise = page.waitForResponse(
      (r) => new URL(r.url()).pathname.endsWith('/backoffice/reports/inventory/adjustments'),
    );
    await page.locator('[data-tab="opname"]').click();
    bodies.push(await (await adjustmentsPromise).json());
    await expect(page.locator('body')).not.toContainText('Rp');
    await expect(page.locator('[data-testid="legacy-unvalued-banner"]')).toHaveCount(0);

    const wastePromise = page.waitForResponse(
      (r) => new URL(r.url()).pathname.endsWith('/backoffice/reports/inventory/waste'),
    );
    await page.locator('[data-tab="waste"]').click();
    bodies.push(await (await wastePromise).json());
    await expect(page.locator('[data-testid="trend-chart"]')).toBeVisible();
    await expect(page.locator('body')).not.toContainText('Rp');
    await expect(page.locator('[data-testid="legacy-unvalued-banner"]')).toHaveCount(0);

    const stockCardPromise = page.waitForResponse(
      (r) => new URL(r.url()).pathname.endsWith('/backoffice/reports/inventory/stock-card'),
    );
    await page.locator('[data-tab="kartu-stok"]').click();
    await expect(page).toHaveURL(/tab=kartu-stok/);
    const materialSelect = page.getByLabel('Pilih bahan kartu stok');
    await expect(async () => {
      expect(await materialSelect.locator('option').count()).toBeGreaterThan(1);
    }).toPass({ timeout: 15000 });
    await materialSelect.selectOption(String(seed.main_id));
    bodies.push(await (await stockCardPromise).json());
    const purchaseRow = page
      .locator('[data-testid="stock-card-row"]')
      .filter({ hasText: `Pembelian E2E ${RUN}` });
    await expect(purchaseRow).toBeVisible();
    await expect(page.locator('body')).not.toContainText('Rp');

    await purchaseRow.click();
    const dialog = page.locator('[role="dialog"]');
    await expect(dialog).toContainText('Movement #');
    await expect(dialog).not.toContainText('Sumber biaya');
    await expect(dialog).not.toContainText('WAC');
    await dialog.getByRole('button', { name: 'Close dialog' }).click();

    for (const body of bodies) {
      expect(findForbiddenKeys(body)).toEqual([]);
    }

    // CSV inventory juga qty-only, tanpa kolom biaya.
    const summaryAgain = page.waitForResponse(
      (r) => new URL(r.url()).pathname.endsWith('/backoffice/reports/inventory/summary'),
    );
    await page.locator('[data-tab="ringkasan"]').click();
    await summaryAgain;
    const downloadPromise = page.waitForEvent('download');
    await page.getByTestId('inventory-export-csv').click();
    const download = await downloadPromise;
    const csvPath = await download.path();
    if (csvPath) {
      const header = readFileSync(csvPath, 'utf8').replace(/^\uFEFF/, '').split(/\r?\n/)[0] ?? '';
      expect(header).not.toContain('value_delta');
      expect(header).not.toContain('unit_cost_snapshot');
      expect(header).not.toContain('cost_source');
    }
  });
});
