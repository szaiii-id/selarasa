import { test, expect, type Locator, type Page } from '@playwright/test';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 9 - Resep & HPP (Recipe / BOM).
 *
 * Journey berurutan (serial) karena tiap skenario memakai versi resep hasil
 * skenario sebelumnya:
 *   1. builder + live preview + simpan beralasan (versi naik)
 *   2. salin resep ke varian B
 *   3. konflik expected_version 409 dari dua browser context
 *   4. guard affected_variants saat bahan dinonaktifkan
 *   5. kosongkan resep (wajib alasan)
 *   6. riwayat revisi (daftar + diff detail)
 *   7. role inventory read-only (termasuk riwayat tanpa rupiah)
 *   8. target food cost: admin ubah, manager baca, lalu dikembalikan 35,00
 *
 * Semua data dibuat sendiri lewat UI dengan sufiks unik; data seeder hanya
 * dibaca. Angka dipilih agar hasilnya bersih:
 *   beli 100 G = Rp 75.000  -> WAC Rp 750 / G
 *   yield bahan 75%, netto 15 G -> bruto 20 G -> HPP Rp 15.000
 */

test.describe.configure({ mode: 'serial', timeout: 180_000 });

// ==========================================================
// DATA TEST (unik per run)
// ==========================================================
const RUN = uniqueSuffix();

const INVENTORY_CATEGORY = `KatInv9 ${RUN}`;
const MENU_CATEGORY = `KatMenu9 ${RUN}`;
const MATERIAL_SKU = `RM9-${RUN}`;
const MATERIAL_NAME = `Bahan9 ${RUN}`;

const PRODUCT_NAME = `Produk9 ${RUN}`;
const PRODUCT_SKU = `PR9-${RUN}`;
const VARIANT_A_NAME = `VarA ${RUN}`;
const VARIANT_A_SKU = `${PRODUCT_SKU}-A`;
const VARIANT_B_NAME = `VarB ${RUN}`;
const VARIANT_B_SKU = `${PRODUCT_SKU}-B`;

const MATERIAL_YIELD = 75; // %
const PURCHASE_QTY = 100; // G
const PURCHASE_TOTAL = 75_000; // Rp -> WAC 750 / G
const WAC_PER_G = PURCHASE_TOTAL / PURCHASE_QTY;
const RECIPE_NET_QTY = 15; // G
const RECIPE_GROSS_QTY = RECIPE_NET_QTY / (MATERIAL_YIELD / 100); // 20 G
const RECIPE_HPP = RECIPE_GROSS_QTY * WAC_PER_G; // Rp 15.000
const VARIANT_A_PRICE = 50_000;
const VARIANT_B_PRICE = 60_000;

// Diisi oleh beforeAll (ID varian dibaca dari link overview).
let variantAId = 0;
let variantBId = 0;

// ==========================================================
// HELPER UMUM
// ==========================================================
const dialogByTitle = (page: Page, title: string): Locator =>
  page
    .locator('[role="dialog"]')
    .filter({ has: page.locator('h2, h3').filter({ hasText: title }) })
    .first();

const dismissSuccess = async (page: Page, title: string): Promise<void> => {
  const success = page.locator('[role="dialog"]').filter({ hasText: title }).first();
  await expect(success).toBeVisible({ timeout: 15000 });
  await success.getByRole('button', { name: /Got it|Close/ }).click();
  await expect(success).toBeHidden({ timeout: 10000 });
};

/** Pilih option pertama yang teksnya memuat `text`, lalu kembalikan value-nya. */
const selectOptionContaining = async (select: Locator, text: string): Promise<string> => {
  let value = '';

  await expect(async () => {
    value = await select.evaluate((el, needle) => {
      const options = Array.from((el as HTMLSelectElement).options);
      const match = options.find(
        (option) =>
          option.value !== '' && !option.disabled && (option.textContent ?? '').includes(needle),
      );
      return match?.value ?? '';
    }, text);
    expect(value).not.toBe('');
  }).toPass({ timeout: 15000 });

  await select.selectOption(value);
  return value;
};

/** Pilih satuan berdasarkan kode persis (G, KG, ML, ...). */
const selectUnitByCode = async (select: Locator, code: string): Promise<string> => {
  let value = '';

  await expect(async () => {
    value = await select.evaluate((el, wanted) => {
      const options = Array.from((el as HTMLSelectElement).options);
      const match = options.find(
        (option) =>
          option.value !== '' &&
          (option.textContent ?? '').trim().split(/\s+/)[0] === wanted,
      );
      return match?.value ?? '';
    }, code);
    expect(value).not.toBe('');
  }).toPass({ timeout: 15000 });

  await select.selectOption(value);
  return value;
};

const formModal = (page: Page): Locator => page.locator('.fixed.inset-0.z-50').first();

// ==========================================================
// HELPER: MASTER DATA (kategori, bahan, pembelian, produk)
// ==========================================================
const createInventoryCategory = async (page: Page, name: string): Promise<void> => {
  await page.goto('/inventory/categories', { waitUntil: 'networkidle' });
  // Header memberi aria-label "Add new category", jadi jangan pakai nama teks.
  await page.locator('button:has-text("Add Category")').click();

  const modal = formModal(page);
  await expect(modal.getByRole('heading', { name: 'Add Category' })).toBeVisible({
    timeout: 10000,
  });
  await modal.locator('input[placeholder="e.g., Coffee Beans"]').fill(name);

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/inventory/categories') &&
      r.request().method() === 'POST',
  );
  await modal.getByRole('button', { name: 'Create Category' }).click();
  expect((await createResponse).status()).toBe(201);

  await dismissSuccess(page, 'Category Created');
};

