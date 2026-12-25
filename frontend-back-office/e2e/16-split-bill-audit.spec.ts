import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 16 - Audit Split Bill Open Bill (PRD-SR-OBL-002).
 *
 * Seed deterministik lewat tinker: satu bill dine-in dicetak lalu di-split
 * oleh kasir dengan approval manager. Back Office harus menampilkan badge
 * grup/sibling pada Tagihan Aktif dan event BILL_SPLIT_OUT/BILL_SPLIT_IN
 * pada tab Audit.
 */

const RUN = uniqueSuffix();
const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
const TABLE_CODE = 'SA01';
const CASHIER_USERNAME = 'e2e_split_audit';

interface SplitAuditSeed {
  source_bill_id: number;
  child_bill_id: number;
  source_bill_number: string;
  child_bill_number: string;
  split_group_id: number;
  reason: string;
  actor_name: string;
  approver_name: string;
}

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

const seedSplitAudit = (): SplitAuditSeed => {
  const script = `
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $manager = \\App\\Models\\User::where('username', 'manager')->firstOrFail();
    $admin->update(['pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'), 'is_active' => true]);
    $manager->update(['pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'), 'is_active' => true]);
    \\App\\Models\\UserOutlet::query()->firstOrCreate(
      ['user_id' => $manager->id, 'outlet_id' => $outlet->id],
      ['is_primary' => false],
    );

    $cashier = \\App\\Models\\User::firstOrCreate(
      ['username' => '${CASHIER_USERNAME}'],
      [
        'name' => 'E2E Split Audit',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'cashier',
        'is_active' => true,
      ],
    );
    $cashier->update([
      'name' => 'E2E Split Audit',
      'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
      'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
      'role' => 'cashier',
      'is_active' => true,
    ]);
    \\App\\Models\\UserOutlet::query()->updateOrCreate(
      ['user_id' => $cashier->id, 'outlet_id' => $outlet->id],
      ['is_primary' => true],
    );

    $area = \\App\\Models\\DiningArea::firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'E2E Split Audit'],
      ['sort_order' => 99, 'is_active' => true, 'version' => 0],
    );
    $area->update(['is_active' => true]);
    $table = \\App\\Models\\DiningTable::firstOrCreate(
      ['outlet_id' => $outlet->id, 'code' => '${TABLE_CODE}'],
      [
        'dining_area_id' => $area->id,
        'name' => 'Meja Audit Split',
        'capacity' => 4,
        'sort_order' => 0,
        'is_active' => true,
        'version' => 0,
      ],
    );
    $table->update(['dining_area_id' => $area->id, 'name' => 'Meja Audit Split', 'is_active' => true]);

    $service = app(\\App\\Services\\Dining\\OpenBillService::class);
    foreach (\\App\\Models\\OpenBill::query()->where('dining_table_id', $table->id)->where('status', 'open')->orderBy('id')->get() as $stale) {
      $fresh = $stale->fresh();
      if ($fresh && $fresh->status === 'open') {
        $service->forceCancel($fresh, $fresh->version, 'E2E audit cleanup', (string) \\Illuminate\\Support\\Str::uuid(), $admin);
      }
    }
    foreach (\\App\\Models\\OpenBillGroup::query()->where('dining_table_id', $table->id)->whereNull('closed_at')->get() as $group) {
      if (! \\App\\Models\\OpenBill::query()->where('split_group_id', $group->id)->where('status', 'open')->exists()) {
        $group->update(['closed_at' => now(), 'version' => $group->version + 1]);
      }
    }

    \\App\\Models\\Shift::firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'E2E Split Audit 24H'],
      ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true],
    );
    $master = \\App\\Models\\Shift::where('outlet_id', $outlet->id)->where('name', 'E2E Split Audit 24H')->firstOrFail();
    \\App\\Models\\CashierShift::where('user_id', $cashier->id)->where('status', 'open')
      ->update(['status' => 'closed', 'ended_at' => now()]);
    $cashierShift = \\App\\Models\\CashierShift::create([
      'outlet_id' => $outlet->id,
      'user_id' => $cashier->id,
      'shift_id' => $master->id,
      'opening_balance' => '500000.00',
      'status' => 'open',
      'started_at' => now(),
    ]);

    $channel = \\App\\Models\\SalesChannel::where('code', 'dine_in')->firstOrFail();
    $variant = \\App\\Models\\ProductVariant::where('sku', 'VAR-DEMO-TEH-REG')->firstOrFail();
    $bill = $service->open(
      $cashierShift,
      ['channel_id' => $channel->id, 'dining_table_id' => $table->id, 'guest_label' => 'Audit Split ${RUN}'],
      $cashier,
    );
    $service->addItem(
      $cashierShift->fresh(),
      $bill->fresh(),
      ['expected_version' => $bill->fresh()->version, 'variant_id' => $variant->id, 'quantity' => 1, 'selected_option_ids' => []],
      $cashier,
    );
    $bill = $bill->fresh();
    $service->addItem(
      $cashierShift->fresh(),
      $bill->fresh(),
      ['expected_version' => $bill->fresh()->version, 'variant_id' => $variant->id, 'quantity' => 1, 'selected_option_ids' => []],
      $cashier,
    );
    $bill = $bill->fresh();
    $service->fire($cashierShift->fresh(), $bill->fresh(), $bill->fresh()->version, (string) \\Illuminate\\Support\\Str::uuid(), $cashier);
    $service->printProforma($cashierShift->fresh(), $bill->fresh(), $cashier);
    $bill = $bill->fresh();

    $firedIds = \\App\\Models\\OpenBillItem::query()
      ->where('open_bill_id', $bill->id)
      ->where('status', 'fired')
      ->orderBy('id')
      ->pluck('id')
      ->all();
    $reason = 'Audit split ${RUN}';
    $result = $service->split(
      $cashierShift->fresh(),
      $bill->fresh(),
      [
        'expected_version' => $bill->fresh()->version,
        'item_ids' => [(int) $firedIds[0]],
        'reason' => $reason,
        'approval_username' => 'manager',
        'approval_pin' => '123456',
      ],
      (string) \\Illuminate\\Support\\Str::uuid(),
      $cashier,
    );
    $source = $result['source_bill']->fresh();
    $child = $result['child_bill']->fresh();

    echo json_encode([
      'source_bill_id' => $source->id,
      'child_bill_id' => $child->id,
      'source_bill_number' => $source->bill_number,
      'child_bill_number' => $child->bill_number,
      'split_group_id' => $source->split_group_id,
      'reason' => $reason,
      'actor_name' => $cashier->fresh()->name,
      'approver_name' => $manager->fresh()->name,
    ]);
  `;

  const output = tinker(script);
  const jsonLine = output
    .split(/\r?\n/)
    .map((line) => line.trim())
    .reverse()
    .find((line) => line.startsWith('{') && line.endsWith('}'));
  if (!jsonLine) throw new Error(`Invalid seed output: ${output}`);
  return JSON.parse(jsonLine) as SplitAuditSeed;
};

