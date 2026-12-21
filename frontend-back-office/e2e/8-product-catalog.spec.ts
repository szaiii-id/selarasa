import { test, expect, type Locator, type Page } from '@playwright/test';
import { loginAs, clearBackendCache, uniqueSuffix } from './helpers/session';

// 1x1 PNG transparan: cukup valid untuk aturan `image|dimensions` di backend.
const PNG_BUFFER = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
  'base64',
);

const escapeRegExp = (value: string): string => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

// ==========================================================
// HELPER: Modal berdasarkan judul <h2>/<h3>
// ==========================================================
const dialogByTitle = (page: Page, title: string): Locator =>
  page
    .locator('[role="dialog"]')
    .filter({ has: page.locator('h2, h3').filter({ hasText: title }) })
    .first();

// ==========================================================
// HELPER: Tutup SuccessModal berdasarkan judulnya
// ==========================================================
const dismissSuccess = async (page: Page, title: string): Promise<void> => {
  const success = page.locator('[role="dialog"]').filter({ hasText: title });
  await expect(success).toBeVisible({ timeout: 10000 });
  await success.locator('button:has-text("Got it")').click();
  await expect(success).toBeHidden({ timeout: 10000 });
};

// ==========================================================
// HELPER: Tunggu option select terisi lalu kembalikan value-nya
// ==========================================================
const waitForSelectOption = async (select: Locator, labelPart: string): Promise<string> => {
  let found = '';

  await expect(async () => {
    found = await select.evaluate((el, text) => {
      const options = Array.from((el as HTMLSelectElement).options);
      const match = options.find(
        (option) => option.value !== '' && (option.textContent ?? '').includes(text),
      );
      return match?.value ?? '';
    }, labelPart);
    expect(found).not.toBe('');
  }).toPass({ timeout: 10000 });

  return found;
};

// ==========================================================
// HELPER: Baris tabel berdasarkan teks nama persis
// ==========================================================
const categoryRow = (page: Page, name: string): Locator =>
  page
    .locator('table tbody tr')
    .filter({
      has: page.locator('p.font-bold span.truncate', {
        hasText: new RegExp(`^${escapeRegExp(name)}$`),
      }),
    });

const productRow = (page: Page, name: string): Locator =>
  page
    .locator('table')
    .first()
    .locator('tbody tr')
    .filter({
      has: page.locator('p.font-bold.truncate', {
        hasText: new RegExp(`^${escapeRegExp(name)}$`),
      }),
    });

const variantRow = (page: Page, panel: Locator, name: string): Locator =>
  panel.locator('tbody tr').filter({
    has: page.locator('p.font-bold span.truncate', {
      hasText: new RegExp(`^${escapeRegExp(name)}$`),
    }),
  });

// ==========================================================
// HELPER: Buat kategori menu lewat modal UI
// ==========================================================
const createCategoryViaUi = async (
  page: Page,
  name: string,
  parentName?: string,
): Promise<void> => {
  await page.goto('/catalog/categories', { waitUntil: 'networkidle' });
  await expect(page.locator('h1')).toContainText('Menu Categories');

  await page.getByRole('button', { name: 'Add Category' }).click();
  const dialog = dialogByTitle(page, 'Add Category');
  await expect(dialog).toBeVisible({ timeout: 10000 });

  await dialog.locator('#menu-category-name').fill(name);

  if (parentName) {
    const parentSelect = dialog.locator('#menu-category-parent');
    const parentValue = await waitForSelectOption(parentSelect, parentName);
    await parentSelect.selectOption(parentValue);
  }

  const createResponsePromise = page.waitForResponse(
    (r) =>
      r.url().includes('/backoffice/catalog/product-categories') &&
      r.request().method() === 'POST',
  );
  await dialog.getByRole('button', { name: 'Create category' }).click();

  const createResponse = await createResponsePromise;
  expect(createResponse.status()).toBe(201);

  await dismissSuccess(page, 'Category created');
};

const searchCategories = async (page: Page, term: string): Promise<void> => {
  const input = page.locator('input[placeholder="Search category name…"]');
  await expect(input).toBeVisible();
  await input.fill(term);
};

