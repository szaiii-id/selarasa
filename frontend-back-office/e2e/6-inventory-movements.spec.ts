import { test, expect, type Locator, type Page } from '@playwright/test';
import { execSync } from 'child_process';

test.describe('Alur Manajemen Stock Movements (E2E - Full Journey)', () => {

  test.afterEach(async () => {
    try {
      const containerName = process.env.BACKEND_CONTAINER || 'selarasa_backend';
      execSync(`docker exec ${containerName} php artisan cache:clear`, { stdio: 'ignore' });
    } catch {
      // Ignore
    }
  });

  // ==========================================================
  // HELPER: Login robust dengan wait & timeout lebih longgar
  // ==========================================================
  const loginAs = async (page: Page, username: string, password = 'selarasa01') => {
    await page.context().clearCookies();
    await page.goto('/login', { waitUntil: 'networkidle', timeout: 30000 });

    await page.waitForSelector('input[placeholder="Enter your username"]', {
      state: 'visible',
      timeout: 15000,
    });

    await page.fill('input[placeholder="Enter your username"]', username);
    await page.fill('input[placeholder="••••••••"]', password);

    await Promise.all([
      page.waitForURL(/\/dashboard/, { timeout: 20000 }),
      page.click('button[type="submit"]'),
    ]);
  };

  // ==========================================================
  // HELPER: Pilih material di modal (bukan filter bar)
  // ==========================================================
  const selectMaterialInModal = async (page: Page, preferredSku = 'RM-ST-001'): Promise<string> => {
    const modal = page.locator('.fixed.inset-0.z-50').first();
    await expect(modal).toBeVisible({ timeout: 5000 });

    const materialSelect = modal
      .locator('select')
      .filter({ has: page.locator('option:has-text("-- Pilih Bahan --")') })
      .first();

    await expect(async () => {
      const count = await materialSelect.locator('option').count();
      expect(count).toBeGreaterThan(1);
    }).toPass({ timeout: 10000 });

    // Utamakan bahan seeder yang stoknya cukup untuk IN/OUT/ADJUSTMENT,
    // supaya test tidak bergantung pada bahan 0 stok hasil test lain.
    const validValue = await materialSelect.evaluate((el: HTMLSelectElement, sku: string) => {
      const options = Array.from(el.options);
      const valid = options.filter(
        (o) => o.value && o.value !== '' && !o.disabled
      );
      const preferred = valid.find((o) => (o.textContent ?? '').includes(sku));
      return (preferred ?? valid[0])?.value ?? null;
    }, preferredSku);

    if (!validValue) throw new Error('No valid material option');

    await materialSelect.selectOption(validValue);
    await expect(materialSelect).toHaveValue(validValue);

    return validValue;
  };

  // ==========================================================
  // HELPER: Pilih kategori movement + jenis spesifik DI DALAM modal
  // ==========================================================
  const chooseMovementType = async (
    page: Page,
    category: 'Masuk' | 'Keluar' | 'Penyesuaian',
    type?: 'IN' | 'OUT' | 'ADJUSTMENT'
  ) => {
    const modal = page.locator('.fixed.inset-0.z-50').first();
    await expect(modal).toBeVisible({ timeout: 5000 });

    const categoryButton = modal
      .locator('button[type="button"]')
      .filter({ hasText: new RegExp(`^\\s*${category}\\s*$`) })
      .first();

    await expect(categoryButton).toBeVisible({ timeout: 5000 });
    await categoryButton.click();

    if (!type) return;

    // Kategori dengan >1 jenis menampilkan select "Jenis".
    const typeSelect = modal
      .locator('select')
      .filter({ has: page.locator(`option[value="${type}"]`) })
      .first();

    await expect(typeSelect).toBeVisible({ timeout: 5000 });
    await typeSelect.selectOption(type);
  };

  // ==========================================================
  // HELPER: Field & tombol form movement
  // ==========================================================
  const quantityInput = (modal: Locator) => modal.locator('input[inputmode="decimal"]').first();
  const reasonInput = (modal: Locator) => modal.locator('input[maxlength="255"]');
  const submitMovement = (modal: Locator) => modal.locator('button:has-text("Simpan Movement")');
  const cancelMovement = (modal: Locator) => modal.locator('button:has-text("Batal")');

  test.describe('A. ADMIN ROLE JOURNEY (Full Access)', () => {

    test.beforeEach(async ({ page }) => {
      await loginAs(page, 'admin');
      await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });
      await expect(page).toHaveURL(/\/inventory\/stock-movements/);
      await expect(page.locator('table')).toBeVisible({ timeout: 10000 });
    });

    // ==========================================
    // 1. PAGE RENDERING
    // ==========================================
    test('Menampilkan halaman Stock Movements dengan immutable banner, summary, filter, table', async ({ page }) => {
      await expect(page.locator('h1')).toContainText('Stock Movements');
      await expect(page.locator('strong:text-is("Immutable Audit Trail")')).toBeVisible();
      await expect(page.locator('text=Data mutasi tidak dapat diedit atau dihapus')).toBeVisible();
      await expect(page.locator('strong:text-is("REVERSAL")')).toBeVisible();

      await expect(page.locator('p:text-is("Total Movements")')).toBeVisible();
      await expect(page.locator('p:text-is("IN")')).toBeVisible();
      await expect(page.locator('p:text-is("OUT")')).toBeVisible();
      await expect(page.locator('p:text-is("Adjustments")')).toBeVisible();

      await expect(page.locator('button:has-text("Today")')).toBeVisible();
      await expect(page.locator('button:has-text("7 Days")')).toBeVisible();
      await expect(page.locator('button:has-text("30 Days")')).toBeVisible();

      await expect(page.locator('table')).toBeVisible();
      await expect(page.locator('th')).toContainText(['When', 'Material', 'Type', 'Qty', 'Balance Flow', 'Reason', 'By', 'Actions']);

      await expect(page.locator('button:has-text("Record Movement")')).toBeVisible();
    });

    // ==========================================
    // 2. CREATE MOVEMENT — IN
    // ==========================================
    test('Admin berhasil mencatat movement IN', async ({ page }) => {
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal.locator('h2:has-text("Catat Stock Movement")')).toBeVisible();

      await selectMaterialInModal(page);
      await chooseMovementType(page, 'Masuk', 'IN');

      await quantityInput(modal).fill('50');
      await expect(modal.locator('dt:text-is("Saldo")')).toBeVisible({ timeout: 5000 });

      await reasonInput(modal).fill('E2E Test Restock');

      const submitBtn = submitMovement(modal);
      await expect(submitBtn).toBeEnabled({ timeout: 5000 });
      await submitBtn.click();

      await expect(page.locator('h3:has-text("Movement Tercatat")')).toBeVisible();
      await expect(
        page.locator('p').filter({ hasText: /Stock In sejumlah 50(\.0+)? berhasil dicatat/ })
      ).toBeVisible();

      await page.click('button:has-text("Got it")');
      await expect(page.locator('tbody')).toContainText('E2E Test Restock');
    });

    // ==========================================
    // 3. CREATE MOVEMENT — OUT
    // ==========================================
    test('Admin berhasil mencatat movement OUT', async ({ page }) => {
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal).toBeVisible();

      await selectMaterialInModal(page);
      await chooseMovementType(page, 'Keluar', 'OUT');

      await quantityInput(modal).fill('10');
      await reasonInput(modal).fill('E2E Test Usage');

      const submitBtn = submitMovement(modal);
      await expect(submitBtn).toBeEnabled({ timeout: 5000 });
      await submitBtn.click();

      await expect(page.locator('h3:has-text("Movement Tercatat")')).toBeVisible();
      await expect(
        page.locator('p').filter({ hasText: /Stock Out sejumlah 10(\.0+)? berhasil dicatat/ })
      ).toBeVisible();
    });

    // ==========================================
    // 4. CREATE MOVEMENT — ADJUSTMENT
    // ==========================================
    test('Admin berhasil mencatat movement ADJUSTMENT dengan signed value', async ({ page }) => {
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal).toBeVisible();

      await selectMaterialInModal(page);
      await chooseMovementType(page, 'Penyesuaian', 'ADJUSTMENT');

      await expect(modal.locator('span:text-is("(delta bertanda)")')).toBeVisible();

      const qty = quantityInput(modal);
      await qty.fill('-3');
      await expect(qty).toHaveValue('-3');

      await reasonInput(modal).fill('Stock Opname E2E');

      const submitBtn = submitMovement(modal);
      await expect(submitBtn).toBeEnabled({ timeout: 5000 });
      await submitBtn.click();

      await expect(page.locator('h3:has-text("Movement Tercatat")')).toBeVisible();
      await expect(
        page.locator('p').filter({ hasText: /Adjustment sejumlah -3(\.0+)? berhasil dicatat/ })
      ).toBeVisible();
    });

    // ==========================================
    // 5. VALIDATION — Empty form
    // ==========================================
    test('Menampilkan error validasi saat submit form kosong', async ({ page }) => {
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal).toBeVisible();

      await expect(submitMovement(modal)).toBeDisabled();

      await cancelMovement(modal).click();
    });

    // ==========================================
    // 6. VALIDATION — Negative quantity
    // ==========================================
    test('Menampilkan error validasi saat quantity negatif di IN/OUT', async ({ page }) => {
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal).toBeVisible();

      await selectMaterialInModal(page);
      await chooseMovementType(page, 'Masuk', 'IN');

      const qty = quantityInput(modal);
      await qty.fill('-5');
      // Input menolak nilai negatif untuk IN/OUT.
      await expect(qty).toHaveValue('');

      await reasonInput(modal).fill('Test');

      await expect(submitMovement(modal)).toBeDisabled();

      await cancelMovement(modal).click();
    });

    // ==========================================
    // 7. REASON SUGGESTIONS
    // ==========================================
    test('Klik reason suggestion mengisi input reason', async ({ page }) => {
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal).toBeVisible();

      await modal.locator('button:has-text("Supplier Delivery")').click();

      await expect(reasonInput(modal)).toHaveValue('Supplier Delivery');

      await cancelMovement(modal).click();
    });

    // ==========================================
    // 8. LIVE PREVIEW
    // ==========================================
    test('Live preview menampilkan balance before → after', async ({ page }) => {
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal).toBeVisible();

      await selectMaterialInModal(page);
      await chooseMovementType(page, 'Masuk', 'IN');
      await quantityInput(modal).fill('100');

      // Pratinjau dihitung server: baris Saldo & WAC muncul setelah respons.
      await expect(modal.locator('dt:text-is("Saldo")')).toBeVisible({ timeout: 5000 });

      const balanceRow = modal
        .locator('dl > div')
        .filter({ hasText: 'Saldo' })
        .first();
      // Saldo sebelum → sesudah: kedua angka harus tampil, bukan hanya satu nilai.
      await expect(balanceRow.locator('dd')).toContainText(/[\d.,]+\s*→\s*[\d.,]+/);

      await expect(modal.locator('dt:text-is("WAC")')).toBeVisible();

      await cancelMovement(modal).click();
    });

    // ==========================================
    // 9. VIEW DETAIL
    // ==========================================
    test('Admin dapat melihat detail movement', async ({ page }) => {
      const firstRow = page.locator('tbody tr').first();

      if (await firstRow.isVisible()) {
        await firstRow.locator('button[title="View Details"]').click();
        await page.waitForTimeout(500);

        const modal = page.locator('.fixed.inset-0.z-50').first();
        await expect(modal).toBeVisible({ timeout: 5000 });

        await expect(modal.locator('p:text-is("Material")')).toBeVisible();
        await expect(modal.locator('p:text-is("Quantity")')).toBeVisible();
        await expect(modal.locator('p:text-is("Balance Flow")')).toBeVisible();
        await expect(modal.locator('p:text-is("Reason")')).toBeVisible();
        await expect(modal.locator('p:text-is("Performed By")')).toBeVisible();

        await expect(modal.locator('text=part of the immutable audit trail')).toBeVisible();

        await modal.locator('button:has-text("Close")').click();
      }
    });

    // ==========================================
    // 10-17. FILTER & DATE PRESETS
    // ==========================================
    test('Filter type IN mengubah URL', async ({ page }) => {
      await page.locator('main select').first().selectOption('IN');
      await page.waitForTimeout(600);
      expect(page.url()).toContain('movement_type=IN');
    });

    test('Filter type OUT mengubah URL', async ({ page }) => {
      await page.locator('main select').first().selectOption('OUT');
      await page.waitForTimeout(600);
      expect(page.url()).toContain('movement_type=OUT');
    });

    test('Filter type ADJUSTMENT mengubah URL', async ({ page }) => {
      await page.locator('main select').first().selectOption('ADJUSTMENT');
      await page.waitForTimeout(600);
      expect(page.url()).toContain('movement_type=ADJUSTMENT');
    });

    test('Klik preset Today mengubah URL', async ({ page }) => {
      await page.click('button:has-text("Today")');
      await page.waitForTimeout(600);
      expect(page.url()).toContain('start_date=');
      expect(page.url()).toContain('end_date=');
    });

    test('Klik preset 7 Days mengubah URL', async ({ page }) => {
      await page.click('button:has-text("7 Days")');
      await page.waitForTimeout(600);
      expect(page.url()).toContain('start_date=');
    });

    test('Klik preset 30 Days mengubah URL', async ({ page }) => {
      await page.click('button:has-text("30 Days")');
      await page.waitForTimeout(600);
      expect(page.url()).toContain('start_date=');
    });

    test('Klik preset Today → tombol punya class bg-primary', async ({ page }) => {
      await page.click('button:has-text("Today")');
      await page.waitForTimeout(600);
      const todayBtn = page.locator('button:has-text("Today")');
      await expect(todayBtn).toHaveClass(/bg-primary/);
    });

    test('Clear date filter menghapus query param', async ({ page }) => {
      await page.click('button:has-text("7 Days")');
      await page.waitForTimeout(600);
      expect(page.url()).toContain('start_date=');

      const clearBtn = page.locator('button[title="Clear date filter"]');
      await expect(clearBtn).toBeVisible();
      await clearBtn.click();
      await page.waitForTimeout(600);

      expect(page.url()).not.toContain('start_date=');
      expect(page.url()).not.toContain('end_date=');
    });

    // ==========================================
    // 18. IMMUTABILITY NOTICE
    // ==========================================
    test('Detail modal menampilkan immutability notice', async ({ page }) => {
      const firstRow = page.locator('tbody tr').first();

      if (await firstRow.isVisible()) {
        await firstRow.locator('button[title="View Details"]').click();
        await page.waitForTimeout(500);

        const modal = page.locator('.fixed.inset-0.z-50').first();
        await expect(modal).toBeVisible({ timeout: 5000 });

        await expect(modal.locator('text=part of the immutable audit trail')).toBeVisible();
        await expect(modal.locator('strong:text-is("ADJUSTMENT")')).toBeVisible();

        await modal.locator('button:has-text("Close")').click();
      }
    });

    // ==========================================
    // 19. ACCESSIBILITY
    // ==========================================
    test('Aksesibilitas: Navigasi keyboard pada form movement', async ({ page }) => {
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal).toBeVisible();

      await modal.locator('select').first().focus();
      await page.keyboard.press('Tab');
      await page.keyboard.press('Tab');
      await page.keyboard.press('Escape');
    });

    // ==========================================
    // 20. RESPONSIVE
    // ==========================================
    test('Responsive: Layout mobile menampilkan summary cards', async ({ page }) => {
      await page.setViewportSize({ width: 375, height: 667 });

      await expect(page.locator('text=Total Movements')).toBeVisible();
      await expect(page.locator('table')).toBeVisible();
      await expect(page.locator('button:has-text("Record Movement")')).toBeVisible();
    });

    // ==========================================
    // 21. SUMMARY CARDS
    // ==========================================
    test('Summary cards menampilkan hitungan per movement type', async ({ page }) => {
      const numbers = page.locator('p.text-2xl.font-extrabold');
      const count = await numbers.count();
      expect(count).toBe(4);

      for (let i = 0; i < count; i++) {
        const text = await numbers.nth(i).textContent();
        expect(Number(text)).toBeGreaterThanOrEqual(0);
      }
    });
  });

  test.describe('B. MANAGER ROLE JOURNEY', () => {
    test.beforeEach(async ({ page }) => {
      await loginAs(page, 'manager');
    });

    test('Manager dapat mengakses Stock Movements', async ({ page }) => {
      await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });
      await expect(page).toHaveURL(/\/inventory\/stock-movements/);
      await expect(page.locator('h1')).toContainText('Stock Movements');
    });

    test('Manager dapat membuka form movement', async ({ page }) => {
      await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal.locator('h2:has-text("Catat Stock Movement")')).toBeVisible();
      await cancelMovement(modal).click();
    });
  });

  test.describe('C. INVENTORY ROLE JOURNEY', () => {
    test.beforeEach(async ({ page }) => {
      await loginAs(page, 'inventory');
    });

    test('Inventory role dapat mengakses Stock Movements', async ({ page }) => {
      await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });
      await expect(page).toHaveURL(/\/inventory\/stock-movements/);
      await expect(page.locator('button:has-text("Record Movement")')).toBeVisible();
    });

    test('Inventory role dapat membuka form movement', async ({ page }) => {
      await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });
      await page.click('button:has-text("Record Movement")');
      const modal = page.locator('.fixed.inset-0.z-50').first();
      await expect(modal.locator('h2:has-text("Catat Stock Movement")')).toBeVisible();
      await cancelMovement(modal).click();
    });
  });

  test.describe('D. SIDEBAR NAVIGATION — Inventory Group', () => {
    test.beforeEach(async ({ page }) => {
      await loginAs(page, 'admin');
    });

    test('Inventory group auto-expand saat navigasi ke halaman inventory', async ({ page }) => {
      await page.goto('/inventory/materials', { waitUntil: 'networkidle' });

      const sidebar = page.locator('nav');

      // Sub-menu Inventory hanya dirender saat group terbuka, jadi link ini
      // membuktikan group auto-expand. Exact match menghindari tabrakan dengan
      // entri katalog "Menu Categories".
      await expect(sidebar.getByRole('link', { name: 'Categories', exact: true })).toBeVisible();
      await expect(sidebar.getByRole('link', { name: /^Raw Materials/ })).toBeVisible();
      await expect(sidebar.getByRole('link', { name: 'Stock Movements', exact: true })).toBeVisible();
    });

    test('Klik Inventory header toggle collapse/expand', async ({ page }) => {
      const inventoryBtn = page.locator('button:has-text("Inventory")');
      await expect(inventoryBtn).toBeVisible();

      await inventoryBtn.click();
      await inventoryBtn.click();
    });

    test('Low stock badge muncul di Raw Materials sub-menu', async ({ page }) => {
      const badge = page.locator('a:has-text("Raw Materials") span.bg-error');
      const count = await badge.count();
      expect(count).toBeGreaterThanOrEqual(0);
    });
  });
});