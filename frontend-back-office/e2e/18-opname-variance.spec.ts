import { expect, test } from '@playwright/test';
import { clearBackendCache, loginAs } from './helpers/session';

/**
 * Spec 18 - Stock Opname end-to-end + Variansi BOM anchoring.
 *
 * Inventory creates a selected session, starts it, counts one material to 0,
 * saves, submits. Admin approves/posts. The variance report then becomes
 * anchored to the posted opname and explicitly exposes current_recipe.
 */
test.describe.configure({ mode: 'serial', timeout: 180_000 });

test('inventory submits a stock opname and admin posts it into the anchored variance report', async ({
  page,
}) => {
  clearBackendCache();
  await loginAs(page, 'inventory');
  await page.goto('/inventory/opnames', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { name: 'Stock Opname' })).toBeVisible({ timeout: 15000 });

  await page.getByRole('button', { name: '+ Sesi Opname' }).click();
  const panel = page.getByLabel('Buat sesi stock opname');
  await expect(panel).toBeVisible();

  await page.getByLabel('Cakupan').selectOption('selected');
  const firstMaterial = panel.getByRole('checkbox').first();
  await expect(firstMaterial).toBeVisible({ timeout: 15000 });
  await firstMaterial.check();

  const createResponse = page.waitForResponse(
    (r) =>
      new URL(r.url()).pathname.endsWith('/backoffice/inventory/opnames') &&
      r.request().method() === 'POST',
  );
  await panel.getByRole('button', { name: 'Buat Sesi' }).click();
  expect((await createResponse).status()).toBe(201);
  await page.waitForURL(/\/inventory\/opnames\/\d+/, { timeout: 15000 });
  const opnameUrl = new URL(page.url()).pathname;

  const startResponse = page.waitForResponse(
    (r) =>
      /\/backoffice\/inventory\/opnames\/\d+\/start$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'POST',
  );
  await page.getByRole('button', { name: 'Mulai Hitung' }).click();
  expect((await startResponse).status()).toBe(200);
  await expect(page.getByTestId('blind-count-banner')).toBeVisible();

  const countInput = page.locator('input[aria-label^="Hasil hitung"]').first();
  await expect(countInput).toBeVisible({ timeout: 15000 });
  await countInput.fill('0');
  await page.locator('select[aria-label^="Alasan"]').first().selectOption('shrinkage');

  const saveResponse = page.waitForResponse(
    (r) =>
      /\/backoffice\/inventory\/opnames\/\d+\/items$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'PUT',
  );
  await page.getByRole('button', { name: 'Simpan Draft' }).click();
  expect((await saveResponse).status()).toBe(200);

  const submitResponse = page.waitForResponse(
    (r) =>
      /\/backoffice\/inventory\/opnames\/\d+\/submit$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'POST',
  );
  await page.getByRole('button', { name: 'Submit' }).click();
  expect((await submitResponse).status()).toBe(200);
  await expect(page.getByText('submitted', { exact: true }).first()).toBeVisible();

  clearBackendCache();
  await loginAs(page, 'admin');
  await page.goto(opnameUrl, { waitUntil: 'networkidle' });

  const approveResponse = page.waitForResponse(
    (r) =>
      /\/backoffice\/inventory\/opnames\/\d+\/approve$/.test(new URL(r.url()).pathname) &&
      r.request().method() === 'POST',
  );
  await page.getByRole('button', { name: 'Approve & Post' }).click();
  expect((await approveResponse).status()).toBe(200);
  await expect(page.getByText('posted', { exact: true }).first()).toBeVisible({ timeout: 15000 });

  await page.goto('/reports/inventory?tab=variance', { waitUntil: 'networkidle' });
  await expect(page.getByRole('tab', { name: 'Variansi BOM' })).toHaveAttribute(
    'aria-selected',
    'true',
  );
  await expect(page.getByText(/bom_source = current_recipe/i)).toBeVisible({ timeout: 15000 });
  await expect(page.getByText(/anchored/i).first()).toBeVisible({ timeout: 15000 });
});