const searchProducts = async (page: Page, term: string): Promise<void> => {
  const input = page.locator('input[placeholder="Search product or SKU…"]');
  await expect(input).toBeVisible();
  await input.fill(term);
};

// ==========================================================
// HELPER: Buat produk lewat modal UI (opsional dengan foto)
// ==========================================================
interface CreateProductOptions {
  name: string;
  sku: string;
  categoryName: string;
  stockMode?: 'recipe' | 'direct' | 'none';
  isTaxable?: boolean;
  isServiceChargeable?: boolean;
  defaultPrice: string;
  defaultVariantName?: string;
  defaultVariantSku?: string;
  image?: boolean;
}

const createProductViaUi = async (page: Page, options: CreateProductOptions): Promise<void> => {
  await page.goto('/catalog/products', { waitUntil: 'networkidle' });
  await expect(page.locator('h1')).toContainText('Menu Products');

  await page.getByRole('button', { name: 'Add Product' }).click();
  const dialog = dialogByTitle(page, 'Add Product');
  await expect(dialog).toBeVisible({ timeout: 10000 });

  await dialog.locator('#product-name').fill(options.name);
  await dialog.locator('#product-sku').fill(options.sku);

  const categorySelect = dialog.locator('#product-category');
  const categoryValue = await waitForSelectOption(categorySelect, options.categoryName);
  await categorySelect.selectOption(categoryValue);

  await dialog.locator('#product-stock-mode').selectOption(options.stockMode ?? 'recipe');

  if (options.isTaxable === false) {
    await dialog.locator('input[name="is_taxable"]').uncheck();
  }
  if (options.isServiceChargeable === false) {
    await dialog.locator('input[name="is_service_chargeable"]').uncheck();
  }

  await dialog.locator('#product-default-price').fill(options.defaultPrice);

  if (options.defaultVariantName) {
    await dialog.locator('#product-default-variant-name').fill(options.defaultVariantName);
  }
  if (options.defaultVariantSku) {
    await dialog.locator('#product-default-variant-sku').fill(options.defaultVariantSku);
  }

  if (options.image) {
    await dialog.locator('#product-image-input').setInputFiles({
      name: 'e2e-product.png',
      mimeType: 'image/png',
      buffer: PNG_BUFFER,
    });
    await expect(dialog.locator('img[alt="Product photo preview"]')).toBeVisible({ timeout: 5000 });
  }

  const createResponsePromise = page.waitForResponse(
    (r) => r.url().endsWith('/backoffice/catalog/products') && r.request().method() === 'POST',
  );
  const uploadResponsePromise = options.image
    ? page.waitForResponse(
        (r) =>
          /\/backoffice\/catalog\/products\/\d+\/image$/.test(new URL(r.url()).pathname) &&
          r.request().method() === 'POST',
      )
    : null;

  await dialog.getByRole('button', { name: 'Create product' }).click();

  const createResponse = await createResponsePromise;
  expect(createResponse.status()).toBe(201);

  if (uploadResponsePromise) {
    const uploadResponse = await uploadResponsePromise;
    expect(uploadResponse.status()).toBe(200);
  }

  await dismissSuccess(page, 'Product created');
};

// ==========================================================
// HELPER: Buka panel varian dari baris produk
// ==========================================================
const openVariantPanel = async (page: Page, productName: string): Promise<Locator> => {
  const row = productRow(page, productName);
  await expect(row).toBeVisible({ timeout: 10000 });

  const variantsResponsePromise = page.waitForResponse(
    (r) =>
      /\/backoffice\/catalog\/products\/\d+\/variants$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'GET',
  );

  await row.locator('button[title="Variants"]').click();

  const panel = page.locator('section[aria-labelledby="variant-panel-title"]');
  await expect(panel).toBeVisible({ timeout: 10000 });

  const variantsResponse = await variantsResponsePromise;
  expect(variantsResponse.status()).toBe(200);

  await expect(panel.locator('tbody tr').first()).toBeVisible({ timeout: 10000 });

  return panel;
};