const createMaterial = async (page: Page, options: {
  sku: string;
  name: string;
  categoryName: string;
  baseUnitCode: string;
  yieldPercent: number;
}): Promise<void> => {
  await page.goto('/inventory/materials', { waitUntil: 'networkidle' });
  await page.getByRole('button', { name: 'Add Material' }).click();

  const modal = formModal(page);
  await expect(modal.getByRole('heading', { name: 'Add New Material' })).toBeVisible({
    timeout: 10000,
  });

  await modal.locator('input[placeholder="RM-0012-APF"]').fill(options.sku);
  await modal.locator('input[placeholder="e.g., Fresh Milk UHT"]').fill(options.name);
  await modal.locator('input[placeholder="5.00"]').fill('0');

  // Kategori bahan (bukan select filter di belakang modal).
  const categorySelect = modal
    .locator('select')
    .filter({ has: page.locator('option', { hasText: '-- Select Category --' }) })
    .first();
  await selectOptionContaining(categorySelect, options.categoryName);

  // Satuan lama (label tampilan minimum stock) + satuan dasar.
  const legacyUnitSelect = modal
    .locator('select')
    .filter({ has: page.locator('option[value="gr"]') })
    .first();
  await legacyUnitSelect.selectOption('gr');

  const baseUnitSelect = modal.locator('#material-base-unit');
  await expect(async () => {
    expect(await baseUnitSelect.locator('option').count()).toBeGreaterThan(1);
  }).toPass({ timeout: 15000 });
  await selectUnitByCode(baseUnitSelect, options.baseUnitCode);

  await modal.locator('#material-yield').fill(String(options.yieldPercent));

  const submit = modal.getByRole('button', { name: 'Create Material' });
  await expect(submit).toBeEnabled({ timeout: 10000 });

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/inventory/materials') &&
      r.request().method() === 'POST',
  );
  await submit.click();
  expect((await createResponse).status()).toBe(201);

  await dismissSuccess(page, 'Material Created');
};

const recordPurchase = async (page: Page, options: {
  materialSku: string;
  quantity: number;
  totalCost: number;
  reason: string;
}): Promise<void> => {
  await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });
  await page.getByRole('button', { name: 'Record Movement' }).click();

  const modal = formModal(page);
  await expect(modal.getByRole('heading', { name: 'Catat Stock Movement' })).toBeVisible({
    timeout: 15000,
  });

  const materialSelect = modal.locator('select').first();
  await selectOptionContaining(materialSelect, options.materialSku);

  await modal
    .locator('button[type="button"]')
    .filter({ hasText: /^\s*Masuk\s*$/ })
    .first()
    .click();

  const typeSelect = modal
    .locator('select')
    .filter({ has: page.locator('option[value="PURCHASE_IN"]') })
    .first();
  await expect(typeSelect).toBeVisible({ timeout: 10000 });
  await typeSelect.selectOption('PURCHASE_IN');

  await modal.getByLabel(/Jumlah/).fill(String(options.quantity));

  // Biaya pembelian: total nota (Rp).
  const totalInput = modal.getByLabel(/Total nota/);
  await expect(totalInput).toBeVisible({ timeout: 10000 });
  await totalInput.fill(String(options.totalCost));

  await modal.getByLabel(/Alasan/).fill(options.reason);

  const submit = modal.getByRole('button', { name: 'Simpan Movement' });
  await expect(submit).toBeEnabled({ timeout: 15000 });

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/inventory/movements') &&
      r.request().method() === 'POST',
  );
  await submit.click();
  expect((await createResponse).status()).toBe(201);

  await expect(page.locator('h3:has-text("Movement Tercatat")')).toBeVisible({
    timeout: 10000,
  });
  await page.getByRole('button', { name: /Got it/ }).click();
};

const createMenuCategory = async (page: Page, name: string): Promise<void> => {
  await page.goto('/catalog/categories', { waitUntil: 'networkidle' });
  await page.getByRole('button', { name: 'Add Category' }).click();

  const dialog = dialogByTitle(page, 'Add Category');
  await expect(dialog).toBeVisible({ timeout: 10000 });
  await dialog.locator('#menu-category-name').fill(name);

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/catalog/product-categories') &&
      r.request().method() === 'POST',
  );
  await dialog.getByRole('button', { name: 'Create category' }).click();
  expect((await createResponse).status()).toBe(201);

  await dismissSuccess(page, 'Category created');
};

