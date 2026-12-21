import { test, expect, type Locator, type Page } from '@playwright/test';
import { loginAs, clearBackendCache, uniqueSuffix } from './helpers/session';

/**
 * Spec 7 - Inventory lanjutan: satuan/konversi berantai, pembelian berbiaya,
 * anomali biaya >30% (202) + approval manager, reversal, dan gating valuasi.
 *
 * Tidak menduplikasi 6-inventory-movements.spec.ts (legacy IN/OUT/ADJUSTMENT,
 * preview saldo, filter, detail modal). Semua data dibuat unik per test dan
 * tidak ada baris ledger/revisi yang dihapus manual (immutable).
 */

test.describe('Alur Inventory Lanjutan (E2E - Full Journey)', () => {
  test.afterEach(async () => {
    clearBackendCache();
  });

  // ==========================================================
  // HELPERS
  // ==========================================================
  const dialogByTitle = (page: Page, title: string): Locator =>
    page
      .locator('[role="dialog"]')
      .filter({ has: page.locator('h2, h3').filter({ hasText: title }) })
      .first();

  /** Panel modal yang tidak memakai role="dialog" (MaterialFormModal). */
  const panelByTitle = (page: Page, title: string): Locator =>
    page
      .locator('.fixed.inset-0')
      .filter({ has: page.locator('h3').filter({ hasText: title }) })
      .first();

  const dismissSuccess = async (page: Page, title: string): Promise<void> => {
    const success = page
      .locator('[role="dialog"]')
      .filter({ has: page.locator('h3').filter({ hasText: title }) })
      .first();
    await expect(success).toBeVisible({ timeout: 10000 });
    await success.getByRole('button', { name: /Got it|Selesai|Tutup/i }).last().click();
    await expect(success).toBeHidden({ timeout: 10000 });
  };

  /** Value option pertama yang valid (bukan placeholder) pada sebuah select. */
  const firstRealOption = async (select: Locator): Promise<string> => {
    let value = '';
    await expect(async () => {
      value = await select.evaluate((el) =>
        Array.from((el as HTMLSelectElement).options).find((o) => o.value !== '' && !o.disabled)
          ?.value ?? '',
      );
      expect(value).not.toBe('');
    }).toPass({ timeout: 10000 });
    return value;
  };

  /** Value option yang teksnya memuat label tertentu (mis. kode satuan). */
  const optionValueByText = async (select: Locator, text: string): Promise<string> => {
    let value = '';
    await expect(async () => {
      value = await select.evaluate((el, needle) => {
        const options = Array.from((el as HTMLSelectElement).options);
        return options.find((o) => o.value !== '' && (o.textContent ?? '').includes(needle))
          ?.value ?? '';
      }, text);
      expect(value).not.toBe('');
    }).toPass({ timeout: 10000 });
    return value;
  };

  /**
   * Value option dengan kode satuan persis di awal teks ("L — Liter" cocok,
   * "KALENG — Kaleng" tidak). Substring biasa akan salah pilih di data CI.
   */
  const optionValueByCode = async (select: Locator, code: string): Promise<string> => {
    let value = '';
    await expect(async () => {
      value = await select.evaluate((el, wanted) => {
        const options = Array.from((el as HTMLSelectElement).options);
        return options.find(
          (o) => o.value !== '' && (o.textContent ?? '').trim().split(/\s+/)[0] === wanted,
        )?.value ?? '';
      }, code);
      expect(value).not.toBe('');
    }).toPass({ timeout: 10000 });
    return value;
  };

  const openUnitsPage = async (page: Page, tab?: 'global' | 'ingredient'): Promise<void> => {
    await page.goto('/inventory/units', { waitUntil: 'networkidle' });
    await expect(page.locator('h1')).toContainText('Satuan');
    if (tab) {
      await page
        .getByRole('tab', { name: tab === 'global' ? 'Konversi Global' : 'Konversi Per Bahan' })
        .click();
    }
  };

  const createUnitViaUi = async (
    page: Page,
    unit: { code: string; name: string; dimension: 'mass' | 'volume' | 'count' },
  ): Promise<void> => {
    await openUnitsPage(page);
    await page.getByRole('button', { name: 'Tambah Satuan' }).click();

    const dialog = dialogByTitle(page, 'Tambah Satuan');
    await expect(dialog).toBeVisible({ timeout: 10000 });

    await dialog.locator('input[placeholder="cth. KARTON"]').fill(unit.code);
    await dialog.locator('input[placeholder="cth. Karton"]').fill(unit.name);

    const dimensionSelect = dialog.locator('select').first();
    const dimensionValue = await optionValueByText(
      dimensionSelect,
      unit.dimension === 'mass' ? 'Massa' : unit.dimension === 'volume' ? 'Volume' : 'Jumlah',
    );
    await dimensionSelect.selectOption(dimensionValue);

    await dialog.getByRole('button', { name: 'Tambah Satuan' }).click();
    await dismissSuccess(page, 'Satuan Dibuat');
  };

  const createConversionViaUi = async (
    page: Page,
    conversion: { from: string; to: string; multiplier: string },
    tab: 'global' | 'ingredient' = 'global',
  ): Promise<void> => {
    await openUnitsPage(page, tab);
    await page.getByRole('button', { name: 'Tambah Konversi' }).click();

    const dialog = dialogByTitle(page, 'Tambah Konversi');
    await expect(dialog).toBeVisible({ timeout: 10000 });

    const selects = dialog.locator('select');
    const fromSelect = selects.nth(0);
    const toSelect = selects.nth(1);

    await fromSelect.selectOption(await optionValueByText(fromSelect, conversion.from));
    await toSelect.selectOption(await optionValueByText(toSelect, conversion.to));
    await dialog.locator('input[placeholder="12"]').fill(conversion.multiplier);

    await dialog.getByRole('button', { name: 'Tambah Konversi' }).click();
  };

  const createMaterialViaUi = async (
    page: Page,
    material: { sku: string; name: string; baseUnit: string },
  ): Promise<void> => {
    await page.goto('/inventory/materials', { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: 'Add Material' }).click();

    const panel = panelByTitle(page, 'Add New Material');
    await expect(panel).toBeVisible({ timeout: 10000 });

    await panel.locator('input[placeholder="RM-0012-APF"]').fill(material.sku);
    await panel.locator('input[placeholder="e.g., Fresh Milk UHT"]').fill(material.name);

    const categorySelect = panel
      .locator('select')
      .filter({ has: page.locator('option:has-text("-- Select Category --")') })
      .first();
    await categorySelect.selectOption(await firstRealOption(categorySelect));

    const legacyUnitSelect = panel
      .locator('select')
      .filter({ has: page.locator('option[value="gr"]') })
      .first();
    await legacyUnitSelect.selectOption('gr');

    await panel.locator('input[placeholder="5.00"]').fill('0');

    const baseUnitSelect = panel.locator('#material-base-unit');
    await baseUnitSelect.selectOption(await optionValueByText(baseUnitSelect, material.baseUnit));

    await panel.getByRole('button', { name: 'Create Material' }).click();
    await dismissSuccess(page, 'Material Created');
  };

  const openMovementForm = async (page: Page): Promise<Locator> => {
    await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });
    await page.getByRole('button', { name: 'Record Movement' }).click();

    const modal = page.locator('[role="dialog"]').filter({ hasText: 'Simpan Movement' }).first();
    await expect(modal).toBeVisible({ timeout: 10000 });
    return modal;
  };

  const fillMovement = async (
    page: Page,
    modal: Locator,
    movement: {
      materialSku: string;
      type: 'IN' | 'PURCHASE_IN';
      quantity: string;
      unit: string;
      totalCost?: string;
      reason: string;
    },
  ): Promise<void> => {
    const materialSelect = modal
      .locator('select')
      .filter({ has: page.locator('option:has-text("-- Pilih Bahan --")') })
      .first();
    await materialSelect.selectOption(await optionValueByText(materialSelect, movement.materialSku));

    await modal.getByRole('button', { name: 'Masuk', exact: true }).click();

    const typeSelect = modal
      .locator('select')
      .filter({ has: page.locator(`option[value="${movement.type}"]`) })
      .first();
    await typeSelect.selectOption(movement.type);

    const quantityInput = modal.getByLabel('Jumlah');
    await quantityInput.fill(movement.quantity);

    const unitSelect = modal.getByLabel('Satuan', { exact: true });
    await unitSelect.selectOption(await optionValueByText(unitSelect, movement.unit));

    if (movement.totalCost !== undefined) {
      await modal.getByLabel(/Total nota/).fill(movement.totalCost);
    }

    await modal
      .locator('input[placeholder="mis. Pengiriman supplier, barang rusak"]')
      .fill(movement.reason);
  };

  /** Nilai WAC sebelum -> sesudah di panel pratinjau (retry sampai preview baru tiba). */
  const expectPreviewWac = async (modal: Locator, pattern: RegExp): Promise<void> => {
    const wacValue = modal
      .locator('dt')
      .filter({ hasText: /^WAC$/ })
      .locator('xpath=following-sibling::dd[1]');
    await expect(wacValue).toContainText(pattern, { timeout: 15000 });
  };

  // ==========================================================
  // A. ADMIN ROLE JOURNEY
  // ==========================================================
  test.describe('A. ADMIN ROLE JOURNEY', () => {
    test.beforeEach(async ({ page }) => {
      await loginAs(page, 'admin');
    });

    test.setTimeout(120_000);

    test('Admin membuat satuan baru dan konversi global berantai dengan pratinjau rantai', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const unitCode = `SAK${suffix}`;
      const unitName = `Sak ${suffix}`;

      await createUnitViaUi(page, { code: unitCode, name: unitName, dimension: 'mass' });

      // Satuan baru langsung muncul di tabel satuan global.
      await openUnitsPage(page);
      await page.locator('input[placeholder="Cari kode atau nama satuan..."]').fill(unitCode);
      await expect(
        page.getByRole('table', { name: 'Daftar satuan global' }).locator('tbody'),
      ).toContainText(unitCode);

      // Konversi global berantai: 1 SAK = 25 KG, pratinjau rantai tampil
      // sebelum disimpan.
      await openUnitsPage(page, 'global');
      await page.getByRole('button', { name: 'Tambah Konversi' }).click();

      const dialog = dialogByTitle(page, 'Tambah Konversi');
      await expect(dialog).toBeVisible({ timeout: 10000 });

      const selects = dialog.locator('select');
      const fromSelect = selects.nth(0);
      const toSelect = selects.nth(1);
      await fromSelect.selectOption(await optionValueByText(fromSelect, unitCode));
      await toSelect.selectOption(await optionValueByText(toSelect, 'KG'));
      await dialog.locator('input[placeholder="12"]').fill('25');

      await expect(dialog.getByText('Pratinjau Rantai')).toBeVisible();
      await expect(dialog).toContainText(`1 ${unitCode}`);
      await expect(dialog).toContainText('25');

      await dialog.getByRole('button', { name: 'Tambah Konversi' }).click();
      await dismissSuccess(page, 'Konversi Dibuat');

      // Konversi tersimpan di tab Konversi Global.
      await page.getByRole('tab', { name: 'Konversi Global' }).click();
      await expect(page.locator('#unit-panel-global')).toContainText(unitCode, {
        timeout: 10000,
      });
      await expect(page.locator('#unit-panel-global')).toContainText('25');
    });

    test('Mass ke volume ditolak untuk konversi global tetapi diizinkan per bahan', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const materialName = `MatMix ${suffix}`;
      const sku = `MIX${suffix}`;

      // Bahan unik dengan satuan dasar G.
      await createMaterialViaUi(page, { sku, name: materialName, baseUnit: 'G' });

      // 1) Global: 1 KG -> 1 L harus ditolak backend dengan 422. UI tidak
      // menampilkan pesan error umum (hanya errors per field), jadi penolakan
      // diverifikasi lewat response API + dialog yang tetap terbuka.
      await openUnitsPage(page, 'global');
      await page.getByRole('button', { name: 'Tambah Konversi' }).click();
      const globalDialog = dialogByTitle(page, 'Tambah Konversi');
      await expect(globalDialog).toBeVisible({ timeout: 10000 });

      const globalSelects = globalDialog.locator('select');
      const globalFrom = globalSelects.nth(0);
      const globalTo = globalSelects.nth(1);
      await globalFrom.selectOption(await optionValueByCode(globalFrom, 'KG'));
      await globalTo.selectOption(await optionValueByCode(globalTo, 'L'));
      await globalDialog.locator('input[placeholder="12"]').fill('1');

      const [rejected] = await Promise.all([
        page.waitForResponse(
          (response) =>
            response.url().includes('/inventory/unit-conversions') &&
            response.request().method() === 'POST',
        ),
        globalDialog.getByRole('button', { name: 'Tambah Konversi' }).click(),
      ]);
      expect(rejected.status()).toBe(422);
      // Pesan bisa "dimensions are incompatible" atau "requires an
      // ingredient-specific rule" (packaging), keduanya penolakan yang benar.
      expect(await rejected.text()).toMatch(/incompatible|ingredient-specific rule/i);

      // Dialog tetap terbuka (tidak ada sukses) dan konversi tidak tersimpan.
      await expect(globalDialog).toBeVisible();
      await expect(
        page.locator('[role="dialog"]').filter({ hasText: 'Konversi Dibuat' }),
      ).toHaveCount(0);
      await globalDialog.getByRole('button', { name: 'Batal' }).click();

      // 2) Per bahan: aturan khusus bahan diizinkan (1 ML = 1.2 G).
      await openUnitsPage(page, 'ingredient');
      const materialSelect = page.locator('#conversion-material');
      await materialSelect.selectOption(await optionValueByText(materialSelect, sku));

      await page.getByRole('button', { name: 'Tambah Konversi' }).click();
      const dialog = dialogByTitle(page, 'Tambah Konversi');
      await expect(dialog).toBeVisible({ timeout: 10000 });

      const selects = dialog.locator('select');
      const fromSelect = selects.nth(0);
      const toSelect = selects.nth(1);
      await fromSelect.selectOption(await optionValueByCode(fromSelect, 'ML'));
      await toSelect.selectOption(await optionValueByCode(toSelect, 'G'));
      await dialog.locator('input[placeholder="12"]').fill('1.2');
      await dialog.getByRole('button', { name: 'Tambah Konversi' }).click();

      await dismissSuccess(page, 'Konversi Dibuat');
      await expect(page.locator('#unit-panel-ingredient')).toContainText('1,2', {
        timeout: 10000,
      });
    });
  });

  // ==========================================================
  // C. INVENTORY → MANAGER JOURNEY (purchase, approval, reversal)
  // ==========================================================
  test.describe('C. INVENTORY TO MANAGER JOURNEY', () => {
    test.setTimeout(180_000);

    test('Pembelian berbiaya, anomali >30% menunggu approval, manager setujui, lalu reversal', async ({
      page,
    }) => {
      const suffix = uniqueSuffix();
      const sku = `MOV${suffix}`;
      const materialName = `MatMove ${suffix}`;

      // Setup data (admin): bahan unik dengan satuan dasar G.
      await loginAs(page, 'admin');
      await createMaterialViaUi(page, { sku, name: materialName, baseUnit: 'G' });

      // ==========================================
      // 1) ADMIN: pembelian pertama menetapkan WAC
      // ==========================================
      // WAC hanya terlihat admin/manager (DL-01), jadi baseline dicatat admin.
      let modal = await openMovementForm(page);

      await fillMovement(page, modal, {
        materialSku: sku,
        type: 'PURCHASE_IN',
        quantity: '1000',
        unit: 'G',
        totalCost: '10000',
        reason: 'Pembelian awal E2E',
      });

      // Preview WAC: Rp 0 -> Rp 10 per satuan dasar (10000 / 1000 G).
      await expect(modal).toContainText('Biaya efektif / satuan dasar');
      await expectPreviewWac(modal, /Rp 0\s*→\s*Rp 10/);

      await modal.getByRole('button', { name: 'Simpan Movement' }).click();
      await dismissSuccess(page, 'Movement Tercatat');

      // ==========================================
      // 2) INVENTORY: pembelian kedua 100% lebih mahal -> 202
      // ==========================================
      await loginAs(page, 'inventory');
      modal = await openMovementForm(page);
      await fillMovement(page, modal, {
        materialSku: sku,
        type: 'PURCHASE_IN',
        quantity: '1000',
        unit: 'G',
        totalCost: '20000',
        reason: 'Pembelian anomal E2E',
      });

      // WAC acuan Rp 10, harga baru Rp 20 per G -> selisih 100%:
      // inventory tidak melihat angka WAC tetapi melihat peringatan anomali.
      await expect(modal).toContainText('Selisih harga di luar ambang batas');
      await expect(modal).toContainText('Kirim untuk Persetujuan Manager');

      await modal.getByRole('button', { name: 'Simpan Movement' }).click();

      // 202: stok belum berubah, pengajuan menunggu approval.
      await expect(
        page.getByRole('status').filter({ hasText: 'Menunggu persetujuan admin/manager' }),
      ).toBeVisible({ timeout: 15000 });

      // ==========================================
      // 3) MANAGER: setujui pengajuan biaya
      // ==========================================
      await loginAs(page, 'manager');
      await page.goto('/inventory/cost-approvals', { waitUntil: 'networkidle' });
      await expect(page.locator('h1')).toContainText('Persetujuan Biaya');

      const requestRow = page
        .locator('table tbody tr, article')
        .filter({ hasText: materialName })
        .first();
      await expect(requestRow).toBeVisible({ timeout: 15000 });
      await requestRow.getByRole('button', { name: 'Tinjau' }).click();

      const review = dialogByTitle(page, 'Tinjau Pengajuan Biaya');
      await expect(review).toBeVisible({ timeout: 10000 });
      await review
        .locator('textarea[placeholder="Tulis alasan persetujuan atau penolakan..."]')
        .fill('Harga wajar, disetujui E2E.');
      await review.getByRole('button', { name: 'Setujui' }).click();

      await expect(
        page.getByRole('status').filter({ hasText: 'Pengajuan disetujui' }),
      ).toBeVisible({ timeout: 15000 });

      // ==========================================
      // 4) MANAGER: reversal movement pembelian yang disetujui
      // ==========================================
      await page.goto('/inventory/stock-movements', { waitUntil: 'networkidle' });

      const movementRow = page
        .locator('table tbody tr')
        .filter({ hasText: materialName })
        .first();
      await expect(movementRow).toBeVisible({ timeout: 15000 });

      await movementRow.locator('button[title="Buat Koreksi / Reversal"]').click();

      const reversal = dialogByTitle(page, 'Buat Koreksi / Reversal');
      await expect(reversal).toBeVisible({ timeout: 10000 });
      await reversal
        .locator('textarea[placeholder="Jelaskan kenapa movement ini perlu dikoreksi (minimal 3 karakter)"]')
        .fill('Koreksi salah input E2E');
      await reversal.getByRole('button', { name: /Konfirmasi|Reversal/i }).last().click();

      await expect(
        page.getByRole('status').filter({ hasText: 'Reversal tercatat' }),
      ).toBeVisible({ timeout: 15000 });

      // Relasi reversal tampil dua arah: baris asli menandai "Telah Dikoreksi",
      // baris REVERSAL baru menautkan balik ke movement asal ("Membalik #...").
      const materialRows = page.locator('table tbody tr').filter({ hasText: materialName });
      await expect(materialRows.filter({ hasText: 'Telah Dikoreksi' }).first()).toBeVisible({
        timeout: 15000,
      });
      await expect(materialRows.filter({ hasText: 'Membalik #' }).first()).toBeVisible({
        timeout: 15000,
      });
    });
  });

  // ==========================================================
  // D. INVENTORY ROLE - valuation and approvals are gated
  // ==========================================================
  test.describe('D. INVENTORY ROLE GATING', () => {
    test('Role inventory tidak melihat valuasi persediaan dan ditolak dari halaman approval', async ({
      page,
    }) => {
      await loginAs(page, 'inventory');

      // Valusasi persediaan hanya untuk admin/manager.
      await page.goto('/inventory/materials', { waitUntil: 'networkidle' });
      await expect(page.locator('h1')).toContainText('Material');
      await expect(page.getByText('Total Nilai Persediaan')).toHaveCount(0);

      // Halaman approval biaya diblokir router untuk inventory.
      await page.goto('/inventory/cost-approvals', { waitUntil: 'networkidle' });
      await expect(page).toHaveURL(/\/dashboard/);
    });
  });
});
