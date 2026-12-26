import { expect, test } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 19 - Stock transfers in-transit + timezone-aware consolidated reports.
 *
 * Admin creates a draft transfer from OUTLET-01 to OUTLET-02, dispatches it,
 * checks the consolidated stock/sales tabs, switches to the destination outlet
 * to receive with a shortage, and verifies the event timeline. Inventory role
 * gets qty-only views without Rupiah valuation.
 */
test.describe.configure({ mode: 'serial', timeout: 180_000 });

function prepareTransferFixtures(): { outlet2Id: string; sku: string; materialName: string } {
  const suffix = uniqueSuffix();
  const sku = `RM-E2E-TRF-${suffix}`;
  const materialName = `Bahan Transfer E2E ${suffix}`;
  const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
  const script = `
$outlet1 = \\App\\Models\\Outlet::where('code','OUTLET-01')->firstOrFail();
$outlet2 = \\App\\Models\\Outlet::firstOrCreate(['code'=>'OUTLET-02'], ['name'=>'Outlet Jakarta','timezone'=>'Asia/Jakarta','is_active'=>true]);
$outlet2->update(['is_active'=>true]);
foreach ([\\App\\Models\\OutletCatalogSetting::class,\\App\\Models\\OutletReconciliationSetting::class,\\App\\Models\\OutletPaymentSetting::class,\\App\\Models\\OutletDiningSetting::class] as $m) { $m::query()->firstOrCreate(['outlet_id'=>$outlet2->id]); }
foreach (\\App\\Models\\SalesChannel::where('is_active',true)->get() as $ch) { \\App\\Models\\OutletSalesChannel::query()->firstOrCreate(['outlet_id'=>$outlet2->id,'sales_channel_id'=>$ch->id], ['is_active'=>true,'tax_rate_percent'=>'0.00','service_charge_rate_percent'=>'0.00','commission_percent'=>'0.00','version'=>0]); }
$unit = \\App\\Models\\Unit::firstOrCreate(['code'=>'G'], ['name'=>'Gram','dimension'=>'mass']);
$category = \\App\\Models\\RawMaterialCategory::firstOrCreate(['name'=>'Transfer E2E']);
$material = \\App\\Models\\RawMaterial::firstOrCreate(
  ['sku'=>'${sku}'],
  ['category_id'=>$category->id,'name'=>'${materialName}','unit'=>'g','base_unit_id'=>$unit->id,'current_stock'=>10,'minimum_stock'=>0,'is_active'=>true]
);
$material->update(['is_active'=>true,'deleted_at'=>null]);
\\App\\Models\\OutletIngredient::updateOrCreate(
  ['outlet_id'=>$outlet1->id,'raw_material_id'=>$material->id],
  ['stock_qty'=>'10','minimum_stock'=>'0','wac_unit_cost'=>'1000','inventory_value'=>'10000','needs_cost_baseline'=>false]
);
echo 'FIXTURE|'.$outlet2->id.'|'.$material->sku.'|'.$material->name;
`;
  const output = execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    {
      input: script,
      encoding: 'utf8',
      stdio: ['pipe', 'pipe', 'pipe'],
    },
  );
  const fixtureLine = output
    .split(/\r?\n/)
    .map((line) => line.trim())
    .reverse()
    .find((line) => line.startsWith('FIXTURE|'));

  if (!fixtureLine) {
    throw new Error(`Unable to create transfer fixtures from tinker output: ${output}`);
  }

  const [, outlet2Id, materialSku, resolvedName] = fixtureLine.split('|');
  if (!outlet2Id || !materialSku || !resolvedName) {
    throw new Error(`Malformed fixture line: ${fixtureLine}`);
  }

  return { outlet2Id, sku: materialSku, materialName: resolvedName };
}