const createProduct = async (page: Page, options: {
  name: string;
  sku: string;
  categoryName: string;
  defaultVariantName: string;
  defaultVariantSku: string;
  price: number;
}): Promise<void> => {
  await page.goto('/catalog/products', { waitUntil: 'networkidle' });
  await page.getByRole('button', { name: 'Add Product' }).click();

  const dialog = dialogByTitle(page, 'Add Product');
  await expect(dialog).toBeVisible({ timeout: 10000 });

  await dialog.locator('#product-name').fill(options.name);
  await dialog.locator('#product-sku').fill(options.sku);
  await selectOptionContaining(dialog.locator('#product-category'), options.categoryName);
  await dialog.locator('#product-stock-mode').selectOption('recipe');
  await dialog.locator('#product-default-price').fill(String(options.price));
  await dialog.locator('#product-default-variant-name').fill(options.defaultVariantName);
  await dialog.locator('#product-default-variant-sku').fill(options.defaultVariantSku);

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/catalog/products') &&
      r.request().method() === 'POST',
  );
  await dialog.getByRole('button', { name: 'Create product' }).click();
  expect((await createResponse).status()).toBe(201);

  await dismissSuccess(page, 'Product created');
};

const openVariantPanel = async (page: Page, productName: string): Promise<Locator> => {
  await page.goto('/catalog/products', { waitUntil: 'networkidle' });
  await page.locator('input[placeholder="Search product or SKU…"]').fill(PRODUCT_SKU);

  const row = page
    .locator('table')
    .first()
    .locator('tbody tr')
    .filter({ has: page.locator('p.font-bold.truncate', { hasText: productName }) })
    .first();
  await expect(row).toBeVisible({ timeout: 15000 });

  await row.locator('button[title="Variants"]').click();

  const panel = page.locator('section[aria-labelledby="variant-panel-title"]');
  await expect(panel).toBeVisible({ timeout: 15000 });
  await expect(panel.locator('tbody tr').first()).toBeVisible({ timeout: 15000 });

  return panel;
};

const addVariant = async (page: Page, panel: Locator, options: {
  name: string;
  sku: string;
  price: number;
}): Promise<void> => {
  await panel.getByRole('button', { name: 'Add variant' }).click();

  const dialog = dialogByTitle(page, 'Add Variant');
  await expect(dialog).toBeVisible({ timeout: 10000 });

  await dialog.locator('#variant-name').fill(options.name);
  await dialog.locator('#variant-sku').fill(options.sku);
  await dialog.locator('#variant-price').fill(String(options.price));

  const createResponse = page.waitForResponse(
    (r) =>
      /\/backoffice\/catalog\/products\/\d+\/variants$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'POST',
  );
  await dialog.getByRole('button', { name: 'Create variant' }).click();
  expect((await createResponse).status()).toBe(201);

  await dismissSuccess(page, 'Variant created');
  await expect(panel.locator('tbody tr').filter({ hasText: options.name })).toBeVisible({
    timeout: 10000,
  });
};

// ==========================================================
// HELPER: RESEP
// ==========================================================
const openRecipeOverview = async (page: Page): Promise<void> => {
  await page.goto('/catalog/recipes', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { name: /Resep & HPP/ })).toBeVisible({
    timeout: 15000,
  });
};

const recipeSearchInput = (page: Page): Locator =>
  page.getByLabel('Cari produk, varian, atau SKU');

const recipeRowLink = (page: Page, variantName: string, mode: 'Atur' | 'Lihat' = 'Atur'): Locator =>
  page.getByRole('link', { name: `${mode} resep ${PRODUCT_NAME} ${variantName}` });

const openBuilder = async (page: Page, variantId: number): Promise<void> => {
  await page.goto(`/catalog/variants/${variantId}/recipe`, { waitUntil: 'networkidle' });
  try {
    await expect(page.getByRole('heading', { level: 1, name: PRODUCT_NAME })).toBeVisible({
      timeout: 15000,
    });
  } catch (error) {
    // Jejak diagnostik untuk CI (tanpa akses artifact): URL akhir dan isi
    // halaman yang benar-benar tampil saat h1 tidak muncul.
    const body = (await page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 600);
    console.log(`[openBuilder] variantId=${variantId} url=${page.url()} body="${body}"`);
    throw error;
  }
};

const editor = (page: Page): Locator =>
  page.locator('section[aria-labelledby="recipe-lines-heading"]');

const costPanel = (page: Page): Locator =>
  page.locator('section[aria-labelledby="recipe-cost-heading"]');

const firstLine = (page: Page): Locator => editor(page).locator('ol > li').first();

const versionBadge = (page: Page, version: number): Locator =>
  page.getByText(`Resep v${version}`, { exact: true }).first();

const reasonInput = (page: Page): Locator => page.locator('#recipe-revision-reason');

const revisionDrawer = (page: Page): Locator => page.locator('aside[role="dialog"]');

