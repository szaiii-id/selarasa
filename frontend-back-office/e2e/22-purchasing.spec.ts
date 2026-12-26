import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 22 - Purchasing (PRD-SR-PUR-001 v1).
 *
 * Admin manages supplier + purchase order, inventory receives goods with
 * Qty-only UI, admin records supplier invoice + partial payment, verifies AP
 * Aging and that the goods receipt movement cannot be reversed manually.
 */

const RUN = uniqueSuffix();
const SUPPLIER_CODE = `SUP-E2E-PUR-${RUN}`;
const SUPPLIER_NAME = `Supplier E2E ${RUN}`;
const MATERIAL_SKU = `RM-E2E-PUR-${RUN}`;
const MATERIAL_NAME = `Bahan Purchase E2E ${RUN}`;
const INVOICE_NUMBER = `INV-E2E-${RUN}`;
const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

const setupFixtures = (): { sku: string; name: string } => {
  const output = tinker(`
    $unit = \\App\\Models\\Unit::firstOrCreate(['code' => 'G'], ['name' => 'Gram', 'dimension' => 'mass']);
    $category = \\App\\Models\\RawMaterialCategory::firstOrCreate(['name' => 'Purchasing E2E']);
    $material = \\App\\Models\\RawMaterial::withTrashed()->firstOrCreate(
      ['sku' => '${MATERIAL_SKU}'],
      [
        'category_id' => $category->id,
        'name' => '${MATERIAL_NAME}',
        'unit' => 'g',
        'base_unit_id' => $unit->id,
        'current_stock' => 0,
        'minimum_stock' => 0,
        'is_active' => true,
      ],
    );
    if ($material->trashed()) { $material->restore(); }
    $material->update(['name' => '${MATERIAL_NAME}', 'is_active' => true]);
    echo 'FIXTURE|' . $material->sku . '|' . $material->name;
  `);
  const line = output
    .split(/\r?\n/)
    .map((row) => row.trim())
    .reverse()
    .find((row) => row.startsWith('FIXTURE|'));
  if (!line) throw new Error(`setupFixtures failed: ${output}`);
  const [, sku, name] = line.split('|');
  if (!sku || !name) throw new Error(`Malformed fixture line: ${line}`);
  return { sku, name };
};

const cleanupFixtures = (): void => {
  tinker(`
    try {
      $supplier = \\App\\Models\\Supplier::where('code', '${SUPPLIER_CODE}')->first();
      $material = \\App\\Models\\RawMaterial::withTrashed()->where('sku', '${MATERIAL_SKU}')->first();
      \\Illuminate\\Support\\Facades\\DB::transaction(function () use ($supplier, $material) {
        \\Illuminate\\Support\\Facades\\DB::statement('SET LOCAL session_replication_role = replica');
        if ($supplier) {
          $poIds = \\Illuminate\\Support\\Facades\\DB::table('purchase_orders')->where('supplier_id', $supplier->id)->pluck('id')->all();
          $grIds = \\Illuminate\\Support\\Facades\\DB::table('goods_receipts')->where('supplier_id', $supplier->id)->pluck('id')->all();
          $invIds = \\Illuminate\\Support\\Facades\\DB::table('supplier_invoices')->where('supplier_id', $supplier->id)->pluck('id')->all();
          $payIds = \\Illuminate\\Support\\Facades\\DB::table('supplier_payments')->where('supplier_id', $supplier->id)->pluck('id')->all();
          \\Illuminate\\Support\\Facades\\DB::table('purchasing_events')->where(function ($q) use ($poIds, $grIds, $invIds, $payIds) {
            $q->where(fn ($x) => $x->where('entity_type', 'purchase_order')->whereIn('entity_id', $poIds))
              ->orWhere(fn ($x) => $x->where('entity_type', 'goods_receipt')->whereIn('entity_id', $grIds))
              ->orWhere(fn ($x) => $x->where('entity_type', 'supplier_invoice')->whereIn('entity_id', $invIds))
              ->orWhere(fn ($x) => $x->where('entity_type', 'supplier_payment')->whereIn('entity_id', $payIds));
          })->delete();
          \\Illuminate\\Support\\Facades\\DB::table('supplier_payments')->whereIn('id', $payIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('supplier_invoice_items')->whereIn('supplier_invoice_id', $invIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('supplier_invoices')->whereIn('id', $invIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('goods_receipt_items')->whereIn('goods_receipt_id', $grIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('goods_receipts')->whereIn('id', $grIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('purchase_order_items')->whereIn('purchase_order_id', $poIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('purchase_orders')->whereIn('id', $poIds)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('supplier_items')->where('supplier_id', $supplier->id)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('suppliers')->where('id', $supplier->id)->delete();
        }
        if ($material) {
          \\Illuminate\\Support\\Facades\\DB::table('stock_movements')->where('raw_material_id', $material->id)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('outlet_ingredients')->where('raw_material_id', $material->id)->delete();
          \\Illuminate\\Support\\Facades\\DB::table('raw_materials')->where('id', $material->id)->delete();
        }
      });
      echo 'ok';
    } catch (\\Throwable $e) {
      echo 'cleanup skipped: ' . $e->getMessage();
    }
  `);
};