// ==========================================================
// HELPER: Tambah varian lewat modal UI
// ==========================================================
const addVariantViaUi = async (
  page: Page,
  panel: Locator,
  options: { name: string; sku: string; price: string },
): Promise<void> => {
  await panel.getByRole('button', { name: 'Add variant' }).click();
  const dialog = dialogByTitle(page, 'Add Variant');
  await expect(dialog).toBeVisible({ timeout: 10000 });

  await dialog.locator('#variant-name').fill(options.name);
  await dialog.locator('#variant-sku').fill(options.sku);
  await dialog.locator('#variant-price').fill(options.price);

  const createResponsePromise = page.waitForResponse(
    (r) =>
      /\/backoffice\/catalog\/products\/\d+\/variants$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'POST',
  );

  await dialog.getByRole('button', { name: 'Create variant' }).click();

  const createResponse = await createResponsePromise;
  expect(createResponse.status()).toBe(201);

  await dismissSuccess(page, 'Variant created');
  await expect(variantRow(page, panel, options.name)).toBeVisible({ timeout: 10000 });
};

// ==========================================================
// HELPER: Buka modal Outlet settings untuk satu varian
// ==========================================================
const openOutletSettings = async (
  page: Page,
  row: Locator,
  variantName: string,
): Promise<Locator> => {
  await row.getByRole('button', { name: `Outlet settings for ${variantName}` }).click();
  const dialog = dialogByTitle(page, 'Outlet settings');
  await expect(dialog).toBeVisible({ timeout: 10000 });
  return dialog;
};

const submitOutletSettings = async (page: Page, dialog: Locator): Promise<void> => {
  const putResponsePromise = page.waitForResponse(
    (r) =>
      /\/backoffice\/catalog\/variants\/\d+\/outlet-settings$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'PUT',
  );

  await dialog.getByRole('button', { name: /Save settings|Assign to outlet/ }).click();

  const putResponse = await putResponsePromise;
  expect(putResponse.status()).toBe(200);

  await dismissSuccess(page, 'Outlet settings saved');
};

