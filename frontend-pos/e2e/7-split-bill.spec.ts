// e2e/7-split-bill.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';

/**
 * Split Bill Open Bill (PRD-SR-OBL-002).
 *
 * Golden journey:
 * - split printed source as cashier requires reason + supervisor PIN;
 * - group badge, moveTable guard, nested flat split, merge back;
 * - settle root first keeps table occupied, settle last child frees it;
 * - idempotency replay returns the same child without creating duplicates.
 *
 * Prasyarat: backend berjalan dengan DatabaseSeeder local/testing.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
const AREA_NAME = 'E2E Split Bill';
const TABLE_1 = 'SB01';
const TABLE_2 = 'SB02';
const TABLE_3 = 'SB03';
const TABLE_4 = 'SB04';
const TABLE_5 = 'SB05';
const CASHIER_USERNAME = 'e2e_split_bill';

const clearBackendCache = (): void => {
  execSync(`docker exec ${backendContainer} php artisan cache:clear`, { stdio: 'ignore' });
};

const tinker = (script: string): string => {
  const output = execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  );
  return output.trim();
};

const ensureSplitFixtures = (): void => {
  const output = tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $manager = \\App\\Models\\User::where('username', 'manager')->firstOrFail();
    $admin->update(['pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'), 'is_active' => true]);
    $manager->update(['pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'), 'is_active' => true]);
    \\App\\Models\\UserOutlet::query()->firstOrCreate(
      ['user_id' => $manager->id, 'outlet_id' => $outlet->id],
      ['is_primary' => false],
    );

    $user = \\App\\Models\\User::firstOrCreate(
      ['username' => '${CASHIER_USERNAME}'],
      [
        'name' => 'E2E Split Bill',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'cashier',
        'is_active' => true,
      ],
    );
    $user->update([
      'name' => 'E2E Split Bill',
      'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
      'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
      'role' => 'cashier',
      'is_active' => true,
    ]);
    \\App\\Models\\UserOutlet::query()->updateOrCreate(
      ['user_id' => $user->id, 'outlet_id' => $outlet->id],
      ['is_primary' => true],
    );

    $area = \\App\\Models\\DiningArea::firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => '${AREA_NAME}'],
      ['sort_order' => 99, 'is_active' => true, 'version' => 0],
    );
    $area->update(['is_active' => true]);

    $tables = [];
    foreach ([
      '${TABLE_1}' => 'Meja Split 1',
      '${TABLE_2}' => 'Meja Split 2',
      '${TABLE_3}' => 'Meja Split 3',
      '${TABLE_4}' => 'Meja Split 4',
      '${TABLE_5}' => 'Meja Split 5',
    ] as $code => $name) {
      $table = \\App\\Models\\DiningTable::firstOrCreate(
        ['outlet_id' => $outlet->id, 'code' => $code],
        [
          'dining_area_id' => $area->id,
          'name' => $name,
          'capacity' => 4,
          'sort_order' => 0,
          'is_active' => true,
          'version' => 0,
        ],
      );
      $table->update(['dining_area_id' => $area->id, 'name' => $name, 'is_active' => true]);
      $tables[] = $table->id;
    }

    $service = app(\\App\\Services\\Dining\\OpenBillService::class);
    foreach (\\App\\Models\\OpenBill::query()->whereIn('dining_table_id', $tables)->where('status', 'open')->orderBy('id')->get() as $stale) {
      $fresh = $stale->fresh();
      if ($fresh && $fresh->status === 'open') {
        $service->forceCancel($fresh, $fresh->version, 'E2E split cleanup', (string) \\Illuminate\\Support\\Str::uuid(), $admin);
      }
    }
    foreach (\\App\\Models\\OpenBillGroup::query()->whereIn('dining_table_id', $tables)->whereNull('closed_at')->get() as $group) {
      if (! \\App\\Models\\OpenBill::query()->where('split_group_id', $group->id)->where('status', 'open')->exists()) {
        $group->update(['closed_at' => now(), 'version' => $group->version + 1]);
      }
    }

    \\App\\Models\\Shift::firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'E2E Split 24H'],
      ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true],
    );
    $master = \\App\\Models\\Shift::where('outlet_id', $outlet->id)->where('name', 'E2E Split 24H')->firstOrFail();
    \\App\\Models\\CashierShift::where('user_id', $user->id)->where('status', 'open')
      ->update(['status' => 'closed', 'ended_at' => now()]);
    \\App\\Models\\CashierShift::create([
      'outlet_id' => $outlet->id,
      'user_id' => $user->id,
      'shift_id' => $master->id,
      'opening_balance' => '500000.00',
      'status' => 'open',
      'started_at' => now(),
    ]);
    echo 'ok';
  `);

  if (output !== 'ok') {
    throw new Error(`ensureSplitFixtures failed: ${output}`);
  }
};

const cleanupSplitFixtures = (): void => {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $tableIds = \\App\\Models\\DiningTable::query()
      ->where('outlet_id', $outlet->id)
      ->whereIn('code', ['${TABLE_1}', '${TABLE_2}', '${TABLE_3}', '${TABLE_4}', '${TABLE_5}'])
      ->pluck('id');
    $service = app(\\App\\Services\\Dining\\OpenBillService::class);
    foreach (\\App\\Models\\OpenBill::query()->whereIn('dining_table_id', $tableIds)->where('status', 'open')->orderBy('id')->get() as $bill) {
      $fresh = $bill->fresh();
      if ($fresh && $fresh->status === 'open') {
        $service->forceCancel($fresh, $fresh->version, 'E2E split cleanup', (string) \\Illuminate\\Support\\Str::uuid(), $admin);
      }
    }
    $userId = \\App\\Models\\User::where('username', '${CASHIER_USERNAME}')->value('id');
    \\App\\Models\\CashierShift::where('user_id', $userId)->where('status', 'open')
      ->update(['status' => 'closed', 'ended_at' => now()]);
    echo 'ok';
  `);
};

async function loginAs(page: Page, username: string): Promise<void> {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });
  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');
  await page.waitForURL(/\/home/, { timeout: 20000 });
  await page.waitForLoadState('networkidle');
}

const tableLocator = (page: Page, code: string) => page.locator(`[data-table-code="${code}"]`);

async function openTable(page: Page, code: string): Promise<void> {
  const table = tableLocator(page, code);
  await expect(table).toHaveAttribute('data-table-status', 'available', { timeout: 15000 });
  await table.click();
  await expect(page.locator('aside h2')).toContainText('Open Bill ·', { timeout: 15000 });
}

async function addEsTehAndFire(page: Page, count: number): Promise<void> {
  const draftSection = page.locator('section').filter({
    has: page.locator('h3', { hasText: 'Draf (belum dikirim)' }),
  });
  const draftRows = draftSection.locator('ul li');
  await page.click('button:has-text("+ Tambah Item")');
  const product = page.locator('button', { hasText: 'Es Teh Manis' }).first();
  await expect(product).toBeVisible({ timeout: 15000 });

  for (let index = 0; index < count; index += 1) {
    await product.click();
    await expect(draftRows).toHaveCount(index + 1, { timeout: 10000 });
  }

  await page.click('[data-testid="fire-submit"]');
  const kotModal = page.locator('[data-testid="kot-modal"]');
  await expect(kotModal).toBeVisible({ timeout: 15000 });
  await kotModal.getByRole('button', { name: 'Tutup' }).click();
  await expect(kotModal).toHaveCount(0);
}

async function addEsTehQuantityAndFire(page: Page, quantity: number): Promise<void> {
  const draftSection = page.locator('section').filter({
    has: page.locator('h3', { hasText: 'Draf (belum dikirim)' }),
  });
  const draftRows = draftSection.locator('ul li');
  await page.click('button:has-text("+ Tambah Item")');
  const product = page.locator('button', { hasText: 'Es Teh Manis' }).first();
  await expect(product).toBeVisible({ timeout: 15000 });
  await product.click();
  await expect(draftRows).toHaveCount(1, { timeout: 10000 });

  const quantityLabel = draftRows.first().locator('span.tabular-nums').first();
  for (let current = 1; current < quantity; current += 1) {
    await draftRows.first().locator('button', { hasText: '+' }).click();
    await expect(quantityLabel).toHaveText(String(current + 1), { timeout: 10000 });
  }

  await page.click('[data-testid="fire-submit"]');
  const kotModal = page.locator('[data-testid="kot-modal"]');
  await expect(kotModal).toBeVisible({ timeout: 15000 });
  await kotModal.getByRole('button', { name: 'Tutup' }).click();
  await expect(kotModal).toHaveCount(0);
}

async function selectMoveGroupTarget(page: Page, tableName: string): Promise<void> {
  const moveSection = page.locator('aside section > div').filter({
    has: page.locator('h3', { hasText: /^Pindah (Meja|Grup)$/ }),
  });
  await moveSection.locator('select').selectOption({ label: tableName });
}

async function currentBillNumber(page: Page): Promise<string> {
  const text = await page.locator('aside h2').first().innerText();
  return text.replace(/^Open Bill\s*·\s*/, '').trim();
}