const cleanupSplitAudit = (): void => {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $tableId = \\App\\Models\\DiningTable::query()
      ->where('outlet_id', $outlet->id)
      ->where('code', '${TABLE_CODE}')
      ->value('id');
    $service = app(\\App\\Services\\Dining\\OpenBillService::class);
    foreach (\\App\\Models\\OpenBill::query()->where('dining_table_id', $tableId)->where('status', 'open')->orderBy('id')->get() as $bill) {
      $fresh = $bill->fresh();
      if ($fresh && $fresh->status === 'open') {
        $service->forceCancel($fresh, $fresh->version, 'E2E audit cleanup', (string) \\Illuminate\\Support\\Str::uuid(), $admin);
      }
    }
    $userId = \\App\\Models\\User::where('username', '${CASHIER_USERNAME}')->value('id');
    \\App\\Models\\CashierShift::where('user_id', $userId)->where('status', 'open')
      ->update(['status' => 'closed', 'ended_at' => now()]);
    echo 'ok';
  `);
};

let seed: SplitAuditSeed;

test.describe.configure({ mode: 'serial', timeout: 180_000 });

test.beforeAll(() => {
  clearBackendCache();
  seed = seedSplitAudit();
});

test.beforeEach(() => {
  clearBackendCache();
});

test.afterEach(() => {
  clearBackendCache();
});

test.afterAll(() => {
  cleanupSplitAudit();
});

test.describe('Monitoring Split Bill - Back Office', () => {
  test('menampilkan badge grup/sibling dan filter audit BILL_SPLIT_OUT/BILL_SPLIT_IN', async ({ page }) => {
    await loginAs(page, 'admin');
    await page.goto('/dining', { waitUntil: 'networkidle' });
    await expect(page.locator('h1')).toContainText('Meja & Tagihan Terbuka');

    const splitRows = page
      .locator('tbody tr')
      .filter({ hasText: seed.source_bill_number })
      .filter({ hasText: seed.child_bill_number })
      .filter({ has: page.locator('[data-testid="bo-bill-split-badge"]') });
    await expect(splitRows).toHaveCount(2, { timeout: 15000 });
    await expect(splitRows.first().locator('[data-testid="bo-bill-split-badge"]')).toHaveText('Split · 2 tagihan');
    await expect(splitRows.first().locator('[data-testid="bo-bill-split-siblings"]')).toContainText(
      `Grup #${seed.split_group_id}`,
    );

    await page.locator('[data-tab="audit"]').click();
    const eventSelect = page.locator('[data-testid="audit-event-type"]');
    await expect(eventSelect).toBeVisible({ timeout: 15000 });
    const optionValues = (await eventSelect.locator('option').allTextContents()).map((text) => text.trim());
    expect(optionValues).toEqual(expect.arrayContaining(['BILL_SPLIT_OUT', 'BILL_SPLIT_IN']));

    await eventSelect.selectOption('BILL_SPLIT_IN');
    const splitInRow = page
      .locator('tbody tr')
      .filter({ hasText: seed.reason })
      .filter({ hasText: 'BILL_SPLIT_IN' });
    await expect(splitInRow).toBeVisible({ timeout: 15000 });
    await expect(splitInRow).toContainText(seed.child_bill_number);
    await expect(splitInRow).toContainText(seed.actor_name);
    await expect(splitInRow).toContainText(seed.approver_name);

    await eventSelect.selectOption('BILL_SPLIT_OUT');
    const splitOutRow = page
      .locator('tbody tr')
      .filter({ hasText: seed.reason })
      .filter({ hasText: 'BILL_SPLIT_OUT' });
    await expect(splitOutRow).toBeVisible({ timeout: 15000 });
    await expect(splitOutRow).toContainText(seed.source_bill_number);
    await expect(splitOutRow).toContainText(seed.approver_name);
  });
});