// ==========================================================
// SETUP SEKALI: master data + produk 2 varian
// ==========================================================
test.beforeAll(async ({ browser }) => {
  // Hook timeout tidak mengikuti test.describe.configure; beri ruang untuk
  // menyiapkan bahan, pembelian, produk, dan dua varian lewat UI.
  test.setTimeout(240_000);
  // CI memakai CACHE_STORE=redis: bersihkan sisa rate limiter spec sebelumnya
  // sebelum rangkaian request setup panjang di bawah ini.
  clearBackendCache();

  const baseURL = test.info().project.use.baseURL as string;
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();

  try {
    await loginAs(page, 'admin');

    // Bahan baku unik: satuan dasar G, yield 75%.
    await createInventoryCategory(page, INVENTORY_CATEGORY);
    await createMaterial(page, {
      sku: MATERIAL_SKU,
      name: MATERIAL_NAME,
      categoryName: INVENTORY_CATEGORY,
      baseUnitCode: 'G',
      yieldPercent: MATERIAL_YIELD,
    });

    // Pembelian berbiaya: WAC per satuan dasar jadi diketahui.
    await recordPurchase(page, {
      materialSku: MATERIAL_SKU,
      quantity: PURCHASE_QTY,
      totalCost: PURCHASE_TOTAL,
      reason: `Pembelian awal ${RUN}`,
    });

    // Produk unik + dua varian (A sumber, B target).
    await createMenuCategory(page, MENU_CATEGORY);
    await createProduct(page, {
      name: PRODUCT_NAME,
      sku: PRODUCT_SKU,
      categoryName: MENU_CATEGORY,
      defaultVariantName: VARIANT_A_NAME,
      defaultVariantSku: VARIANT_A_SKU,
      price: VARIANT_A_PRICE,
    });
    const panel = await openVariantPanel(page, PRODUCT_NAME);
    await addVariant(page, panel, {
      name: VARIANT_B_NAME,
      sku: VARIANT_B_SKU,
      price: VARIANT_B_PRICE,
    });

    // ID varian dibaca dari link overview (tidak menebak urutan baris).
    await openRecipeOverview(page);

    const linkA = recipeRowLink(page, VARIANT_A_NAME);
    const linkB = recipeRowLink(page, VARIANT_B_NAME);

    // The overview list can still serve the previous page while the search
    // request lands: re-apply the filter until both rows are really there.
    // Clear the rate limiter bucket each attempt too: the long UI setup above
    // shares admin's 60/min bucket with every page's initial data requests.
    await expect(async () => {
      clearBackendCache();
      const search = recipeSearchInput(page);
      await search.fill('');
      await search.fill(PRODUCT_NAME);
      await expect(linkA).toBeVisible({ timeout: 5000 });
      await expect(linkB).toBeVisible({ timeout: 5000 });
    }).toPass({ timeout: 60000 });

    variantAId = Number(
      (await linkA.getAttribute('href'))?.match(/variants\/(\d+)\/recipe/)?.[1] ?? 0,
    );
    variantBId = Number(
      (await linkB.getAttribute('href'))?.match(/variants\/(\d+)\/recipe/)?.[1] ?? 0,
    );

    expect(variantAId).toBeGreaterThan(0);
    expect(variantBId).toBeGreaterThan(0);
    expect(variantAId).not.toBe(variantBId);
  } finally {
    await context.close();
  }
});

