import { test, expect, type Locator, type Page } from '@playwright/test';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 10 - Modifier (grup, opsi, rule, attach produk, simulator).
 *
 * Journey berurutan (serial) karena tiap skenario memakai data hasil
 * skenario sebelumnya:
 *   1. admin membuat grup + dua opsi + outlet setting + rule REMOVE
 *   2. panel produk menempelkan grup dengan override min/max
 *   3. simulator menolak pilihan di bawah minimum lalu menghitung harga outlet
 *   4. role inventory hanya bisa membaca (tanpa rupiah dan tanpa aksi tulis)
 *   5. grup yang masih terpasang tidak bisa dihapus (409), lalu dilepas dan dihapus
 *
 * Semua data dibuat sendiri lewat UI dengan sufiks unik, termasuk bahan
 * khusus rule (tidak bergantung pada urutan/pagination material seeder).
 *
 * Angka dipilih agar hasilnya bersih:
 *   harga varian Rp 50.000, delta outlet Oat Milk Rp 4.000 -> Rp 54.000
 */

test.describe.configure({ mode: 'serial', timeout: 180_000 });

// ==========================================================
// DATA TEST (unik per run)
// ==========================================================
const RUN = uniqueSuffix();

const MENU_CATEGORY = `KatMod ${RUN}`;
const PRODUCT_NAME = `ProdukMod ${RUN}`;
const PRODUCT_SKU = `PM${RUN}`;
const VARIANT_NAME = 'Reguler';
const VARIANT_SKU = `${PRODUCT_SKU}-REG`;
const PRODUCT_PRICE = 50_000;

const GROUP_NAME = `Pilihan Susu ${RUN}`;
const OPTION_MAIN = 'Oat Milk';
const OPTION_ALTERNATE = 'Soy Milk';
const TEMPLATE_DELTA = 3_000;
const OUTLET_DELTA = 4_000;
const EXPECTED_OUTLET_PRICE = PRODUCT_PRICE + OUTLET_DELTA;

/** Material khusus test, dipakai sebagai target rule REMOVE (tanpa qty/satuan). */
const RULE_MATERIAL_SKU = `RM-MOD-${RUN}`;
const RULE_MATERIAL_NAME = `Bahan Rule ${RUN}`;

/** Format rupiah id-ID (mis. "Rp 54.000") sebagai regex agar spasi NBSP aman. */
const rupiah = (value: number): RegExp =>
  new RegExp(`Rp\\s*${value.toLocaleString('id-ID').replace(/\./g, '\\.')}`);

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

/** Material khusus test rule, selalu berada di halaman terbaru lookup. */
const createRuleMaterial = async (page: Page): Promise<void> => {
  await page.goto('/inventory/materials', { waitUntil: 'networkidle' });
  await page.getByRole('button', { name: 'Add Material' }).click();

  const modal = formModal(page);
  await expect(modal.getByRole('heading', { name: 'Add New Material' })).toBeVisible({
    timeout: 10000,
  });

  await modal.locator('input[placeholder="RM-0012-APF"]').fill(RULE_MATERIAL_SKU);
  await modal.locator('input[placeholder="e.g., Fresh Milk UHT"]').fill(RULE_MATERIAL_NAME);
  await modal.locator('input[placeholder="5.00"]').fill('0');

  const categorySelect = modal
    .locator('select')
    .filter({ has: page.locator('option', { hasText: '-- Select Category --' }) })
    .first();
  await selectOptionContaining(categorySelect, 'Staples');

  const legacyUnitSelect = modal
    .locator('select')
    .filter({ has: page.locator('option[value="gr"]') })
    .first();
  await legacyUnitSelect.selectOption('gr');

  const baseUnitSelect = modal.locator('#material-base-unit');
  await selectUnitByCode(baseUnitSelect, 'G');

  await modal.locator('#material-yield').fill('100');

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/inventory/materials') &&
      r.request().method() === 'POST',
  );
  await modal.getByRole('button', { name: 'Create Material' }).click();
  expect((await createResponse).status()).toBe(201);

  await dismissSuccess(page, 'Material Created');
};