async function siblingNumbers(page: Page): Promise<string[]> {
  const tabs = page.locator('[data-testid="sibling-bill-tab"]');
  const texts = await tabs.allInnerTexts();
  return texts
    .map((text) => text.trim().replace(/\s*·.*$/, '').trim())
    .filter((text) => text.length > 0);
}

async function clickSibling(page: Page, billNumber: string): Promise<void> {
  const tabs = page.locator('[data-testid="sibling-bill-tab"]');
  const count = await tabs.count();

  for (let index = 0; index < count; index += 1) {
    const text = (await tabs.nth(index).innerText()).trim();
    if (text.startsWith(billNumber)) {
      await tabs.nth(index).click();
      await expect(page.locator('aside h2')).toContainText(billNumber, { timeout: 15000 });
      return;
    }
  }

  throw new Error(`Sibling tab ${billNumber} not found`);
}

async function enterSplitMode(page: Page): Promise<void> {
  const toggle = page.locator('[data-testid="split-mode-toggle"]');
  if ((await toggle.innerText()).includes('Pilih Item')) {
    await toggle.click();
  }
  await expect(page.locator('[data-testid="split-item-checkbox"]').first()).toBeVisible({ timeout: 10000 });
}

async function settleActiveBill(page: Page): Promise<void> {
  await page.click('[data-testid="settle-submit"]');
  await expect(page.locator('#checkout-title')).toBeVisible({ timeout: 15000 });
  await expect(page.locator('[data-testid="cash-received"]')).toBeVisible({ timeout: 15000 });
  await page.click('[data-testid="submit-payment"]');

  const receipt = page.locator('.order-receipt-print');
  await expect(receipt).toBeVisible({ timeout: 20000 });
  await page.getByRole('button', { name: 'New Order' }).click();
  await expect(receipt).toHaveCount(0, { timeout: 15000 });
}