test('admin dispatches and receives a stock transfer, and opens consolidated reports', async ({
  page,
}) => {
  const fixture = prepareTransferFixtures();
  clearBackendCache();
  await loginAs(page, 'admin');

  await page.goto('/inventory/transfers', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { name: 'Transfer Stok' })).toBeVisible({
    timeout: 15000,
  });

  await page.getByTestId('open-transfer-create').click();
  const panel = page.getByTestId('transfer-create-panel');
  await expect(panel).toBeVisible();
  await page.getByLabel('Outlet tujuan').selectOption(fixture.outlet2Id);

  const combobox = page.getByRole('combobox', { name: 'Pilih bahan baris 1' });
  await combobox.click();
  await combobox.fill(fixture.sku);
  await expect(page.getByRole('option', { name: new RegExp(fixture.sku) })).toBeVisible({
    timeout: 15000,
  });
  await page.getByRole('option', { name: new RegExp(fixture.sku) }).click();
  await page.getByLabel('Jumlah kirim baris 1').fill('4');

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/inventory/transfers') &&
      r.request().method() === 'POST',
  );
  await page.getByRole('button', { name: 'Simpan Draft Transfer' }).click();
  expect((await createResponse).status()).toBe(201);
  await page.waitForURL(/\/inventory\/transfers\/\d+/, { timeout: 15000 });
  const transferUrl = new URL(page.url()).pathname;
  const transferNumber = (await page.locator('h1').first().innerText()).trim();

  const dispatchResponse = page.waitForResponse(
    (r) =>
      /\/backoffice\/inventory\/transfers\/\d+\/dispatch$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'POST',
  );
  await page.getByTestId('transfer-dispatch').click();
  expect((await dispatchResponse).status()).toBe(200);
  await expect(page.getByTestId('transfer-status')).toContainText('Dalam Perjalanan');

  // Consolidated reports: stock tab shows active in-transit + company inventory value.
  await page.goto('/reports/consolidated?tab=stok', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { name: 'Laporan Konsolidasi' })).toBeVisible({
    timeout: 15000,
  });
  await expect(page.getByTestId('total-company-inventory-value')).toBeVisible();
  await expect(page.getByTestId('consolidated-active-transfers')).toContainText(transferNumber);
  await expect(page.getByTestId('outlet-timezone-badge').first()).toBeVisible();

  const salesResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/reports/consolidated/sales') &&
      r.request().method() === 'GET',
  );
  await page.locator('[data-tab="sales"]').click();
  expect((await salesResponse).status()).toBe(200);
  await expect(page.getByTestId('consolidated-sales-summary')).toContainText('AOV Total');

  // Back to the transfer: switch to destination outlet and receive with shortage.
  await page.goto(transferUrl, { waitUntil: 'networkidle' });
  await expect(page.getByTestId('transfer-outlet-mismatch')).toBeVisible({ timeout: 15000 });
  await page.getByTestId('transfer-switch-outlet').click();
  await expect(page.getByTestId('transfer-receive-panel')).toBeVisible({ timeout: 15000 });

  await page
    .getByLabel(`Jumlah diterima ${fixture.materialName}`)
    .fill('3');
  await expect(page.locator('[data-testid^="shortage-preview-"]').first()).toContainText('1');
  await page.getByLabel(`Alasan selisih ${fixture.materialName}`).selectOption('lost');
  await page.getByRole('radio', { name: 'Catat sebagai selisih transit (loss)' }).check();

  const receiveResponse = page.waitForResponse(
    (r) =>
      /\/backoffice\/inventory\/transfers\/\d+\/receive$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'POST',
  );
  await page.getByTestId('transfer-receive-submit').click();
  expect((await receiveResponse).status()).toBe(200);
  await expect(page.getByTestId('transfer-status')).toContainText('Diterima', { timeout: 15000 });
  await expect(page.getByTestId('transfer-event')).toHaveCount(3);
});

test('inventory role sees qty-only transfers and consolidated stock without Rupiah valuation', async ({
  page,
}) => {
  clearBackendCache();
  await loginAs(page, 'inventory');

  await page.goto('/inventory/transfers', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { name: 'Transfer Stok' })).toBeVisible({
    timeout: 15000,
  });
  await expect(page.getByText(/Qty-only/)).toBeVisible();

  await page.goto('/reports/consolidated?tab=stok', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { name: 'Laporan Konsolidasi' })).toBeVisible({
    timeout: 15000,
  });
  await expect(page.locator('[data-tab="sales"]')).toHaveCount(0);
  await expect(page.getByTestId('total-company-inventory-value')).toHaveCount(0);
  await expect(page.getByRole('checkbox', { name: 'Sertakan outlet nonaktif' })).toHaveCount(0);
  await expect(page.getByTestId('consolidated-inventory-summary')).toBeVisible();
  await expect(page.getByTestId('consolidated-inventory-summary')).not.toContainText('Rp');
});