test.describe('Alur Resep & HPP (E2E - Full Journey)', () => {
  test.beforeEach(() => {
    // CI memakai CACHE_STORE=redis sehingga rate limiter (api 60/menit,
    // preview 120/menit) bertahan antar request. Journey serial ini padat
    // request, jadi bersihkan cache sebelum setiap test juga, bukan hanya
    // setelahnya.
    clearBackendCache();
  });

  test.afterEach(async () => {
    clearBackendCache();
  });

  // ==========================================
  // 1. BUILDER + LIVE PREVIEW + SIMPAN
  // ==========================================
  test('Builder resep varian A: baris bahan, live preview HPP (bruto = netto / yield), lalu simpan beralasan menaikkan versi', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await openBuilder(page, variantAId);

    await expect(page.getByText('Belum ada versi resep')).toBeVisible();

    await editor(page).getByRole('button', { name: 'Tambah Bahan', exact: true }).click();

    const row = firstLine(page);
    await expect(row).toBeVisible();

    // Pilih bahan; satuan default (satuan dasar G) dipilih otomatis.
    const materialSelect = row.locator('select').first();
    await selectOptionContaining(materialSelect, MATERIAL_SKU);

    const unitSelect = row.locator('select').nth(1);
    await expect(unitSelect.locator('option:checked')).toContainText('G', {
      timeout: 15000,
    });

    // Live preview (debounce) dihitung server.
    const previewResponse = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe/preview`) &&
        r.request().method() === 'POST',
    );
    await row.locator('input[inputmode="decimal"]').first().fill(String(RECIPE_NET_QTY));
    expect((await previewResponse).status()).toBe(200);

    // Nilai baris: yield, netto basis, bruto basis = netto / yield.
    const rowPreview = firstLine(page).locator('dl');
    await expect(rowPreview).toContainText('75,00%');
    await expect(
      rowPreview.locator('div').filter({ hasText: 'Netto' }).locator('dd'),
    ).toContainText(`${RECIPE_NET_QTY} G`);
    await expect(
      rowPreview.locator('div').filter({ hasText: 'Bruto' }).locator('dd'),
    ).toContainText(`${RECIPE_GROSS_QTY} G`);

    // Panel HPP: total = bruto x WAC, plus harga/margin/food cost.
    await expect(costPanel(page)).toContainText(new RegExp(`Rp\\s*15\\.000`));
    await expect(costPanel(page)).toContainText(new RegExp(`Rp\\s*50\\.000`));
    await expect(costPanel(page)).toContainText(new RegExp(`Rp\\s*35\\.000`));
    await expect(costPanel(page)).toContainText('30,00%');

    // Simpan dengan alasan -> versi naik 0 -> 1.
    await reasonInput(page).fill(`Resep awal ${RUN}`);
    const saveResponse = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe`) &&
        r.request().method() === 'PUT',
    );
    await page.getByRole('button', { name: 'Simpan Resep' }).click();
    expect((await saveResponse).status()).toBe(200);

    await expect(costPanel(page)).toContainText('Resep tersimpan sebagai versi 1.');
    await expect(versionBadge(page, 1)).toBeVisible();
  });

  // ==========================================
  // 2. SALIN RESEP KE VARIAN B
  // ==========================================
  test('Salin resep varian A ke varian B lewat dialog "Salin Resep dari Varian"', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await openBuilder(page, variantBId);

    await expect(page.getByText('Belum ada versi resep')).toBeVisible();

    await page.getByRole('button', { name: 'Salin dari Varian' }).click();

    const dialog = dialogByTitle(page, 'Salin Resep dari Varian');
    await expect(dialog).toBeVisible({ timeout: 10000 });

    // Hanya varian aktif yang sudah punya resep yang ditawarkan.
    await dialog.getByLabel('Cari varian sumber').fill(VARIANT_A_NAME);
    const source = dialog.locator('label').filter({ hasText: VARIANT_A_NAME }).first();
    await expect(source).toBeVisible({ timeout: 15000 });
    await source.locator('input[type="radio"]').check();

    const copyResponse = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith(`/variants/${variantBId}/recipe/copy`) &&
        r.request().method() === 'POST',
    );
    await dialog.getByRole('button', { name: 'Salin Resep', exact: true }).click();
    expect((await copyResponse).status()).toBe(200);

    await expect(costPanel(page)).toContainText(
      'Resep disalin dari varian sumber sebagai versi 1.',
    );
    await expect(versionBadge(page, 1)).toBeVisible();

    // Komposisi B sama dengan A (satu baris bahan, netto 15 G).
    const row = firstLine(page);
    await expect(row.locator('select').first().locator('option:checked')).toContainText(
      MATERIAL_NAME,
    );
    await expect(row.locator('input[inputmode="decimal"]').first()).toHaveValue(
      String(RECIPE_NET_QTY),
    );
  });

  // ==========================================
  // 3. KONFLIK expected_version (409)
  // ==========================================
  test('Konflik expected_version: dua context menyimpan versi sama, context kedua dapat 409 dan "Muat Ulang Versi Terbaru" memuat versi terbaru', async ({
    page,
    browser,
  }) => {
    const baseURL = test.info().project.use.baseURL as string;
    const contextOne = await browser.newContext({ baseURL });
    const contextTwo = await browser.newContext({ baseURL });
    const pageOne = await contextOne.newPage();
    const pageTwo = await contextTwo.newPage();

    try {
      await loginAs(pageOne, 'admin');
      await loginAs(pageTwo, 'manager');

      await openBuilder(pageOne, variantAId);
      await openBuilder(pageTwo, variantAId);

      await expect(versionBadge(pageOne, 1)).toBeVisible();
      await expect(versionBadge(pageTwo, 1)).toBeVisible();

      // Context 1 menyimpan lebih dulu -> versi 2.
      const qtyOne = firstLine(pageOne).locator('input[inputmode="decimal"]').first();
      const previewOne = pageOne.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe/preview`) &&
          r.request().method() === 'POST',
      );
      await qtyOne.fill('30');
      expect((await previewOne).status()).toBe(200);
      await reasonInput(pageOne).fill(`Ubah qty ${RUN}`);
      const saveOne = pageOne.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe`) &&
          r.request().method() === 'PUT',
      );
      await pageOne.getByRole('button', { name: 'Simpan Resep' }).click();
      expect((await saveOne).status()).toBe(200);
      await expect(versionBadge(pageOne, 2)).toBeVisible();

      // Context 2 masih memegang versi 1 -> simpan ditolak 409.
      const qtyTwo = firstLine(pageTwo).locator('input[inputmode="decimal"]').first();
      const previewTwo = pageTwo.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe/preview`) &&
          r.request().method() === 'POST',
      );
      await qtyTwo.fill('45');
      expect((await previewTwo).status()).toBe(200);
      await reasonInput(pageTwo).fill(`Konflik ${RUN}`);
      const saveTwo = pageTwo.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe`) &&
          r.request().method() === 'PUT',
      );
      await pageTwo.getByRole('button', { name: 'Simpan Resep' }).click();
      expect((await saveTwo).status()).toBe(409);

      const conflictBanner = pageTwo
        .locator('div[role="alert"]')
        .filter({ has: pageTwo.getByRole('button', { name: 'Muat Ulang Versi Terbaru' }) });
      await expect(conflictBanner).toBeVisible({ timeout: 10000 });
      await expect(conflictBanner).toContainText('Resep telah diubah oleh pengguna lain');

      // Muat ulang: draft diganti versi server terbaru (v2, qty 30).
      const reloadResponse = pageTwo.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe`) &&
          r.request().method() === 'GET',
      );
      await conflictBanner.getByRole('button', { name: 'Muat Ulang Versi Terbaru' }).click();
      expect((await reloadResponse).status()).toBe(200);

      await expect(versionBadge(pageTwo, 2)).toBeVisible({ timeout: 15000 });
      await expect(
        firstLine(pageTwo).locator('input[inputmode="decimal"]').first(),
      ).toHaveValue('30');
      await expect(conflictBanner).toBeHidden();
    } finally {
      await contextOne.close();
      await contextTwo.close();
    }
  });

  // ==========================================
  // 4. GUARD affected_variants
  // ==========================================
  test('Menonaktifkan bahan yang dipakai resep ditolak 409 dan AffectedVariantsAlert memuat varian terdampak', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await page.goto('/inventory/materials', { waitUntil: 'networkidle' });

    const search = page.locator('input[placeholder="Search by SKU or name..."]');
    await search.fill(MATERIAL_SKU);

    const row = page.locator('table tbody tr').filter({ hasText: MATERIAL_SKU }).first();
    await expect(row).toBeVisible({ timeout: 15000 });
    await row.getByRole('button', { name: 'Edit' }).click();

    const modal = formModal(page);
    await expect(modal.getByRole('heading', { name: 'Edit Material' })).toBeVisible({
      timeout: 15000,
    });

    // Toggle Active Status true -> false.
    await modal.locator('button.rounded-full').first().click();

    const updateResponse = page.waitForResponse(
      (r) =>
        /\/backoffice\/inventory\/materials\/\d+$/.test(new URL(r.url()).pathname) &&
        r.request().method() === 'PUT',
    );
    await modal.getByRole('button', { name: 'Save Changes' }).click();
    expect((await updateResponse).status()).toBe(409);

    const alert = modal.getByRole('alert').filter({ hasText: PRODUCT_NAME });
    await expect(alert).toBeVisible({ timeout: 10000 });
    await expect(alert).toContainText(VARIANT_A_NAME);
    await expect(alert).toContainText(VARIANT_B_NAME);
    await expect(alert.locator('[aria-label="2 varian terdampak"]')).toBeVisible();

    await modal.getByRole('button', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();

    // 409 mengganti tabel dengan state error; muat ulang daftarnya.
    await page.getByRole('button', { name: 'Try Again' }).click();
    await expect(
      page.locator('table tbody tr').filter({ hasText: MATERIAL_SKU }).first(),
    ).toContainText('Active', { timeout: 15000 });
  });

  // ==========================================
  // 5. KOSONGKAN RESEP (WAJIB ALASAN)
  // ==========================================
  test('Kosongkan resep wajib alasan: tombol konfirmasi disabled sampai alasan diisi, lalu versi naik', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await openBuilder(page, variantAId);

    await expect(versionBadge(page, 2)).toBeVisible();

    await page.getByRole('button', { name: 'Kosongkan Resep' }).click();

    const dialog = page
      .locator('[role="dialog"]')
      .filter({ has: page.locator('h2', { hasText: 'Kosongkan Resep?' }) });
    await expect(dialog).toBeVisible({ timeout: 10000 });

    const confirm = dialog.getByRole('button', { name: 'Kosongkan Resep', exact: true });
    await expect(confirm).toBeDisabled();

    await dialog.locator('textarea').fill(`Resep tidak dipakai lagi ${RUN}`);
    await expect(confirm).toBeEnabled();

    const deleteResponse = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe`) &&
        r.request().method() === 'DELETE',
    );
    await confirm.click();
    expect((await deleteResponse).status()).toBe(200);

    await expect(costPanel(page)).toContainText(
      'Resep dikosongkan dan tercatat sebagai revisi baru.',
    );
    await expect(versionBadge(page, 3)).toBeVisible();
    await expect(editor(page).getByText('Belum ada bahan')).toBeVisible();
  });

  // ==========================================
  // 6. RIWAYAT REVISI: LIST + DETAIL DIFF
  // ==========================================
  test('Riwayat revisi: daftar create/update/copy/clear tampil dan detail diff menampilkan bahan diubah/dihapus/ditambah', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await openBuilder(page, variantAId);

    await page.getByRole('button', { name: 'Riwayat Revisi' }).click();

    const drawer = revisionDrawer(page);
    await expect(drawer).toBeVisible({ timeout: 10000 });

    // Tiga revisi A: v1 dibuat, v2 diperbarui, v3 dikosongkan.
    await expect(drawer.getByText('3 revisi')).toBeVisible({ timeout: 15000 });
    const revisionButtons = drawer.locator('ul li button');
    await expect(revisionButtons).toHaveCount(3);
    await expect(revisionButtons.filter({ hasText: 'Dibuat' })).toHaveCount(1);
    await expect(revisionButtons.filter({ hasText: 'Diperbarui' })).toHaveCount(1);
    await expect(revisionButtons.filter({ hasText: 'Dikosongkan' })).toHaveCount(1);

    // Detail terbaru (clear) otomatis terbuka: baris dihapus.
    const removedGroup = drawer.locator('section[aria-label="Bahan dihapus"]');
    await expect(removedGroup).toBeVisible({ timeout: 15000 });
    await expect(removedGroup).toContainText(MATERIAL_NAME);
    await expect(removedGroup).toContainText('30 G');

    // v2: baris diubah 15 G -> 30 G.
    await revisionButtons.filter({ hasText: 'v2' }).first().click();
    const changedGroup = drawer.locator('section[aria-label="Bahan diubah"]');
    await expect(changedGroup).toBeVisible({ timeout: 15000 });
    await expect(changedGroup).toContainText(MATERIAL_NAME);
    await expect(changedGroup).toContainText('dari 15 G');
    await expect(changedGroup).toContainText('menjadi 30 G');

    // v1: revisi pertama tidak punya diff.
    await revisionButtons.filter({ hasText: 'v1' }).first().click();
    await expect(drawer.getByText('Tidak ada perubahan komposisi pada versi ini')).toBeVisible({
      timeout: 15000,
    });

    await drawer.getByRole('button', { name: 'Tutup riwayat revisi' }).click();
    await expect(drawer).toBeHidden();

    // Riwayat B memuat revisi copy dari A.
    await openBuilder(page, variantBId);
    await page.getByRole('button', { name: 'Riwayat Revisi' }).click();

    const drawerB = revisionDrawer(page);
    await expect(drawerB).toBeVisible({ timeout: 10000 });
    await expect(drawerB.getByText('1 revisi')).toBeVisible({ timeout: 15000 });
    await expect(drawerB.locator('ul li button').first()).toContainText('Disalin');
    await expect(drawerB.locator('ul li button').first()).toContainText('Disalin dari v1');

    // Revisi pertama B tidak punya pembanding, jadi diff-nya kosong; snapshot
    // hasil salinan tetap tampil.
    await expect(
      drawerB.getByText('Tidak ada perubahan komposisi pada versi ini'),
    ).toBeVisible({ timeout: 15000 });
    await expect(drawerB).toContainText('Snapshot komposisi (1 baris)');
    await expect(drawerB.locator('table')).toContainText(MATERIAL_NAME);
    await expect(drawerB.locator('table')).toContainText('15 G');

    await drawerB.getByRole('button', { name: 'Tutup riwayat revisi' }).click();
    await expect(drawerB).toBeHidden();

    // A dikosongkan di test sebelumnya; tambah satu baris lalu simpan:
    // revisi baru harus punya diff "Ditambah".
    await openBuilder(page, variantAId);
    await editor(page).getByRole('button', { name: 'Tambah Bahan', exact: true }).click();

    const newRow = firstLine(page);
    await selectOptionContaining(newRow.locator('select').first(), MATERIAL_SKU);
    await expect(newRow.locator('select').nth(1).locator('option:checked')).toContainText('G', {
      timeout: 15000,
    });

    const addPreview = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe/preview`) &&
        r.request().method() === 'POST',
    );
    await newRow.locator('input[inputmode="decimal"]').first().fill('10');
    expect((await addPreview).status()).toBe(200);

    await reasonInput(page).fill(`Tambah baris ${RUN}`);
    const addSave = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith(`/variants/${variantAId}/recipe`) &&
        r.request().method() === 'PUT',
    );
    await page.getByRole('button', { name: 'Simpan Resep' }).click();
    expect((await addSave).status()).toBe(200);

    await page.getByRole('button', { name: 'Riwayat Revisi' }).click();
    const drawerC = revisionDrawer(page);
    await expect(drawerC.getByText('4 revisi')).toBeVisible({ timeout: 15000 });

    const addedGroup = drawerC.locator('section[aria-label="Bahan ditambah"]');
    await expect(addedGroup).toBeVisible({ timeout: 15000 });
    await expect(addedGroup).toContainText(MATERIAL_NAME);
    await expect(addedGroup).toContainText('10 G');

    await drawerC.getByRole('button', { name: 'Tutup riwayat revisi' }).click();
  });

  // ==========================================
  // 7. INVENTORY READ-ONLY
  // ==========================================
  test('Role inventory read-only: tanpa panel biaya/tombol tulis/rupiah di halaman dan builder, tetapi riwayat revisi tetap terbaca', async ({
    page,
  }) => {
    await loginAs(page, 'inventory');
    await openRecipeOverview(page);

    await expect(page.getByText('Akses inventory bersifat baca saja.')).toBeVisible();

    // Tanpa kartu ringkasan finansial dan tanpa chip target food cost.
    await expect(page.locator('section[aria-labelledby="recipe-summary-heading"]')).toHaveCount(0);
    await expect(page.getByRole('button', { name: /target food cost/i })).toHaveCount(0);

    // Tanpa filter finansial.
    await expect(page.getByLabel('Filter berdasarkan status HPP')).toHaveCount(0);
    await expect(page.getByLabel('Filter berdasarkan status margin')).toHaveCount(0);

    // Tabel tanpa kolom HPP/harga/food cost/margin, tetap menampilkan bahan.
    const headers = (await page.locator('table').first().locator('thead th').allTextContents())
      .join(' | ');
    expect(headers).toContain('Bahan');
    expect(headers).not.toMatch(/HPP|Harga outlet|Food cost|Margin/);

    // Builder varian B: komposisi baca saja tanpa panel biaya/aksi tulis.
    await recipeSearchInput(page).fill(PRODUCT_NAME);
    const viewLink = recipeRowLink(page, VARIANT_B_NAME, 'Lihat');
    await expect(viewLink).toBeVisible({ timeout: 15000 });
    await viewLink.click();

    await expect(page).toHaveURL(new RegExp(`/catalog/variants/${variantBId}/recipe`));
    await expect(page.getByText('Komposisi resep varian ini bersifat baca saja.')).toBeVisible();

    await expect(costPanel(page)).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Simpan Resep' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Salin dari Varian' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Kosongkan Resep' })).toHaveCount(0);
    await expect(page.locator('#recipe-revision-reason')).toHaveCount(0);

    const readonlyLines = page.locator('section[aria-labelledby="recipe-readonly-heading"]');
    await expect(readonlyLines).toBeVisible();
    await expect(readonlyLines).toContainText(MATERIAL_NAME);
    await expect(readonlyLines).toContainText('15 G');
    await expect(readonlyLines).not.toContainText('Rp');

    // Riwayat revisi tetap bisa dibuka dan bebas rupiah.
    await page.getByRole('button', { name: 'Riwayat Revisi' }).click();
    const drawer = revisionDrawer(page);
    await expect(drawer).toBeVisible({ timeout: 10000 });
    await expect(drawer.getByText('1 revisi')).toBeVisible({ timeout: 15000 });

    // Revisi pertama B (copy) tidak punya pembanding: diff kosong, snapshot tampil.
    await expect(
      drawer.getByText('Tidak ada perubahan komposisi pada versi ini'),
    ).toBeVisible({ timeout: 15000 });
    await expect(drawer).toContainText('Snapshot komposisi');
    await expect(drawer.locator('table')).toContainText(MATERIAL_NAME);
    await expect(drawer).not.toContainText('Rp');

    await drawer.getByRole('button', { name: 'Tutup riwayat revisi' }).click();
  });

  // ==========================================
  // 8. TARGET FOOD COST
  // ==========================================
  test('Target food cost: admin bisa mengubah dan tersimpan setelah reload, manager hanya bisa membaca, lalu dikembalikan ke 35,00', async ({
    page,
  }) => {
    // --- Manager: buka modal, lihat nilai, tanpa aksi simpan.
    await loginAs(page, 'manager');
    await openRecipeOverview(page);

    const managerChip = page.getByRole('button', { name: /Lihat target food cost/ });
    await expect(managerChip).toBeVisible({ timeout: 15000 });
    await managerChip.click();

    const dialog = dialogByTitle(page, 'Target food cost');
    await expect(dialog).toBeVisible({ timeout: 10000 });

    const targetInput = dialog.locator('#food-cost-target');
    await expect(targetInput).toHaveValue('35');
    await expect(targetInput).toBeDisabled();
    await expect(dialog.getByRole('button', { name: 'Simpan target' })).toHaveCount(0);
    await expect(dialog.getByText('Hanya admin yang dapat mengubah target food cost.')).toBeVisible();

    await dialog.getByRole('button', { name: 'Tutup', exact: true }).click();
    await expect(dialog).toBeHidden();

    // --- Admin: ubah ke 30,00 lalu kembalikan 35,00 di finally.
    await loginAs(page, 'admin');
    await openRecipeOverview(page);

    const adminChip = page.getByRole('button', { name: /Ubah target food cost/ });
    await expect(adminChip).toBeVisible({ timeout: 15000 });

    const openSettingDialog = async (): Promise<Locator> => {
      await adminChip.click();
      const modal = dialogByTitle(page, 'Target food cost');
      await expect(modal).toBeVisible({ timeout: 10000 });
      await expect(modal.locator('#food-cost-target')).not.toHaveValue('');
      return modal;
    };

    try {
      const modal = await openSettingDialog();
      const input = modal.locator('#food-cost-target');
      await expect(input).toHaveValue('35');
      await expect(input).toBeEnabled();
      await input.fill('30');

      const saveResponse = page.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith('/backoffice/catalog/settings') &&
          r.request().method() === 'PUT',
      );
      await modal.getByRole('button', { name: 'Simpan target' }).click();
      expect((await saveResponse).status()).toBe(200);

      await dismissSuccess(page, 'Target diperbarui');

      await page.reload({ waitUntil: 'networkidle' });
      await expect(
        page.getByRole('button', { name: /Ubah target food cost/ }),
      ).toContainText('30,00%', { timeout: 15000 });
    } finally {
      // Jangan tinggalkan target 30,00 untuk spec lain.
      await page.goto('/catalog/recipes', { waitUntil: 'networkidle' });

      if ((await page.getByRole('button', { name: /Ubah target food cost/ }).count()) === 0) {
        await loginAs(page, 'admin');
        await page.goto('/catalog/recipes', { waitUntil: 'networkidle' });
      }

      await page.getByRole('button', { name: /Ubah target food cost/ }).click();
      const restoreModal = dialogByTitle(page, 'Target food cost');
      await expect(restoreModal).toBeVisible({ timeout: 10000 });
      const restoreInput = restoreModal.locator('#food-cost-target');
      await expect(restoreInput).not.toHaveValue('');
      await expect(restoreInput).toBeEnabled();
      await restoreInput.fill('35');

      const restoreResponse = page.waitForResponse(
        (r) =>
          new URL(r.url()).pathname.endsWith('/backoffice/catalog/settings') &&
          r.request().method() === 'PUT',
      );
      await restoreModal.getByRole('button', { name: 'Simpan target' }).click();
      expect((await restoreResponse).status()).toBe(200);

      await dismissSuccess(page, 'Target diperbarui');
      await page.reload({ waitUntil: 'networkidle' });
      await expect(
        page.getByRole('button', { name: /Ubah target food cost/ }),
      ).toContainText('35,00%', { timeout: 15000 });
    }
  });
});