test.describe.configure({ mode: 'serial', timeout: 180_000 });

test.describe('Purchasing (Back Office)', () => {
  let fixture: { sku: string; name: string };

  test.beforeAll(() => {
    fixture = setupFixtures();
  });

  test.afterEach(() => {
    clearBackendCache();
  });

  test.afterAll(() => {
    cleanupFixtures();
  });

  test('admin supplier/PO, inventory GR Qty-only, admin invoice/payment/AP Aging and reversal blocked', async ({
    page,
  }) => {
    // 1) Admin creates supplier.
    await loginAs(page, 'admin');
    await page.goto('/purchasing/suppliers', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Supplier', exact: true })).toBeVisible();
    await page.getByTestId('open-supplier-create').click();
    await expect(page.getByTestId('supplier-form-panel')).toBeVisible();
    await page.getByTestId('supplier-code-input').fill(SUPPLIER_CODE);
    await page.getByTestId('supplier-name-input').fill(SUPPLIER_NAME);
    await page.getByTestId('supplier-submit').click();
    await expect(page.getByTestId('supplier-notice')).toContainText(SUPPLIER_CODE);
    await expect(page.locator('tbody')).toContainText(SUPPLIER_NAME);

    // 2) Admin creates and issues a purchase order.
    await page.goto('/purchasing/purchase-orders', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Purchase Order', exact: true })).toBeVisible();
    await page.getByTestId('open-po-create').click();
    await expect(page.getByTestId('po-form-panel')).toBeVisible();
    const supplierSelect = page.getByTestId('po-supplier-select');
    const supplierOption = supplierSelect.locator('option', { hasText: SUPPLIER_CODE }).first();
    await expect(supplierOption).toBeAttached({ timeout: 15000 });
    await supplierSelect.selectOption((await supplierOption.getAttribute('value')) ?? '');

    const materialCombo = page.getByRole('combobox', { name: 'Pilih bahan PO baris 1' });
    await materialCombo.click();
    await materialCombo.fill(fixture.sku);
    const materialOption = page.getByRole('option', { name: new RegExp(fixture.sku) });
    await expect(materialOption).toBeVisible({ timeout: 15000 });
    await materialOption.click();
    await page.getByTestId('po-item-qty-0').fill('10');
    await page.getByTestId('po-item-price-0').fill('10000');

    const [poResponse] = await Promise.all([
      page.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith('/backoffice/purchasing/purchase-orders') &&
          r.request().method() === 'POST',
      ),
      page.getByTestId('po-submit').click(),
    ]);
    expect(poResponse.status()).toBe(201);
    const poJson = await poResponse.json();
    const poId = Number(poJson.data.id);
    const poNumber = String(poJson.data.po_number);
    expect(poNumber).toContain('PO-');
    await expect(page.getByTestId(`po-row-${poId}`)).toBeVisible();
    await page.getByTestId(`po-issue-${poId}`).click();
    await expect(page.getByTestId('po-notice')).toContainText('diterbitkan');
    await expect(page.getByTestId(`po-row-${poId}`)).toContainText('Diterbitkan');

    // 3) Inventory receives goods with Qty-only UI and posts the receipt.
    await loginAs(page, 'inventory');
    await page.goto('/purchasing/goods-receipts', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Penerimaan Barang' })).toBeVisible();
    await expect(page.getByText(/Qty-only/)).toBeVisible();
    await page.getByTestId('open-gr-create').click();
    await expect(page.getByTestId('gr-create-panel')).toBeVisible();
    const grPoSelect = page.getByTestId('gr-po-select');
    const grPoOption = grPoSelect.locator('option', { hasText: poNumber }).first();
    await expect(grPoOption).toBeAttached({ timeout: 15000 });
    await grPoSelect.selectOption((await grPoOption.getAttribute('value')) ?? '');
    await expect(page.getByLabel('Jumlah diterima baris 1')).toBeVisible();
    await page.getByLabel('Jumlah diterima baris 1').fill('10');

    const [grResponse] = await Promise.all([
      page.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith('/backoffice/purchasing/goods-receipts') &&
          r.request().method() === 'POST',
      ),
      page.getByTestId('gr-submit').click(),
    ]);
    expect(grResponse.status()).toBe(201);
    const grJson = await grResponse.json();
    const grId = Number(grJson.data.id);
    const grNumber = String(grJson.data.gr_number);
    await page.waitForURL(new RegExp(`/purchasing/goods-receipts/${grId}`), { timeout: 15000 });
    await expect(page.getByTestId('gr-detail-title')).toContainText(grNumber);

    const [grPostResponse] = await Promise.all([
      page.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith(`/backoffice/purchasing/goods-receipts/${grId}/post`) &&
          r.request().method() === 'POST',
      ),
      page.getByTestId('gr-post').click(),
    ]);
    expect(grPostResponse.status()).toBe(200);
    await expect(page.getByTestId('gr-detail-notice')).toContainText('diposting', {
      timeout: 15000,
    });
    await expect(page.locator('main')).toContainText('Diposting');
    await expect(page.locator('main')).not.toContainText('Biaya Baris');
    await expect(page.locator('main')).not.toContainText(/Rp\s?\d/);

    // 4) Admin creates supplier invoice, pays partially, and checks AP Aging.
    await loginAs(page, 'admin');
    await page.goto('/purchasing/invoices', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Invoice Supplier', exact: true })).toBeVisible();
    await page.getByTestId('open-invoice-create').click();
    await expect(page.getByTestId('invoice-form-panel')).toBeVisible();
    const invoicePoSelect = page.getByTestId('invoice-po-select');
    const invoicePoOption = invoicePoSelect.locator('option', { hasText: poNumber }).first();
    await expect(invoicePoOption).toBeAttached({ timeout: 15000 });
    await invoicePoSelect.selectOption((await invoicePoOption.getAttribute('value')) ?? '');
    await page.getByTestId('invoice-number-input').fill(INVOICE_NUMBER);
    await expect(page.locator('[data-testid^="invoice-line-qty-"]').first()).toBeVisible();

    const [invoiceResponse] = await Promise.all([
      page.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith('/backoffice/purchasing/invoices') &&
          r.request().method() === 'POST',
      ),
      page.getByTestId('invoice-submit').click(),
    ]);
    expect(invoiceResponse.status()).toBe(201);
    const invoiceJson = await invoiceResponse.json();
    const invoiceId = Number(invoiceJson.data.id);
    expect(invoiceJson.data.grand_total).toBe('100000.00');
    await page.waitForURL(new RegExp(`/purchasing/invoices/${invoiceId}`), { timeout: 15000 });
    await expect(page.getByTestId('invoice-detail-title')).toContainText(INVOICE_NUMBER);
    await expect(page.locator('main')).toContainText('Belum Dibayar');

    await page.getByTestId('invoice-payment-amount').fill('40000');
    await page.getByTestId('invoice-payment-ref').fill(`PAY-${RUN}`);
    const [paymentResponse] = await Promise.all([
      page.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith(`/backoffice/purchasing/invoices/${invoiceId}/payments`) &&
          r.request().method() === 'POST',
      ),
      page.getByTestId('invoice-payment-submit').click(),
    ]);
    expect(paymentResponse.status()).toBe(201);
    await expect(page.getByTestId('invoice-detail-notice')).toContainText('tercatat', {
      timeout: 15000,
    });
    await expect(page.locator('main')).toContainText('Dibayar Sebagian');
    await expect(page.locator('main')).toContainText(/60\.000/);
    await expect(page.locator('[data-testid^="invoice-payment-row-"]')).toHaveCount(1);

    await page.goto('/purchasing/payments', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Pembayaran Supplier' })).toBeVisible();
    await expect(page.locator('tbody')).toContainText(INVOICE_NUMBER);
    await expect(page.locator('tbody')).toContainText(`PAY-${RUN}`);

    await page.goto('/purchasing/ap-aging', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'AP Aging' })).toBeVisible();
    const bucket = page.getByTestId('ap-aging-bucket-not_due');
    await expect(bucket).toContainText(/60\.000/, { timeout: 15000 });
    const agingRow = page.locator(`[data-testid="ap-aging-row-${invoiceId}"]`);
    await expect(agingRow).toBeVisible();
    await expect(agingRow).toContainText(INVOICE_NUMBER);
    await expect(agingRow).toContainText(/60\.000/);
    const downloadPromise = page.waitForEvent('download');
    await page.getByTestId('ap-aging-export').click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toMatch(/^ap-aging-.*\.csv$/);

    // 5) Goods receipt PURCHASE_IN cannot be reversed manually; it links to the GR.
    await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });
    await expect(page.locator('table')).toBeVisible();
    const movementRow = page.locator('tbody tr').filter({ hasText: fixture.name }).first();
    await expect(movementRow).toBeVisible({ timeout: 15000 });
    const grLink = movementRow.locator('[data-testid="movement-goods-receipt-link"]');
    await expect(grLink).toBeVisible();
    await expect(grLink).toHaveAttribute('href', `/purchasing/goods-receipts/${grId}`);
    await expect(movementRow.locator('button[title="Buat Koreksi / Reversal"]')).toHaveCount(0);

    await movementRow.getByRole('button', { name: 'View movement details' }).click();
    const detailLink = page.getByTestId('movement-detail-goods-receipt-link');
    await expect(detailLink).toBeVisible();
    await expect(detailLink).toHaveAttribute('href', `/purchasing/goods-receipts/${grId}`);
    await expect(
      page.locator('[role="dialog"]').getByRole('button', { name: /Buat Koreksi \/ Reversal/ }),
    ).toHaveCount(0);
  });

  test('inventory can open only supplier ringkas and goods receipts', async ({ page }) => {
    await loginAs(page, 'inventory');

    for (const path of [
      '/purchasing/purchase-orders',
      '/purchasing/invoices',
      '/purchasing/payments',
      '/purchasing/ap-aging',
    ]) {
      await page.goto(path, { waitUntil: 'networkidle' });
      await expect(page).toHaveURL(/\/dashboard/, { timeout: 15000 });
    }

    await page.goto('/purchasing/suppliers', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Supplier', exact: true })).toBeVisible();
    await expect(page.getByText(/Mode ringkas/)).toBeVisible();
    await expect(page.getByTestId('open-supplier-create')).toHaveCount(0);

    await page.goto('/purchasing/goods-receipts', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { name: 'Penerimaan Barang' })).toBeVisible();
    const sidebar = page.locator('nav');
    const supplierLink = sidebar.getByRole('link', { name: 'Supplier', exact: true });
    if (!(await supplierLink.isVisible())) {
      await page.getByTestId('purchasing-sidebar-toggle').click();
    }
    await expect(supplierLink).toBeVisible();
    await expect(sidebar.getByRole('link', { name: 'Penerimaan Barang' })).toBeVisible();
    await expect(sidebar.getByRole('link', { name: 'Purchase Order' })).toHaveCount(0);
    await expect(sidebar.getByRole('link', { name: 'Invoice Supplier' })).toHaveCount(0);
    await expect(sidebar.getByRole('link', { name: 'Pembayaran Supplier' })).toHaveCount(0);
    await expect(sidebar.getByRole('link', { name: 'AP Aging' })).toHaveCount(0);
  });
});