// ==========================================================
// HELPER: MASTER DATA (kategori + produk dengan satu varian)
// ==========================================================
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

const createProduct = async (page: Page): Promise<void> => {
  await page.goto('/catalog/products', { waitUntil: 'networkidle' });
  await page.getByRole('button', { name: 'Add Product' }).click();

  const dialog = dialogByTitle(page, 'Add Product');
  await expect(dialog).toBeVisible({ timeout: 10000 });

  await dialog.locator('#product-name').fill(PRODUCT_NAME);
  await dialog.locator('#product-sku').fill(PRODUCT_SKU);
  await selectOptionContaining(dialog.locator('#product-category'), MENU_CATEGORY);
  await dialog.locator('#product-stock-mode').selectOption('recipe');
  await dialog.locator('#product-default-price').fill(String(PRODUCT_PRICE));
  await dialog.locator('#product-default-variant-name').fill(VARIANT_NAME);
  await dialog.locator('#product-default-variant-sku').fill(VARIANT_SKU);

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/catalog/products') &&
      r.request().method() === 'POST',
  );
  await dialog.getByRole('button', { name: 'Create product' }).click();
  expect((await createResponse).status()).toBe(201);

  await dismissSuccess(page, 'Product created');
};

// ==========================================================
// HELPER: MODIFIER
// ==========================================================
const openModifierIndex = async (page: Page): Promise<void> => {
  await page.goto('/catalog/modifiers', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { level: 1, name: 'Modifiers' })).toBeVisible({
    timeout: 15000,
  });
};

const groupRow = (page: Page): Locator =>
  page.locator('table tbody tr').filter({ hasText: GROUP_NAME }).first();

const searchGroup = async (page: Page): Promise<void> => {
  await page.getByLabel('Search modifier groups').fill(GROUP_NAME);
  await expect(groupRow(page)).toBeVisible({ timeout: 15000 });
};

const optionCard = (page: Page, name: string): Locator =>
  page.locator('li').filter({ hasText: name }).first();

const createOption = async (page: Page, name: string, delta: number): Promise<void> => {
  await page.getByRole('button', { name: 'Add option' }).click();

  const dialog = dialogByTitle(page, 'Add Modifier Option');
  await expect(dialog).toBeVisible({ timeout: 10000 });

  await dialog.locator('#modifier-option-name').fill(name);
  await dialog.locator('#modifier-option-price').fill(String(delta));

  const createResponse = page.waitForResponse(
    (r) =>
      /\/backoffice\/catalog\/modifier-groups\/\d+\/options$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'POST',
  );
  await dialog.getByRole('button', { name: 'Create option' }).click();
  expect((await createResponse).status()).toBe(201);

  await dismissSuccess(page, 'Option created');
  await expect(optionCard(page, name)).toBeVisible({ timeout: 15000 });
};

const selectProductInPanel = async (page: Page): Promise<void> => {
  await selectOptionContaining(page.locator('#modifier-product'), PRODUCT_SKU);
};

/**
 * Baris attach di panel produk. Dicari lewat input angka, bukan nama grup:
 * nama baris berasal dari daftar grup yang bisa terlambat/berubah saat dimuat.
 */
const attachRowLocator = (page: Page): Locator =>
  page.locator('li').filter({ has: page.locator('input[type="number"]') }).first();

// ==========================================================
// SETUP SEKALI: kategori menu + produk satu varian
// ==========================================================
test.beforeAll(async ({ browser }) => {
  test.setTimeout(240_000);

  const baseURL = test.info().project.use.baseURL as string;
  const context = await browser.newContext({ baseURL });
  const page = await context.newPage();

  try {
    await loginAs(page, 'admin');
    await createMenuCategory(page, MENU_CATEGORY);
    await createProduct(page);
    await createRuleMaterial(page);
  } finally {
    await context.close();
  }
});