// ==========================================================
// SUITE
// ==========================================================
test.describe('Alur Katalog Produk Menu (E2E - Full Journey)', () => {
  test.afterEach(async () => {
    clearBackendCache();
  });

  test.describe('A. ADMIN ROLE JOURNEY (Full Access)', () => {
    test.setTimeout(120_000);

    test.beforeEach(async ({ page }) => {
      await loginAs(page, 'admin');
    });

    // ==========================================
    // 1. KATEGORI 2 LEVEL
    // ==========================================
    test('Kategori menu dua level: induk lalu sub-kategori tampil hierarkis dan level tiga tidak tersedia', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const parentName = `Induk ${suffix}`;
      const childName = `Anak ${suffix}`;

      await createCategoryViaUi(page, parentName);
      await createCategoryViaUi(page, childName, parentName);

      await searchCategories(page, suffix);
      const parent = categoryRow(page, parentName);
      const child = categoryRow(page, childName);
      await expect(parent).toBeVisible({ timeout: 10000 });
      await expect(child).toBeVisible({ timeout: 10000 });

      // Hierarki: induk depth 0, sub-kategori depth 1 dengan badge "Sub".
      await expect(parent).toHaveAttribute('data-depth', '0');
      await expect(child).toHaveAttribute('data-depth', '1');
      await expect(child.getByText('Sub', { exact: true })).toBeVisible();

      // Sub-kategori dirender langsung setelah induknya.
      const rows = page.locator('table tbody tr');
      const rowCount = await rows.count();
      let parentIndex = -1;
      let childIndex = -1;

      for (let i = 0; i < rowCount; i++) {
        const text = (await rows.nth(i).textContent()) ?? '';
        if (text.includes(parentName)) parentIndex = i;
        if (text.includes(childName)) childIndex = i;
      }

      expect(parentIndex).toBeGreaterThanOrEqual(0);
      expect(childIndex).toBe(parentIndex + 1);

      // Guard level ke-3: sub-kategori tidak ditawarkan sebagai induk.
      await page.getByRole('button', { name: 'Add Category' }).click();
      const dialog = dialogByTitle(page, 'Add Category');
      await expect(dialog).toBeVisible({ timeout: 10000 });

      const parentSelect = dialog.locator('#menu-category-parent');
      await expect(parentSelect.locator('option', { hasText: parentName })).toHaveCount(1);
      await expect(parentSelect.locator('option', { hasText: childName })).toHaveCount(0);
      await expect(dialog.getByText('Subcategories cannot become parents.')).toBeVisible();

      await dialog.getByRole('button', { name: 'Cancel' }).click();
      await expect(dialog).toBeHidden({ timeout: 10000 });
    });

    // ==========================================
    // 2. BUAT PRODUK + FOTO
    // ==========================================
    test('Admin membuat produk unik dengan foto, SKU, kategori, mode stok, dan flag pajak/service', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const categoryName = `KatP ${suffix}`;
      const productName = `Produk ${suffix}`;
      const sku = `PRD-${suffix}`;

      await createCategoryViaUi(page, categoryName);
      await createProductViaUi(page, {
        name: productName,
        sku,
        categoryName,
        stockMode: 'direct',
        isTaxable: true,
        isServiceChargeable: false,
        defaultPrice: '28000',
        image: true,
      });

      await searchProducts(page, sku);
      const row = productRow(page, productName);
      await expect(row).toBeVisible({ timeout: 10000 });

      await expect(row).toContainText(sku);
      await expect(row).toContainText(categoryName);
      await expect(row).toContainText('Direct');
      await expect(row.getByText('Tax', { exact: true })).toBeVisible();
      await expect(row.getByText('Service', { exact: true })).toHaveCount(0);
      await expect(row).toContainText('Active');
      await expect(row).toContainText('Available');

      // Foto tersimpan dan tampil di baris produk.
      await expect(row.locator('img')).toHaveAttribute('src', /\/storage\/products\//);
    });

    // ==========================================
    // 3. VARIAN DEFAULT
    // ==========================================
    test('Varian default berpindah ke varian kedua dan varian lama tetap ada', async ({ page }) => {
      const suffix = uniqueSuffix();
      const categoryName = `KatV ${suffix}`;
      const productName = `ProdukV ${suffix}`;
      const sku = `PRV-${suffix}`;
      const defaultVariantName = `Reguler ${suffix}`;
      const secondVariantName = `Large ${suffix}`;

      await createCategoryViaUi(page, categoryName);
      await createProductViaUi(page, {
        name: productName,
        sku,
        categoryName,
        stockMode: 'recipe',
        defaultPrice: '25000',
        defaultVariantName,
        defaultVariantSku: `${sku}-D`,
      });

      await searchProducts(page, sku);
      const panel = await openVariantPanel(page, productName);

      const firstRow = variantRow(page, panel, defaultVariantName);
      const secondRow = variantRow(page, panel, secondVariantName);

      // Produk baru punya satu varian default.
      await expect(panel.locator('tbody tr')).toHaveCount(1);
      await expect(firstRow).toBeVisible();
      await expect(firstRow.getByText('Default', { exact: true })).toBeVisible();

      // Tambah varian kedua.
      await addVariantViaUi(page, panel, {
        name: secondVariantName,
        sku: `${sku}-L`,
        price: '35000',
      });

      await expect(panel.locator('tbody tr')).toHaveCount(2);
      await expect(secondRow).toBeVisible();
      await expect(firstRow.getByText('Default', { exact: true })).toBeVisible();
      await expect(secondRow.getByText('Default', { exact: true })).toHaveCount(0);
      await expect(secondRow.locator('button:has-text("Set default")')).toBeVisible();

      // Pindahkan default ke varian kedua.
      const setDefaultResponsePromise = page.waitForResponse(
        (r) =>
          /\/backoffice\/catalog\/products\/\d+\/variants\/\d+$/.test(new URL(r.url()).pathname) &&
          r.request().method() === 'PUT',
      );

      await secondRow.locator('button:has-text("Set default")').click();

      const setDefaultResponse = await setDefaultResponsePromise;
      expect(setDefaultResponse.status()).toBe(200);
      await dismissSuccess(page, 'Default variant moved');

      await expect(panel.locator('tbody tr')).toHaveCount(2);
      await expect(secondRow.getByText('Default', { exact: true })).toBeVisible({
        timeout: 10000,
      });
      await expect(firstRow).toBeVisible();
      await expect(firstRow.getByText('Default', { exact: true })).toHaveCount(0);
      await expect(firstRow.locator('button:has-text("Set default")')).toBeVisible();
      await expect(secondRow.locator('button:has-text("Set default")')).toHaveCount(0);

      // Reload untuk memastikan perubahan default tersimpan.
      await page.reload({ waitUntil: 'networkidle' });
      await searchProducts(page, sku);
      await expect(productRow(page, productName)).toBeVisible({ timeout: 10000 });

      const reloadedPanel = await openVariantPanel(page, productName);
      await expect(reloadedPanel.locator('tbody tr')).toHaveCount(2);
      await expect(
        variantRow(page, reloadedPanel, secondVariantName)
          .getByText('Default', { exact: true }),
      ).toBeVisible();
      await expect(
        variantRow(page, reloadedPanel, defaultVariantName)
          .getByText('Default', { exact: true }),
      ).toHaveCount(0);
    });

    // ==========================================
    // 4. HARGA OUTLET & SOLD OUT
    // ==========================================
    test('Admin mengatur harga outlet, menandai varian sold out beralasan, lalu mengaktifkannya kembali', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const categoryName = `KatO ${suffix}`;
      const productName = `ProdukO ${suffix}`;
      const sku = `PRO-${suffix}`;
      const variantName = `Reguler ${suffix}`;
      const reason = `Stok habis ${suffix}`;

      await createCategoryViaUi(page, categoryName);
      await createProductViaUi(page, {
        name: productName,
        sku,
        categoryName,
        stockMode: 'none',
        defaultPrice: '25000',
        defaultVariantName: variantName,
        defaultVariantSku: `${sku}-D`,
      });

      await searchProducts(page, sku);
      const panel = await openVariantPanel(page, productName);
      const row = variantRow(page, panel, variantName);
      await expect(row).toBeVisible();

      await expect(row.locator('[data-testid="outlet-price"]')).toContainText('25.000');
      await expect(row.locator('[data-testid="outlet-status"]')).toContainText('Available');
      await expect(row.locator('[data-testid="variant-effective"]')).toContainText('Sellable');

      // 1) Set harga outlet 32000.
      let dialog = await openOutletSettings(page, row, variantName);
      await dialog.locator('#outlet-price').fill('32000');
      await expect(dialog.locator('#outlet-price-hint')).toContainText('Sent as 32000.00');
      await submitOutletSettings(page, dialog);

      await expect(row.locator('[data-testid="outlet-price"]')).toContainText('32.000');
      await expect(row.locator('[data-testid="outlet-status"]')).toContainText('Available');
      await expect(row.locator('[data-testid="variant-effective"]')).toContainText('Sellable');

      // 2) Tandai sold out dengan alasan.
      dialog = await openOutletSettings(page, row, variantName);
      await expect(dialog.locator('#outlet-price')).toHaveValue('32.000');

      await dialog.locator('#outlet-available').uncheck();
      await expect(dialog.locator('#outlet-reason')).toBeEnabled();
      await dialog.locator('#outlet-reason').fill(reason);

      const statusPreview = dialog.locator('[role="status"]');
      await expect(statusPreview).toContainText('Not sellable at this outlet');
      await expect(statusPreview).toContainText('it is marked unavailable at this outlet');
      await submitOutletSettings(page, dialog);

      await expect(row.locator('[data-testid="outlet-status"]')).toContainText('Unavailable');
      await expect(row).toContainText(reason);
      await expect(row.locator('[data-testid="variant-effective"]')).toContainText('Sold out');
      await expect(row.locator('[data-testid="outlet-price"]')).toContainText('32.000');
      await expect(productRow(page, productName)).toContainText('Sold out');

      // 3) Aktifkan kembali tanpa alasan.
      dialog = await openOutletSettings(page, row, variantName);
      await dialog.locator('#outlet-available').check();

      await expect(dialog.locator('#outlet-reason')).toBeDisabled();
      await expect(dialog.locator('#outlet-reason')).toHaveValue('');
      await expect(dialog.locator('[role="status"]')).toContainText('Sellable at this outlet');

      await submitOutletSettings(page, dialog);

      await expect(row.locator('[data-testid="outlet-status"]')).toContainText('Available');
      await expect(row.locator('[data-testid="variant-effective"]')).toContainText('Sellable');
      await expect(row).not.toContainText(reason);
      await expect(productRow(page, productName)).toContainText('Available');
    });

    // ==========================================
    // 5a. PROTEKSI HAPUS KATEGORI — MASIH PUNYA ANAK
    // ==========================================
    test('Menghapus kategori yang masih punya sub-kategori ditolak 409 dan kategori tetap ada', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const parentName = `IndukD ${suffix}`;
      const childName = `AnakD ${suffix}`;

      await createCategoryViaUi(page, parentName);
      await createCategoryViaUi(page, childName, parentName);

      await searchCategories(page, parentName);
      const parent = categoryRow(page, parentName);
      await expect(parent).toBeVisible({ timeout: 10000 });

      await parent.locator('button[title="Delete"]').click();
      const confirm = dialogByTitle(page, 'Delete Category?');
      await expect(confirm).toBeVisible({ timeout: 10000 });

      const deleteResponsePromise = page.waitForResponse(
        (r) =>
          r.url().includes('/backoffice/catalog/product-categories/') &&
          r.request().method() === 'DELETE',
      );

      await confirm.getByRole('button', { name: 'Yes, delete' }).click();

      const deleteResponse = await deleteResponsePromise;
      expect(deleteResponse.status()).toBe(409);

      await expect(confirm).toBeHidden({ timeout: 10000 });

      const alert = page
        .locator('[role="alert"]')
        .filter({ hasText: 'Cannot delete this category.' });
      await expect(alert).toBeVisible({ timeout: 10000 });
      await expect(alert).toContainText(parentName);
      await expect(alert).toContainText('still has subcategories');

      // Konflik 409 menggantikan tabel dengan pesan error; setelah reload
      // daftar dimuat ulang dan kedua kategori harus tetap ada.
      await page.reload({ waitUntil: 'networkidle' });
      await searchCategories(page, suffix);
      await expect(categoryRow(page, parentName)).toBeVisible({ timeout: 10000 });
      await expect(categoryRow(page, childName)).toBeVisible({ timeout: 10000 });
    });

    // ==========================================
    // 5b. PROTEKSI HAPUS KATEGORI — MASIH DIPAKAI PRODUK
    // ==========================================
    test('Menghapus kategori yang masih dipakai produk ditolak 409 dan kategori tetap ada', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const categoryName = `KatD ${suffix}`;
      const productName = `ProdukD ${suffix}`;
      const sku = `PRD-${suffix}`;

      await createCategoryViaUi(page, categoryName);
      await createProductViaUi(page, {
        name: productName,
        sku,
        categoryName,
        stockMode: 'direct',
        defaultPrice: '15000',
      });

      await page.goto('/catalog/categories', { waitUntil: 'networkidle' });
      await searchCategories(page, categoryName);

      const category = categoryRow(page, categoryName);
      await expect(category).toBeVisible({ timeout: 10000 });

      await category.locator('button[title="Delete"]').click();
      const confirm = dialogByTitle(page, 'Delete Category?');
      await expect(confirm).toBeVisible({ timeout: 10000 });

      const deleteResponsePromise = page.waitForResponse(
        (r) =>
          r.url().includes('/backoffice/catalog/product-categories/') &&
          r.request().method() === 'DELETE',
      );

      await confirm.getByRole('button', { name: 'Yes, delete' }).click();

      const deleteResponse = await deleteResponsePromise;
      expect(deleteResponse.status()).toBe(409);

      await expect(confirm).toBeHidden({ timeout: 10000 });

      const alert = page
        .locator('[role="alert"]')
        .filter({ hasText: 'Cannot delete this category.' });
      await expect(alert).toBeVisible({ timeout: 10000 });
      await expect(alert).toContainText(categoryName);
      await expect(alert).toContainText('still used by products');

      await page.reload({ waitUntil: 'networkidle' });
      await searchCategories(page, categoryName);
      await expect(categoryRow(page, categoryName)).toBeVisible({ timeout: 10000 });
    });
  });

  // ==========================================================
  // B. INVENTORY ROLE — READ ONLY
  // ==========================================================
  test.describe('B. INVENTORY ROLE JOURNEY (Read Only)', () => {
    test.setTimeout(120_000);

    // ==========================================
    // 6. INVENTORY READ-ONLY DI KATALOG PRODUK
    // ==========================================
    test('Role inventory hanya bisa membaca katalog produk tanpa tombol tulis, kolom harga, atau form edit', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const categoryName = `KatI ${suffix}`;
      const productName = `ProdukI ${suffix}`;
      const sku = `PRI-${suffix}`;
      const variantName = `Reguler ${suffix}`;

      // Siapkan kategori + produk unik sebagai admin (UI), lalu ganti ke inventory.
      await loginAs(page, 'admin');
      await createCategoryViaUi(page, categoryName);
      await createProductViaUi(page, {
        name: productName,
        sku,
        categoryName,
        stockMode: 'recipe',
        defaultPrice: '29000',
        defaultVariantName: variantName,
        defaultVariantSku: `${sku}-D`,
      });

      await loginAs(page, 'inventory');
      await page.goto('/catalog/products', { waitUntil: 'networkidle' });
      await expect(page.locator('h1')).toContainText('Menu Products');
      await expect(page.getByText('Inventory access is read-only.')).toBeVisible();

      await searchProducts(page, sku);
      const row = productRow(page, productName);
      await expect(row).toBeVisible({ timeout: 10000 });

      // Tidak ada tombol tulis produk.
      await expect(page.getByRole('button', { name: 'Add Product' })).toHaveCount(0);
      await expect(page.locator('button[title="Edit"]')).toHaveCount(0);
      await expect(page.locator('button[title="Delete"]')).toHaveCount(0);
      await expect(page.locator('button[title="Variants"]')).toHaveCount(1);

      // Tidak ada form edit produk yang terbuka.
      await expect(page.locator('#product-name')).toHaveCount(0);
      await expect(page.locator('[role="dialog"]')).toHaveCount(0);

      // Tabel produk tidak punya kolom harga.
      const productHeaders = await page
        .locator('table')
        .first()
        .locator('thead th')
        .allTextContents();
      expect(productHeaders.join(' | ')).not.toMatch(/Template price|Outlet price/i);

      // Panel varian untuk produk baru kami: hanya info availability, tanpa harga/aksi.
      const panel = await openVariantPanel(page, productName);
      await expect(panel.locator('[data-testid="outlet-price"]')).toHaveCount(0);

      const panelHeaders = (await panel.locator('thead th').allTextContents()).map((text) =>
        text.trim(),
      );
      expect(panelHeaders).toContain('Variant');
      expect(panelHeaders).toContain('Outlet');
      expect(panelHeaders).toContain('Status');
      expect(panelHeaders).not.toContain('Template price');
      expect(panelHeaders).not.toContain('Outlet price');
      expect(panelHeaders).not.toContain('Actions');

      const variant = variantRow(page, panel, variantName);
      await expect(variant).toBeVisible({ timeout: 10000 });
      await expect(variant.locator('[data-testid="outlet-status"]')).toContainText('Available');
      await expect(variant.locator('[data-testid="variant-effective"]')).toContainText('Sellable');

      await expect(panel.getByRole('button', { name: 'Add variant' })).toHaveCount(0);
      await expect(
        panel.locator('button', {
          hasText: /Set default|Edit|Deactivate|Activate|Delete|outlet/i,
        }),
      ).toHaveCount(0);
      await expect(panel.locator('input, select, textarea')).toHaveCount(0);

      // Tidak ada nominal rupiah yang bocor di panel (resource inventory tanpa price).
      await expect(panel).not.toContainText('Rp');
      await expect(panel).not.toContainText('29.000');
      await expect(page.locator('[role="dialog"]')).toHaveCount(0);

      // Halaman kategori menu juga read-only untuk inventory.
      await page.goto('/catalog/categories', { waitUntil: 'networkidle' });
      await expect(page.locator('h1')).toContainText('Menu Categories');
      await expect(page.getByText('Inventory access is read-only.')).toBeVisible();
      await expect(page.getByRole('button', { name: 'Add Category' })).toHaveCount(0);
      await expect(page.locator('button[title="Edit"]')).toHaveCount(0);
      await expect(page.locator('button[title="Delete"]')).toHaveCount(0);
    });
  });
});
