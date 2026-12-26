// e2e/9-kds.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

/**
 * KDS kiosk (PRD-SR-KDS-001 v1.1) - multi-context E2E.
 *
 * Kitchen logs in straight to /kds without a cashier shift, readies and bumps
 * the ticket, then recalls it from history. Cashier stays on POS normally and
 * opens /kds read-only from a separate browser context.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
const baseURL =
  process.env.PLAYWRIGHT_BASE_URL ??
  (process.env.CI ? 'http://127.0.0.1:5173' : 'http://selarasa:5173');
const RUN = `${Date.now().toString(36).slice(-5)}${Math.floor(Math.random() * 1296)
  .toString(36)
  .padStart(2, '0')}`.toUpperCase();
const RUN_LOWER = RUN.toLowerCase();
const STATION_CODE = `e2e-kds-pos-${RUN_LOWER}`;
const STATION_NAME = `Dapur E2E POS ${RUN}`;
const PRODUCT_NAME = `Kopi E2E ${RUN}`;
const TICKET_NUMBER = `KDS-E2E-${RUN}`;

const clearBackendCache = (): void => {
  try {
    execSync(`docker exec ${backendContainer} php artisan cache:clear`, { stdio: 'ignore' });
  } catch {
    // Ignore cache clear errors.
  }
};

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

const setupFixtures = (): void => {
  const output = tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();

    $kitchen = \\App\\Models\\User::firstOrCreate(
      ['username' => 'kitchen'],
      [
        'name' => 'Kitchen SelaRasa',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'kitchen',
        'is_active' => true,
      ],
    );
    $kitchen->update([
      'name' => 'Kitchen SelaRasa',
      'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
      'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
      'role' => 'kitchen',
      'is_active' => true,
    ]);
    \\App\\Models\\UserOutlet::query()->updateOrCreate(
      ['user_id' => $kitchen->id, 'outlet_id' => $outlet->id],
      ['is_primary' => true],
    );

    $station = \\App\\Models\\KdsStation::query()->create([
      'outlet_id' => $outlet->id,
      'code' => '${STATION_CODE}',
      'name' => '${STATION_NAME}',
      'role' => 'kitchen',
      'linked_printer_id' => null,
      'warning_minutes' => 10,
      'overdue_minutes' => 15,
      'recall_window_minutes' => 120,
      'sound_enabled' => false,
      'is_default_for_role' => false,
      'is_active' => true,
      'version' => 1,
    ]);

    $ticket = \\App\\Models\\KdsTicket::query()->create([
      'outlet_id' => $outlet->id,
      'station_id' => $station->id,
      'idempotency_key' => 'e2e-kds-pos:${RUN_LOWER}:ticket',
      'source_group_key' => 'e2e-kds-pos:${RUN_LOWER}:group',
      'source_type' => 'direct_order',
      'open_bill_id' => null,
      'order_id' => null,
      'round_no' => null,
      'ticket_number' => '${TICKET_NUMBER}',
      'table_label' => 'Meja E2E ${RUN}',
      'guest_label' => 'Tamu E2E',
      'channel_name' => 'Dine In',
      'status' => 'new',
      'version' => 1,
    ]);

    $ticketItem = \\App\\Models\\KdsTicketItem::query()->create([
      'kds_ticket_id' => $ticket->id,
      'open_bill_item_id' => null,
      'order_item_id' => null,
      'product_name_snapshot' => '${PRODUCT_NAME}',
      'variant_snapshot' => 'Hot',
      'modifiers_snapshot' => [],
      'quantity' => 1,
      'voided_qty' => 0,
      'acked_void_qty' => 0,
      'notes' => 'Tanpa gula',
      'status' => 'new',
    ]);

    echo 'ok';
  `);

  if (!output.includes('ok')) {
    throw new Error(`setupFixtures failed: ${output}`);
  }
};

const cleanupFixtures = (): void => {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->first();
    if ($outlet) {
      \\Illuminate\\Support\\Facades\\DB::transaction(function () use ($outlet) {
        \\Illuminate\\Support\\Facades\\DB::statement('SET LOCAL session_replication_role = replica');
        $ticketIds = \\Illuminate\\Support\\Facades\\DB::table('kds_tickets')
          ->where('outlet_id', $outlet->id)
          ->where('ticket_number', 'like', 'KDS-E2E-${RUN}%')
          ->pluck('id');
        if ($ticketIds->isNotEmpty()) {
          $itemIds = \\Illuminate\\Support\\Facades\\DB::table('kds_ticket_items')
            ->whereIn('kds_ticket_id', $ticketIds)
            ->pluck('id');
          if ($itemIds->isNotEmpty()) {
            \\Illuminate\\Support\\Facades\\DB::table('kds_ticket_item_voids')
              ->whereIn('kds_ticket_item_id', $itemIds)
              ->delete();
          }
          \\Illuminate\\Support\\Facades\\DB::table('kds_ticket_events')
            ->whereIn('kds_ticket_id', $ticketIds)
            ->delete();
          \\Illuminate\\Support\\Facades\\DB::table('kds_ticket_items')
            ->whereIn('kds_ticket_id', $ticketIds)
            ->delete();
          \\Illuminate\\Support\\Facades\\DB::table('kds_tickets')
            ->whereIn('id', $ticketIds)
            ->delete();
        }
        $stationIds = \\Illuminate\\Support\\Facades\\DB::table('kds_stations')
          ->where('outlet_id', $outlet->id)
          ->where('code', '${STATION_CODE}')
          ->pluck('id');
        if ($stationIds->isNotEmpty()) {
          \\Illuminate\\Support\\Facades\\DB::table('kds_station_routes')
            ->whereIn('station_id', $stationIds)
            ->delete();
          \\Illuminate\\Support\\Facades\\DB::table('kds_stations')
            ->whereIn('id', $stationIds)
            ->delete();
        }
      });
    }
    echo 'ok';
  `);
};

async function loginOn(page: Page, username: string): Promise<void> {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });
  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');
}

async function selectOurStation(page: Page): Promise<void> {
  const select = page.locator('[data-testid="kds-station-select"]');
  await expect(select).toBeVisible({ timeout: 15000 });
  const option = select.locator('option', { hasText: STATION_NAME }).first();
  await expect(option).toHaveCount(1, { timeout: 15000 });
  const value = (await option.getAttribute('value')) ?? '';
  await Promise.all([
    page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        response.url().includes('/pos/kds/tickets') &&
        response.url().includes(`station_id=${value}`),
      { timeout: 15000 },
    ),
    select.selectOption(value),
  ]);
  await page.waitForTimeout(200);
}

test.describe('KDS kiosk multi-context (POS)', () => {
  test.beforeAll(() => {
    setupFixtures();
  });

  test.afterEach(() => {
    clearBackendCache();
  });

  test('kitchen mengelola tiket tanpa shift sementara kasir hanya membaca dari konteks terpisah', async ({ browser }) => {
    test.setTimeout(60_000);
    const kitchenContext = await browser.newContext({ baseURL });
    const cashierContext = await browser.newContext({ baseURL });

    try {
      const kitchenPage = await kitchenContext.newPage();
      kitchenPage.on('pageerror', (error) => {
        console.log('[kds-e2e] kitchen pageerror', error.message);
      });
      kitchenPage.on('requestfailed', (request) => {
        console.log(
          '[kds-e2e] kitchen request failed',
          request.method(),
          request.url(),
          request.failure()?.errorText,
        );
      });
      kitchenPage.on('console', (message) => {
        if (message.type() === 'error') {
          console.log('[kds-e2e] kitchen console error', message.text());
        }
      });
      const kitchenRequests: string[] = [];
      kitchenPage.on('request', (request) => {
        if (request.method() !== 'GET') {
          kitchenRequests.push(`${request.method()} ${request.url()}`);
          console.log('[kds-e2e] kitchen request', request.method(), request.url());
        }
      });
      kitchenPage.on('response', (response) => {
        if (response.request().method() !== 'GET') {
          console.log(
            '[kds-e2e] kitchen response',
            response.status(),
            response.url(),
          );
        }
      });
      console.log('[kds-e2e] login kitchen');
      await loginOn(kitchenPage, 'kitchen');
      await kitchenPage.waitForURL(/\/kds/, { timeout: 20000 });
      console.log('[kds-e2e] kitchen at /kds');
      await expect(kitchenPage.locator('[data-testid="kds-layout-header"]')).toBeVisible();
      await expect(kitchenPage.locator('[data-testid="kds-page"]')).toBeVisible();

      await selectOurStation(kitchenPage);
      console.log('[kds-e2e] kitchen station selected');
      const card = kitchenPage
        .locator('[data-testid="kds-ticket-card"]')
        .filter({ hasText: PRODUCT_NAME });
      await expect(card).toBeVisible({ timeout: 15000 });
      await expect(card).toContainText(TICKET_NUMBER);
      await expect(card).toContainText('Tanpa gula');
      await expect(card).not.toContainText('Rp');
      await expect(kitchenPage.locator('[data-testid="kds-all-day-counts"]')).toContainText(
        PRODUCT_NAME,
      );

      // Cashier normally stays on POS, opens /kds directly and sees read-only UI.
      console.log('[kds-e2e] login cashier');
      const cashierPage = await cashierContext.newPage();
      cashierPage.on('requestfailed', (request) => {
        console.log(
          '[kds-e2e] cashier request failed',
          request.method(),
          request.url(),
          request.failure()?.errorText,
        );
      });
      await loginOn(cashierPage, 'cashier');
      await cashierPage.waitForURL(/\/(home|shift\/open)/, { timeout: 20000 });
      await cashierPage.goto('/kds', { waitUntil: 'networkidle' });
      await selectOurStation(cashierPage);
      console.log('[kds-e2e] cashier station selected');

      const cashierCard = cashierPage
        .locator('[data-testid="kds-ticket-card"]')
        .filter({ hasText: PRODUCT_NAME });
      await expect(cashierCard).toBeVisible({ timeout: 15000 });
      await expect(cashierPage.locator('[data-testid="kds-readonly-banner"]')).toBeVisible();
      await expect(cashierCard.locator('[data-testid="kds-item-ready-btn"]')).toHaveCount(0);
      await expect(cashierCard.locator('[data-testid="kds-ticket-bump-btn"]')).toHaveCount(0);

      // Kitchen readies + bumps the ticket, then recalls it from history.
      console.log('[kds-e2e] click item ready');
      const clickReady = async (): Promise<void> => {
        await card.locator('[data-testid="kds-item-ready-btn"]').click({ timeout: 10000 });
        console.log('[kds-e2e] click item ready done');
      };
      const [readyResponse] = await Promise.all([
        kitchenPage.waitForResponse(
          (response) =>
            response.request().method() === 'POST' &&
            response.url().includes('/pos/kds/') &&
            response.url().includes('/status'),
          { timeout: 30000 },
        ),
        clickReady(),
      ]);
      console.log('[kds-e2e] ready response', readyResponse.status());
      if (readyResponse.status() !== 200) {
        throw new Error(
          `Ready item failed: ${readyResponse.status()} ${await readyResponse.text()}`,
        );
      }
      await expect(card.locator('[data-testid="kds-ticket-status"]')).toContainText('Siap', {
        timeout: 15000,
      });
      console.log('[kds-e2e] click bump');
      await expect(card.locator('[data-testid="kds-ticket-bump-btn"]')).toBeEnabled({
        timeout: 5000,
      });
      const [bumpResponse] = await Promise.all([
        kitchenPage.waitForResponse(
          (response) =>
            response.request().method() === 'POST' &&
            response.url().includes('/pos/kds/') &&
            response.url().includes('/status'),
        ),
        card.locator('[data-testid="kds-ticket-bump-btn"]').click(),
      ]);
      console.log('[kds-e2e] bump response', bumpResponse.status());
      if (bumpResponse.status() !== 200) {
        throw new Error(
          `Bump ticket failed: ${bumpResponse.status()} ${await bumpResponse.text()}`,
        );
      }
      await expect(card).toHaveCount(0, { timeout: 15000 });

      console.log('[kds-e2e] open history');
      await kitchenPage.locator('[data-testid="kds-scope-history"]').click();
      const historyCard = kitchenPage
        .locator('[data-testid="kds-ticket-card"]')
        .filter({ hasText: PRODUCT_NAME });
      await expect(historyCard).toBeVisible({ timeout: 15000 });
      await expect(historyCard).toHaveAttribute('data-ticket-status', 'bumped');
      console.log('[kds-e2e] click recall');
      await expect(historyCard.locator('[data-testid="kds-ticket-recall-btn"]')).toBeVisible({
        timeout: 5000,
      });
      const [recallResponse] = await Promise.all([
        kitchenPage.waitForResponse(
          (response) =>
            response.request().method() === 'POST' &&
            response.url().includes('/pos/kds/') &&
            response.url().includes('/status'),
        ),
        historyCard.locator('[data-testid="kds-ticket-recall-btn"]').click(),
      ]);
      console.log('[kds-e2e] recall response', recallResponse.status());
      if (recallResponse.status() !== 200) {
        throw new Error(
          `Recall ticket failed: ${recallResponse.status()} ${await recallResponse.text()}`,
        );
      }
      await expect(historyCard).toHaveAttribute('data-ticket-status', 'ready', {
        timeout: 15000,
      });

      console.log('[kds-e2e] back to active');
      await kitchenPage.locator('[data-testid="kds-scope-active"]').click();
      await expect(kitchenPage.locator('[data-testid="kds-ticket-card"]').filter({ hasText: PRODUCT_NAME })).toBeVisible({
        timeout: 15000,
      });
      console.log('[kds-e2e] flow complete');
    } catch (error) {
      try {
        const pages = kitchenContext.pages();
        if (pages[0]) {
          console.log(
            '[kds-e2e] failure error banner',
            await pages[0].locator('[data-testid="kds-error"]').allTextContents(),
          );
          console.log(
            '[kds-e2e] failure kitchen url',
            pages[0].url(),
          );
          console.log(
            '[kds-e2e] failure kitchen body',
            (await pages[0].locator('body').innerText()).slice(0, 1200),
          );
        }
      } catch {
        // Diagnostics are best-effort.
      }
      throw error;
    } finally {
      await kitchenContext.close().catch(() => undefined);
      await cashierContext.close().catch(() => undefined);
    }
  });

  test.afterAll(() => {
    try {
      cleanupFixtures();
    } catch {
      // Cleanup best-effort.
    }
  });
});