test.describe('Alur Modifier (E2E - Full Journey)', () => {
  test.beforeEach(() => {
    // CI memakai CACHE_STORE=redis sehingga rate limiter (api 60/menit,
    // catalog-preview 120/menit) bertahan antar request.
    clearBackendCache();
  });

  test.afterEach(() => {
    clearBackendCache();
  });

  // ==========================================
  // 1. GRUP + OPSI + OUTLET SETTING + RULE
  // ==========================================
  test('Admin membuat grup multiple choice, dua opsi, outlet setting, dan rule REMOVE yang tetap tersimpan setelah dibuka ulang', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await openModifierIndex(page);

    await page.getByRole('button', { name: 'Add modifier group' }).click();

    const groupModal = dialogByTitle(page, 'Add Modifier Group');
    await expect(groupModal).toBeVisible({ timeout: 10000 });

    await groupModal.locator('#modifier-group-name').fill(GROUP_NAME);
    await groupModal.locator('#modifier-group-type').selectOption('multiple');
    await groupModal.locator('#modifier-group-min').fill('0');
    await groupModal.locator('#modifier-group-max').fill('2');

    const createGroupResponse = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith('/backoffice/catalog/modifier-groups') &&
        r.request().method() === 'POST',
    );
    await groupModal.getByRole('button', { name: 'Create group' }).click();
    expect((await createGroupResponse).status()).toBe(201);

    await dismissSuccess(page, 'Modifier group created');

    await searchGroup(page);
    await expect(groupRow(page)).toContainText('Multiple choice');
    await expect(groupRow(page)).toContainText('0 / 2');

    await groupRow(page).getByRole('button', { name: GROUP_NAME }).click();
    await expect(page.getByRole('heading', { level: 1, name: GROUP_NAME })).toBeVisible({
      timeout: 15000,
    });
    await expect(page.getByText('No options yet')).toBeVisible();

    // Dua opsi: template delta hanya menyemai outlet row.
    await createOption(page, OPTION_MAIN, TEMPLATE_DELTA);
    await createOption(page, OPTION_ALTERNATE, 2_500);

    const mainCard = optionCard(page, OPTION_MAIN);
    await expect(mainCard).toContainText('template delta');
    await expect(mainCard).toContainText(rupiah(TEMPLATE_DELTA));
    await expect(mainCard).toContainText(new RegExp(`Outlet:\\s*Rp\\s*3\\.000`));
    await expect(optionCard(page, OPTION_ALTERNATE)).toBeVisible();

    // Outlet setting: delta outlet boleh berbeda dari template.
    await mainCard.getByRole('button', { name: 'Outlet setting' }).click();

    const outletModal = dialogByTitle(page, 'Outlet Setting');
    await expect(outletModal).toBeVisible({ timeout: 10000 });
    await expect(outletModal.locator('#modifier-outlet-price')).not.toHaveValue('');

    await outletModal.locator('#modifier-outlet-price').fill(String(OUTLET_DELTA));

    const outletResponse = page.waitForResponse(
      (r) =>
        /\/backoffice\/catalog\/modifier-options\/\d+\/outlet-settings$/.test(
          new URL(r.url()).pathname,
        ) && r.request().method() === 'PUT',
    );
    await outletModal.getByRole('button', { name: 'Save setting' }).click();
    expect((await outletResponse).status()).toBe(200);

    await dismissSuccess(page, 'Outlet setting saved');
    await expect(optionCard(page, OPTION_MAIN)).toContainText(
      new RegExp(`Outlet:\\s*Rp\\s*4\\.000`),
    );

    // Rule REMOVE: hanya butuh bahan target, tanpa qty/satuan.
    await optionCard(page, OPTION_MAIN).getByRole('button', { name: 'Rules' }).click();

    const rulesDialog = dialogByTitle(page, 'Recipe Rules');
    await expect(rulesDialog).toBeVisible({ timeout: 15000 });
    await expect(rulesDialog.getByText('No rules yet')).toBeVisible({ timeout: 15000 });

    const addRuleButton = rulesDialog.getByRole('button', { name: /Add rule/ });
    await expect(addRuleButton).toBeEnabled({ timeout: 15000 });
    await addRuleButton.click();
    const targetInput = rulesDialog.locator('input[aria-label="Target material"]');
    await targetInput.click();
    await targetInput.fill(RULE_MATERIAL_SKU);
    const materialOption = rulesDialog
      .getByRole('option')
      .filter({ hasText: RULE_MATERIAL_SKU })
      .first();
    await expect(materialOption).toBeVisible({ timeout: 15000 });
    await materialOption.click();

    const saveRulesButton = rulesDialog.getByRole('button', { name: 'Save rules' });
    await expect(saveRulesButton).toBeEnabled({ timeout: 10000 });

    const rulesResponse = page.waitForResponse(
      (r) =>
        /\/backoffice\/catalog\/modifier-options\/\d+\/rules$/.test(new URL(r.url()).pathname) &&
        r.request().method() === 'PUT',
    );
    await saveRulesButton.click();
    expect((await rulesResponse).status()).toBe(200);

    await dismissSuccess(page, 'Rules saved');
    await expect(optionCard(page, OPTION_MAIN)).toContainText('1 rules', { timeout: 15000 });

    // Buka ulang: rule benar-benar tersimpan di server.
    await optionCard(page, OPTION_MAIN).getByRole('button', { name: 'Rules' }).click();

    const reopenedRules = dialogByTitle(page, 'Recipe Rules');
    await expect(reopenedRules).toBeVisible({ timeout: 15000 });
    await expect(reopenedRules.locator('select[aria-label="Rule action"]')).toHaveValue('REMOVE');
    await expect(reopenedRules.locator('input[aria-label="Target material"]')).toHaveValue(
      new RegExp(RULE_MATERIAL_SKU),
    );

    await reopenedRules.getByRole('button', { name: 'Cancel' }).click();
    await expect(reopenedRules).toBeHidden();
  });

  // ==========================================
  // 2. ATTACH KE PRODUK + OVERRIDE MIN/MAX
  // ==========================================
  test('Panel produk menempelkan grup dengan override min/max, memperingatkan batas tidak valid, dan menyimpannya', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await openModifierIndex(page);

    await page.getByRole('tab', { name: 'Product panel' }).click();
    await selectProductInPanel(page);

    await expect(page.getByText('No modifier groups attached to this product yet.')).toBeVisible({
      timeout: 15000,
    });

    const groupSelect = page.locator('label').filter({ hasText: 'Add group' }).locator('select');
    await selectOptionContaining(groupSelect, GROUP_NAME);
    await page.getByRole('button', { name: 'Add', exact: true }).click();

    const attachRow = attachRowLocator(page);
    await expect(attachRow).toBeVisible({ timeout: 10000 });
    await expect(attachRow).toContainText('effective 0 / 2');

    const minInput = attachRow.locator('input[type="number"]').nth(0);
    const maxInput = attachRow.locator('input[type="number"]').nth(1);

    // Min 3 > 2 opsi aktif (dengan max 3) -> peringatan sisi klien.
    await maxInput.fill('3');
    await minInput.fill('3');
    await expect(attachRow).toContainText('Effective minimum exceeds the active option count.');

    await minInput.fill('1');
    await maxInput.fill('2');
    await expect(attachRow).toContainText('effective 1 / 2');
    await expect(attachRow).not.toContainText('Effective minimum');

    const saveResponse = page.waitForResponse(
      (r) =>
        /\/backoffice\/catalog\/products\/\d+\/modifier-groups$/.test(new URL(r.url()).pathname) &&
        r.request().method() === 'PUT',
    );
    await page.getByRole('button', { name: 'Save attachments' }).click();
    expect((await saveResponse).status()).toBe(200);

    await expect(page.locator('[role="status"]')).toContainText('Attachments saved.');

    // Bertahan setelah reload.
    await page.reload({ waitUntil: 'networkidle' });
    await page.getByRole('tab', { name: 'Product panel' }).click();
    await selectProductInPanel(page);

    const persistedRow = attachRowLocator(page);
    await expect(persistedRow).toContainText('effective 1 / 2', { timeout: 15000 });
    await expect(persistedRow.locator('input[type="number"]').nth(0)).toHaveValue('1');
    await expect(persistedRow.locator('input[type="number"]').nth(1)).toHaveValue('2');
  });

  // ==========================================
  // 3. SIMULATOR
  // ==========================================
  test('Simulator menghitung harga outlet dari delta outlet (bukan template) dan hanya menambah delta opsi terpilih', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await openModifierIndex(page);

    await page.getByRole('tab', { name: 'Simulator' }).click();
    await selectOptionContaining(page.locator('#simulator-variant'), VARIANT_SKU);

    await expect(page.getByText(GROUP_NAME).first()).toBeVisible({ timeout: 15000 });

    // Tanpa opsi terpilih: partial selection diperbolehkan, harga = harga varian.
    const emptyResponse = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith('/backoffice/catalog/modifier-simulations') &&
        r.request().method() === 'POST',
    );
    await page.getByRole('button', { name: 'Simulate' }).click();
    expect((await emptyResponse).status()).toBe(200);

    const resultCard = page.locator('h2', { hasText: 'Result' }).locator('..');
    await expect(resultCard).toContainText(rupiah(PRODUCT_PRICE), { timeout: 15000 });
    await expect(resultCard).toContainText(new RegExp('Option deltas\\s*Rp\\s*0'));

    await page
      .locator('label')
      .filter({ hasText: OPTION_MAIN })
      .locator('input[type="checkbox"]')
      .check();

    const simulateResponse = page.waitForResponse(
      (r) =>
        new URL(r.url()).pathname.endsWith('/backoffice/catalog/modifier-simulations') &&
        r.request().method() === 'POST',
    );
    await page.getByRole('button', { name: 'Simulate' }).click();
    expect((await simulateResponse).status()).toBe(200);

    // Harga outlet = harga varian + delta outlet (4.000), bukan delta template.
    await expect(resultCard).toContainText(rupiah(EXPECTED_OUTLET_PRICE), { timeout: 15000 });
    await expect(resultCard).toContainText(rupiah(PRODUCT_PRICE));
    await expect(resultCard).toContainText(rupiah(OUTLET_DELTA));
    await expect(
      page.locator('label').filter({ hasText: OPTION_MAIN }).locator('input[type="checkbox"]'),
    ).toBeChecked();
    await expect(resultCard).toContainText('Final composition');
  });

  // ==========================================
  // 4. INVENTORY READ-ONLY
  // ==========================================
  test('Role inventory hanya bisa membaca: tanpa tombol tulis, tanpa tab simulator, dan tanpa rupiah di grup maupun rule', async ({
    page,
  }) => {
    await loginAs(page, 'inventory');
    await openModifierIndex(page);

    await expect(page.getByText('Inventory access is read-only.')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Add modifier group' })).toHaveCount(0);
    await expect(page.getByRole('tab', { name: 'Simulator' })).toHaveCount(0);
    await expect(page.getByRole('tab', { name: 'Product panel' })).toBeVisible();

    await searchGroup(page);
    await expect(groupRow(page)).toContainText('Multiple choice');
    await expect(groupRow(page).getByRole('button', { name: 'Edit' })).toHaveCount(0);
    await expect(groupRow(page).getByRole('button', { name: 'Delete' })).toHaveCount(0);

    await groupRow(page).getByRole('button', { name: GROUP_NAME }).click();
    await expect(page.getByRole('heading', { level: 1, name: GROUP_NAME })).toBeVisible({
      timeout: 15000,
    });

    await expect(page.getByRole('button', { name: 'Add option' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Edit group' })).toHaveCount(0);

    const mainCard = optionCard(page, OPTION_MAIN);
    await expect(mainCard).toContainText('template delta');
    await expect(mainCard).not.toContainText('Rp');
    await expect(mainCard.getByRole('button', { name: 'Outlet setting' })).toHaveCount(0);
    await expect(mainCard.getByRole('button', { name: 'Edit' })).toHaveCount(0);
    await expect(mainCard.getByRole('button', { name: 'Delete' })).toHaveCount(0);

    // Rule builder terbuka baca saja.
    await mainCard.getByRole('button', { name: 'Rules' }).click();

    const rulesDialog = dialogByTitle(page, 'Recipe Rules');
    await expect(rulesDialog).toBeVisible({ timeout: 15000 });
    await expect(rulesDialog.locator('select[aria-label="Rule action"]')).toBeDisabled();
    await expect(rulesDialog.getByRole('button', { name: 'Save rules' })).toHaveCount(0);
    await expect(rulesDialog.getByRole('button', { name: /Add rule/ })).toHaveCount(0);
    await expect(rulesDialog.locator('input[aria-label="Target material"]')).toHaveValue(
      new RegExp(RULE_MATERIAL_SKU),
    );

    await rulesDialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(rulesDialog).toBeHidden();

    // Panel produk: tanpa tombol simpan dan input terkunci.
    await openModifierIndex(page);
    await page.getByRole('tab', { name: 'Product panel' }).click();
    await selectProductInPanel(page);

    await expect(page.getByRole('button', { name: 'Save attachments' })).toHaveCount(0);

    const attachRow = attachRowLocator(page);
    await expect(attachRow).toBeVisible({ timeout: 15000 });
    await expect(attachRow.locator('input[type="number"]').nth(0)).toBeDisabled();
  });

  // ==========================================
  // 5. GUARD DELETE 409 -> LEPAS -> HAPUS
  // ==========================================
  test('Grup yang masih terpasang ditolak 409 dengan daftar produk terdampak, lalu bisa dihapus setelah dilepas', async ({
    page,
  }) => {
    await loginAs(page, 'admin');
    await openModifierIndex(page);
    await searchGroup(page);

    await groupRow(page).getByRole('button', { name: 'Delete' }).click();

    const confirm = page.locator('[role="dialog"]').filter({ hasText: 'Delete Modifier Group?' });
    await expect(confirm).toBeVisible({ timeout: 10000 });

    const deleteResponse = page.waitForResponse(
      (r) =>
        /\/backoffice\/catalog\/modifier-groups\/\d+$/.test(new URL(r.url()).pathname) &&
        r.request().method() === 'DELETE',
    );
    await confirm.getByRole('button', { name: 'Yes, delete' }).click();
    expect((await deleteResponse).status()).toBe(409);

    const conflict = page
      .locator('[role="alert"]')
      .filter({ hasText: 'Cannot delete this modifier group.' });
    await expect(conflict).toBeVisible({ timeout: 10000 });
    await expect(conflict).toContainText(PRODUCT_NAME);

    // 409 mengganti tabel dengan state error; muat ulang halaman agar daftar
    // kembali bersih (filter pencarian dipulihkan dari URL).
    await page.reload({ waitUntil: 'networkidle' });
    await expect(groupRow(page)).toBeVisible({ timeout: 15000 });

    // Lepas grup dari produk.
    await page.getByRole('tab', { name: 'Product panel' }).click();
    await selectProductInPanel(page);

    const attachRow = attachRowLocator(page);
    await expect(attachRow).toBeVisible({ timeout: 15000 });
    await attachRow.getByRole('button', { name: 'Remove' }).click();

    const detachResponse = page.waitForResponse(
      (r) =>
        /\/backoffice\/catalog\/products\/\d+\/modifier-groups$/.test(new URL(r.url()).pathname) &&
        r.request().method() === 'PUT',
    );
    await page.getByRole('button', { name: 'Save attachments' }).click();
    expect((await detachResponse).status()).toBe(200);
    await expect(page.locator('[role="status"]')).toContainText('Attachments saved.');

    // Sekarang grup bebas dihapus.
    await page.getByRole('tab', { name: 'Groups' }).click();
    await searchGroup(page);
    await groupRow(page).getByRole('button', { name: 'Delete' }).click();

    const confirmAgain = page
      .locator('[role="dialog"]')
      .filter({ hasText: 'Delete Modifier Group?' });
    await expect(confirmAgain).toBeVisible({ timeout: 10000 });

    const deleteOk = page.waitForResponse(
      (r) =>
        /\/backoffice\/catalog\/modifier-groups\/\d+$/.test(new URL(r.url()).pathname) &&
        r.request().method() === 'DELETE',
    );
    await confirmAgain.getByRole('button', { name: 'Yes, delete' }).click();
    expect((await deleteOk).status()).toBe(200);

    await dismissSuccess(page, 'Modifier group deleted');
    await expect(page.getByText('No modifier groups yet')).toBeVisible({ timeout: 15000 });
  });
});