test.describe('Golden journey: Split Bill', () => {
  test.setTimeout(180_000);

  test.beforeAll(() => {
    ensureSplitFixtures();
  });

  test.afterAll(() => {
    cleanupSplitFixtures();
  });

  test.beforeEach(async ({ page }) => {
    clearBackendCache();
    await page.addInitScript(() => {
      window.print = () => undefined;
    });
  });

  test('split printed + PIN, nested, merge back, settle root lalu child, move guard', async ({ page }) => {
    await loginAs(page, CASHIER_USERNAME);
    await page.goto('/tables');
    await page.selectOption('select', { label: 'Dine In' });
    await openTable(page, TABLE_1);

    await addEsTehAndFire(page, 3);
    const sourceBillNumber = await currentBillNumber(page);

    // Print proforma so the source bill becomes printed.
    await page.click('[data-testid="print-proforma"]');
    const proformaModal = page.locator('[data-testid="proforma-modal"]');
    await expect(proformaModal).toBeVisible({ timeout: 15000 });
    await proformaModal.getByRole('button', { name: 'Cetak Bill' }).click();
    await proformaModal.getByRole('button', { name: 'Tutup' }).click();
    await expect(proformaModal).toHaveCount(0);

    // Split 2 of 3 fired items: printed source requires reason + supervisor PIN.
    await enterSplitMode(page);
    const checkboxes = page.locator('[data-testid="split-item-checkbox"]');
    await expect(checkboxes).toHaveCount(3);
    await checkboxes.nth(0).check();
    await checkboxes.nth(1).check();
    await expect(page.locator('[data-testid="split-bill-trigger"]')).toBeEnabled();
    await page.click('[data-testid="split-bill-trigger"]');

    const splitDialog = page.locator('[data-testid="split-dialog"]');
    await expect(splitDialog).toBeVisible();
    const splitConfirm = page.locator('[data-testid="split-confirm"]');
    await expect(splitConfirm).toBeDisabled();
    await page.fill('[data-testid="split-reason"]', 'Pisah pembayaran tamu');
    await expect(splitConfirm).toBeEnabled();

    // Without supervisor approval the backend rejects the printed split.
    await splitConfirm.click();
    await expect(page.locator('[data-testid="split-dialog-error"]')).toBeVisible({ timeout: 15000 });
    await expect(splitDialog).toBeVisible();

    await page.fill('[data-testid="split-approval-username"]', 'manager');
    await page.fill('[data-testid="split-approval-pin"]', '123456');
    await splitConfirm.click();
    await expect(splitDialog).toHaveCount(0, { timeout: 15000 });
    await expect(page.locator('[data-testid="split-group-badge"]')).toHaveText('Grup 2 tagihan');

    const afterFirstSplit = await siblingNumbers(page);
    expect(afterFirstSplit).toContain(sourceBillNumber);
    const childBillNumber = afterFirstSplit.find((number) => number !== sourceBillNumber);
    expect(childBillNumber).toBeTruthy();
    if (!childBillNumber) throw new Error('Child bill number missing');

    // moveTable is disabled while the group has more than one open bill.
    await expect(page.locator('[data-testid="move-submit"]')).toBeDisabled();
    await expect(page.locator('[data-testid="move-disabled-reason"]')).toBeVisible();

    // Nested flat split: move 1 of child's 2 items into a grandchild.
    await clickSibling(page, childBillNumber);
    await enterSplitMode(page);
    await page.locator('[data-testid="split-item-checkbox"]').first().check();
    await page.click('[data-testid="split-bill-trigger"]');
    await expect(splitDialog).toBeVisible();
    await expect(page.locator('[data-testid="split-approval-username"]')).toHaveCount(0);
    await page.fill('[data-testid="split-reason"]', 'Pisah bertingkat');
    await splitConfirm.click();
    await expect(splitDialog).toHaveCount(0, { timeout: 15000 });
    await expect(page.locator('[data-testid="split-group-badge"]')).toHaveText('Grup 3 tagihan');

    const afterNestedSplit = await siblingNumbers(page);
    const grandchildBillNumber = afterNestedSplit.find(
      (number) => number !== sourceBillNumber && number !== childBillNumber,
    );
    expect(grandchildBillNumber).toBeTruthy();
    if (!grandchildBillNumber) throw new Error('Grandchild bill number missing');

    // Close panel: grid badge shows 3 active bills and printed state.
    await page.locator('aside').getByRole('button', { name: 'Tutup', exact: true }).click();
    await expect(page.locator('aside')).toHaveCount(0);
    const table1 = tableLocator(page, TABLE_1);
    await expect(table1).toHaveAttribute('data-table-status', 'bill_printed', { timeout: 15000 });
    await expect(table1.locator('[data-testid="table-split-badge"]')).toHaveText('Split · 3 tagihan');
    await expect(table1.locator('[data-testid="table-printed-badge"]')).toBeVisible();

    // Multi-bill picker lists all three bills and marks the printed root.
    await table1.click();
    const picker = page.locator('[data-testid="table-bill-picker"]');
    await expect(picker).toBeVisible();
    await expect(page.locator('[data-testid="bill-picker-option"]')).toHaveCount(3);
    const rootOption = page.locator('[data-testid="bill-picker-option"]').filter({ hasText: sourceBillNumber });
    await expect(rootOption).toContainText('Tercetak · Perlu Cetak Ulang');
    await page.locator('[data-testid="bill-picker-option"]').filter({ hasText: childBillNumber }).click();
    await expect(picker).toHaveCount(0);
    await expect(page.locator('aside h2')).toContainText(childBillNumber);

    // Merge grandchild back into child; group returns to 2 open bills.
    const mergeSection = page.locator('aside section > div').filter({
      has: page.locator('h3', { hasText: 'Gabung Tagihan' }),
    });
    await mergeSection.locator('select').selectOption({ label: grandchildBillNumber });
    await page.click('[data-testid="merge-submit"]');
    await expect(page.locator('[data-testid="split-group-badge"]')).toHaveText('Grup 2 tagihan', { timeout: 15000 });
    await expect(page.locator('[data-testid="move-submit"]')).toBeDisabled();
    await expect(page.locator('[data-testid="move-disabled-reason"]')).toBeVisible();

    // Settle root first: group stays active, table remains occupied.
    await clickSibling(page, sourceBillNumber);
    await settleActiveBill(page);
    await expect(table1).toHaveAttribute('data-table-status', 'occupied', { timeout: 15000 });
    await expect(table1.locator('[data-testid="table-split-badge"]')).toHaveCount(0);

    // The remaining child opens directly and can now be moved (single open bill).
    await table1.click();
    await expect(page.locator('aside h2')).toContainText(childBillNumber, { timeout: 15000 });
    await expect(page.locator('[data-testid="move-submit"]')).toBeEnabled();
    await expect(page.locator('[data-testid="move-disabled-reason"]')).toHaveCount(0);

    // Settle the last child: group closes and table becomes available again.
    await settleActiveBill(page);
    await expect(table1).toHaveAttribute('data-table-status', 'available', { timeout: 15000 });
    await expect(table1).toContainText('Kosong');
  });

  test('idempotency replay returns the same child and rejects changed payload', async ({ page }) => {
    await loginAs(page, CASHIER_USERNAME);
    await page.goto('/tables');
    await page.selectOption('select', { label: 'Dine In' });
    await openTable(page, TABLE_2);
    await addEsTehAndFire(page, 2);

    const apiBaseUrl = process.env.PLAYWRIGHT_API_URL ?? await page.evaluate(async () => {
      const response = await fetch('/src/shared/api/axios.ts');
      const source = await response.text();
      const match = source.match(/"VITE_API_BASE_URL":\s*"([^"]+)"/);
      if (!match?.[1]) throw new Error('VITE_API_BASE_URL not found');
      return match[1];
    });
    const csrfBaseUrl = apiBaseUrl.replace(/\/api\/v1\/?$/, '');
    const idempotencyKey = randomUUID();

    const result = await page.evaluate(async ({ apiBase, csrfBase, tableCode, key }) => {
      await fetch(`${csrfBase}/sanctum/csrf-cookie`, { credentials: 'include' });
      const xsrfCookie = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));
      const xsrfToken = xsrfCookie ? decodeURIComponent(xsrfCookie.split('=').slice(1).join('=')) : '';

      const commonHeaders = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      };
      const jsonHeaders = {
        ...commonHeaders,
        'Content-Type': 'application/json',
        'X-XSRF-TOKEN': xsrfToken,
      };

      const billsResponse = await fetch(`${apiBase}/pos/open-bills`, {
        credentials: 'include',
        headers: commonHeaders,
      });
      const billsText = await billsResponse.text();
      if (!billsResponse.ok) {
        throw new Error(`GET open-bills ${billsResponse.status}: ${billsText}`);
      }
      const billsPayload = JSON.parse(billsText) as { data?: Array<Record<string, unknown>> };
      if (!Array.isArray(billsPayload.data)) {
        throw new Error(`GET open-bills unexpected payload: ${billsText}`);
      }
      const bill = billsPayload.data.find(
        (row) => (row.dining_table as { code?: string } | null)?.code === tableCode && row.status === 'open',
      );
      if (!bill) throw new Error(`Open bill for ${tableCode} not found`);

      const items = ((await (await fetch(`${apiBase}/pos/open-bills/${String(bill.id)}`, {
        credentials: 'include',
        headers: commonHeaders,
      })).json()) as { data?: { items?: Array<{ id: number; status: string }> } }).data?.items?.filter(
        (item) => item.status === 'fired',
      ) ?? [];
      if (items.length < 2) throw new Error('Expected two fired items');

      const payload = {
        expected_version: Number(bill.version),
        item_ids: [items[0].id],
      };
      const split = async (body: Record<string, unknown>) => {
        const response = await fetch(`${apiBase}/pos/open-bills/${String(bill.id)}/split`, {
          method: 'POST',
          credentials: 'include',
          headers: { ...jsonHeaders, 'Idempotency-Key': key },
          body: JSON.stringify(body),
        });
        return {
          status: response.status,
          body: await response.json() as Record<string, unknown>,
        };
      };

      const first = await split(payload);
      const replay = await split(payload);
      const conflict = await split({
        ...payload,
        item_ids: [items[1].id],
        reason: 'payload changed',
      });

      const afterResponse = await fetch(`${apiBase}/pos/open-bills`, {
        credentials: 'include',
        headers: commonHeaders,
      });
      const afterPayload = await afterResponse.json() as { data?: Array<Record<string, unknown>> };
      const groupBills = (afterPayload.data ?? []).filter(
        (row) => Number(row.split_group_id) === Number(bill.split_group_id),
      );

      return {
        sourceId: Number(bill.id),
        splitGroupId: Number(bill.split_group_id),
        first,
        replay,
        conflict,
        groupBills,
      };
    }, {
      apiBase: apiBaseUrl,
      csrfBase: csrfBaseUrl,
      tableCode: TABLE_2,
      key: idempotencyKey,
    });

    expect(result.first.status).toBe(201);
    expect(result.replay.status).toBe(201);
    const firstData = result.first.body.data as {
      source_bill: { id: number; version: number };
      child_bill: { id: number };
    };
    const replayData = result.replay.body.data as {
      source_bill: { id: number; version: number };
      child_bill: { id: number };
    };
    expect(replayData.child_bill.id).toBe(firstData.child_bill.id);
    expect(replayData.source_bill.version).toBe(firstData.source_bill.version);
    expect(result.conflict.status).toBe(409);
    expect(result.conflict.body.code).toBe('idempotency_conflict');
    expect(result.groupBills).toHaveLength(2);
    expect(result.groupBills.map((row) => Number(row.id))).toContain(firstData.child_bill.id);

    // UI sees exactly 2 bills in the group after the replay, not 3.
    await page.locator('aside').getByRole('button', { name: 'Tutup', exact: true }).click();
    await page.reload({ waitUntil: 'networkidle' });
    const table2 = tableLocator(page, TABLE_2);
    await expect(table2).toHaveAttribute('data-table-status', 'occupied', { timeout: 15000 });
    await expect(table2.locator('[data-testid="table-split-badge"]')).toHaveText('Split · 2 tagihan');
  });
  test('partial-qty split with Qty Split stepper and move the whole group', async ({ page }) => {
    await loginAs(page, CASHIER_USERNAME);
    await page.goto('/tables');
    await page.selectOption('select', { label: 'Dine In' });
    await openTable(page, TABLE_3);

    await addEsTehQuantityAndFire(page, 3);
    await expect(page.locator('aside')).toContainText('3× Es Teh Manis');

    await enterSplitMode(page);
    const stepper = page.locator('[data-testid="split-qty-stepper"]');
    await expect(stepper).toBeVisible();
    await expect(page.locator('[data-testid="split-qty-value"]')).toHaveText('1');

    await page.locator('[data-testid="split-item-checkbox"]').first().check();
    await expect(page.locator('[data-testid="split-selected-total"]')).toContainText('Rp');
    await page.click('[data-testid="split-bill-trigger"]');
    const splitDialog = page.locator('[data-testid="split-dialog"]');
    await expect(splitDialog).toBeVisible();
    await expect(page.locator('[data-testid="split-selected-items"]')).toContainText('1× Es Teh Manis');
    await page.fill('[data-testid="split-reason"]', 'Pisah sebagian qty');
    await page.click('[data-testid="split-confirm"]');
    await expect(splitDialog).toHaveCount(0, { timeout: 15000 });

    await expect(page.locator('[data-testid="split-group-badge"]')).toHaveText('Grup 2 tagihan');
    await expect(page.locator('aside')).toContainText('2× Es Teh Manis');
    expect(await siblingNumbers(page)).toHaveLength(2);

    // Pindah Grup moves both open bills and frees the original table.
    await selectMoveGroupTarget(page, 'Meja Split 4');
    await page.click('[data-testid="move-group-submit"]');
    await expect(page.locator('aside')).toContainText('Meja Split 4', { timeout: 15000 });
    await expect(page.locator('[data-testid="move-group-submit"]')).toBeEnabled({ timeout: 15000 });
    await page.locator('aside').getByRole('button', { name: 'Tutup', exact: true }).click();
    await expect(page.locator('aside')).toHaveCount(0);

    await expect(tableLocator(page, TABLE_3)).toHaveAttribute('data-table-status', 'available', { timeout: 15000 });
    const targetTable = tableLocator(page, TABLE_4);
    await expect(targetTable).toHaveAttribute('data-table-status', 'occupied', { timeout: 15000 });
    await expect(targetTable.locator('[data-testid="table-split-badge"]')).toHaveText('Split · 2 tagihan');
  });

  test('equal split preview, read-only share view, group move and settle each share', async ({ page }) => {
    test.setTimeout(240_000);
    await loginAs(page, CASHIER_USERNAME);
    await page.goto('/tables');
    await page.selectOption('select', { label: 'Dine In' });
    await openTable(page, TABLE_5);

    await addEsTehAndFire(page, 1);
    await expect(page.locator('[data-testid="equal-split-open"]')).toBeEnabled();

    await page.click('[data-testid="equal-split-open"]');
    const equalDialog = page.locator('[data-testid="equal-split-dialog"]');
    await expect(equalDialog).toBeVisible();
    await expect(page.locator('[data-testid="equal-split-preview-share"]')).toHaveCount(2, { timeout: 15000 });
    await page.fill('[data-testid="equal-split-parts"]', '3');
    await expect(page.locator('[data-testid="equal-split-preview-share"]')).toHaveCount(3);
    await expect(page.locator('[data-testid="equal-split-confirm"]')).toBeEnabled();
    await page.fill('[data-testid="equal-split-reason"]', 'Bagi rata tamu');
    await page.click('[data-testid="equal-split-confirm"]');
    await expect(equalDialog).toHaveCount(0, { timeout: 15000 });

    await expect(page.locator('[data-testid="equal-split-share-badge"]')).toHaveText('Bagian 1/3');
    await expect(page.locator('[data-testid="equal-split-share-view"]')).toContainText('Bagian 1 dari 3');
    await expect(page.locator('[data-testid="split-group-badge"]')).toHaveText('Bagi Rata · 3 bagian');
    await expect(page.locator('[data-testid="split-mode-toggle"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="equal-split-open"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="void-item-trigger"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="merge-submit"]')).toHaveCount(0);
    await expect(page.locator('[data-testid="move-group-submit"]')).toBeVisible();
    expect(await siblingNumbers(page)).toHaveLength(3);

    const table = tableLocator(page, TABLE_5);
    for (let index = 0; index < 3; index += 1) {
      if (index > 0) {
        await expect(table).toHaveAttribute('data-table-status', 'occupied', { timeout: 15000 });
        await table.click();
        const picker = page.locator('[data-testid="table-bill-picker"]');
        if (await picker.isVisible()) {
          await picker.locator('[data-testid="bill-picker-option"]').first().click();
        }
        await expect(page.locator('aside h2')).toContainText('Open Bill ·', { timeout: 15000 });
        await expect(page.locator('[data-testid="equal-split-share-view"]')).toBeVisible();
      }

      await settleActiveBill(page);

      if (index < 2) {
        await expect(table).toHaveAttribute('data-table-status', 'occupied', { timeout: 15000 });
      }
    }

    await expect(table).toHaveAttribute('data-table-status', 'available', { timeout: 15000 });
    await expect(table).toContainText('Kosong');
  });
});
