// e2e/9-kds.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

/**
 * KDS kiosk (PRD-SR-KDS-002 v1.1).
 *
 * Kitchen logs in straight to /kds without a cashier shift, works the three
 * status lanes, acknowledges partial voids, bumps and recalls, while cashier
 * stays on POS and reads the KDS read-only from a separate context.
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
const VOID_PRODUCT_NAME = `Kopi Void E2E ${RUN}`;
const SIDEBAR_PRODUCT_NAME = `Roti E2E ${RUN}`;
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

    $makeTicket = function (string $suffix, string $table, string $product, string $status, string $itemStatus, int $qty = 1) use ($outlet, $station): \\App\\Models\\KdsTicket {
      $ticket = \\App\\Models\\KdsTicket::query()->create([
        'outlet_id' => $outlet->id,
        'station_id' => $station->id,
        'idempotency_key' => 'e2e-kds-pos:${RUN_LOWER}:ticket:' . $suffix,
        'source_group_key' => 'e2e-kds-pos:${RUN_LOWER}:group:' . $suffix,
        'source_type' => 'direct_order',
        'open_bill_id' => null,
        'order_id' => null,
        'round_no' => null,
        'ticket_number' => '${TICKET_NUMBER}' . $suffix,
        'table_label' => $table,
        'guest_label' => 'Tamu E2E',
        'channel_name' => 'Dine In',
        'status' => $status,
        'version' => 1,
      ]);

      return $ticket;
    };

    $mainTicket = $makeTicket('', 'Meja E2E ${RUN}', '${PRODUCT_NAME}', 'new', 'new');
    \\App\\Models\\KdsTicketItem::query()->create([
      'kds_ticket_id' => $mainTicket->id,
      'open_bill_item_id' => null,
      'order_item_id' => null,
      'product_name_snapshot' => '${PRODUCT_NAME}',
      'variant_snapshot' => 'Hot',
      'modifiers_snapshot' => [],
      'quantity' => 1,
      'notes' => 'Tanpa gula',
      'status' => 'new',
    ]);

    $voidTicket = $makeTicket('-V', 'Meja Void ${RUN}', '${VOID_PRODUCT_NAME}', 'ready', 'ready', 2);
    $voidItem = \\App\\Models\\KdsTicketItem::query()->create([
      'kds_ticket_id' => $voidTicket->id,
      'open_bill_item_id' => null,
      'order_item_id' => null,
      'product_name_snapshot' => '${VOID_PRODUCT_NAME}',
      'variant_snapshot' => 'Hot',
      'modifiers_snapshot' => [],
      'quantity' => 2,
      'notes' => 'Void sebagian',
      'status' => 'ready',
    ]);
    \\Illuminate\\Support\\Facades\\DB::table('kds_ticket_items')
      ->where('id', $voidItem->id)
      ->update([
        'voided_qty' => 1,
        'acked_void_qty' => 0,
        'last_void_reason' => 'Tamu batal 1',
        'last_void_by_name' => 'Kasir',
      ]);

    $sidebarTicket = $makeTicket('-S', 'Meja Roti ${RUN}', '${SIDEBAR_PRODUCT_NAME}', 'new', 'new');
    \\App\\Models\\KdsTicketItem::query()->create([
      'kds_ticket_id' => $sidebarTicket->id,
      'open_bill_item_id' => null,
      'order_item_id' => null,
      'product_name_snapshot' => '${SIDEBAR_PRODUCT_NAME}',
      'variant_snapshot' => 'Original',
      'modifiers_snapshot' => [],
      'quantity' => 1,
      'notes' => null,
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
          ->where('ticket_number', 'like', '${TICKET_NUMBER}%')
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

async function loginKitchen(page: Page): Promise<void> {
  await loginOn(page, 'kitchen');
  await page.waitForURL(/\/kds/, { timeout: 20000 });
  await expect(page.locator('[data-testid="kds-layout-header"]')).toBeVisible();
  await expect(page.locator('[data-testid="kds-page"]')).toBeVisible();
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

async function ensureSidebarVisible(page: Page): Promise<void> {
  if ((await page.locator('[data-testid="kds-all-day-counts"]').count()) === 0) {
    await page.locator('[data-testid="kds-sidebar-toggle"]').click();
  }
  await expect(page.locator('[data-testid="kds-all-day-counts"]')).toBeVisible();
}

test.describe('KDS kiosk redesign (POS)', () => {
  test.beforeAll(() => {
    setupFixtures();
  });

  test.afterEach(() => {
    clearBackendCache();
  });

  test('kitchen mengelola tiket lintas lane, void per item, bump/recall, sementara kasir hanya membaca', async ({
    browser,
  }) => {
    test.setTimeout(90_000);
    const kitchenContext = await browser.newContext({ baseURL, viewport: { width: 1280, height: 720 } });
    const cashierContext = await browser.newContext({ baseURL, viewport: { width: 1280, height: 720 } });

    try {
      const kitchenPage = await kitchenContext.newPage();
      await loginKitchen(kitchenPage);
      await selectOurStation(kitchenPage);

      const mainCard = kitchenPage
        .locator('[data-testid="kds-lane-new"] [data-testid="kds-ticket-card"]')
        .filter({ hasText: PRODUCT_NAME });
      await expect(mainCard).toBeVisible({ timeout: 15000 });
      await expect(mainCard.locator(`[title="${TICKET_NUMBER}"]`)).toHaveCount(1);
      await expect(mainCard).toContainText('Tanpa gula');
      await expect(mainCard).not.toContainText('Rp');

      await ensureSidebarVisible(kitchenPage);
      await expect(kitchenPage.locator('[data-testid="kds-all-day-counts"]')).toContainText(
        PRODUCT_NAME,
      );
      await kitchenPage.locator('[data-testid="kds-sidebar-close"]').click();

      // Cashier normally stays on POS, opens /kds directly and sees read-only UI.
      const cashierPage = await cashierContext.newPage();
      await loginOn(cashierPage, 'cashier');
      await cashierPage.waitForURL(/\/(home|shift\/open)/, { timeout: 20000 });
      await cashierPage.goto('/kds', { waitUntil: 'networkidle' });
      await selectOurStation(cashierPage);

      const cashierCard = cashierPage
        .locator('[data-testid="kds-ticket-card"]')
        .filter({ hasText: PRODUCT_NAME });
      await expect(cashierCard).toBeVisible({ timeout: 15000 });
      await expect(cashierPage.locator('[data-testid="kds-readonly-banner"]')).toBeVisible();
      await expect(cashierCard.locator('[data-testid="kds-item-ready-btn"]')).toHaveCount(0);
      await expect(cashierCard.locator('[data-testid="kds-ticket-bump-btn"]')).toHaveCount(0);
      await expect(cashierCard.locator('[data-testid="kds-ticket-start-all-btn"]')).toHaveCount(0);
      await expect(cashierCard.locator('[data-testid="kds-readonly-note"]')).toBeVisible();

      // Kitchen: Mulai -> Tandai Siap -> Selesaikan -> Riwayat -> Panggil Ulang.
      const [startResponse] = await Promise.all([
        kitchenPage.waitForResponse(
          (response) =>
            response.request().method() === 'POST' &&
            response.url().includes('/pos/kds/') &&
            response.url().includes('/status'),
          { timeout: 30000 },
        ),
        mainCard.locator('[data-testid="kds-ticket-start-all-btn"]').click({ timeout: 10000 }),
      ]);
      expect(startResponse.status()).toBe(200);

      const processingCard = kitchenPage
        .locator('[data-testid="kds-lane-in_progress"] [data-testid="kds-ticket-card"]')
        .filter({ hasText: PRODUCT_NAME });
      await expect(processingCard).toBeVisible({ timeout: 15000 });
      await expect(processingCard.locator('[data-testid="kds-ticket-ready-all-btn"]')).toHaveText(
        'Tandai Siap',
      );

      const [readyResponse] = await Promise.all([
        kitchenPage.waitForResponse(
          (response) =>
            response.request().method() === 'POST' &&
            response.url().includes('/pos/kds/') &&
            response.url().includes('/status'),
          { timeout: 30000 },
        ),
        processingCard.locator('[data-testid="kds-ticket-ready-all-btn"]').click(),
      ]);
      expect(readyResponse.status()).toBe(200);

      const readyCard = kitchenPage
        .locator('[data-testid="kds-lane-ready"] [data-testid="kds-ticket-card"]')
        .filter({ hasText: PRODUCT_NAME });
      await expect(readyCard).toBeVisible({ timeout: 15000 });
      await expect(readyCard.locator('[data-testid="kds-ticket-bump-btn"]')).toBeEnabled();

      const [bumpResponse] = await Promise.all([
        kitchenPage.waitForResponse(
          (response) =>
            response.request().method() === 'POST' &&
            response.url().includes('/pos/kds/') &&
            response.url().includes('/status'),
        ),
        readyCard.locator('[data-testid="kds-ticket-bump-btn"]').click(),
      ]);
      expect(bumpResponse.status()).toBe(200);
      await expect(
        kitchenPage.locator('[data-testid="kds-ticket-card"]').filter({ hasText: PRODUCT_NAME }),
      ).toHaveCount(0, { timeout: 15000 });
      await expect(kitchenPage.locator('[data-testid="kds-undo-toast"]')).toBeVisible();
      await expect(kitchenPage.locator('[data-testid="kds-undo-btn"]')).toHaveText('Urungkan');

      await kitchenPage.locator('[data-testid="kds-scope-history"]').click();
      const historyCard = kitchenPage
        .locator('[data-testid="kds-ticket-card"]')
        .filter({ hasText: PRODUCT_NAME });
      await expect(historyCard).toBeVisible({ timeout: 15000 });
      await expect(historyCard).toHaveAttribute('data-ticket-status', 'bumped');

      await kitchenPage.locator('[data-testid="kds-view-expo"]').click();
      await expect(
        kitchenPage
          .locator('[data-testid="kds-expo-group"]')
          .filter({ hasText: `Meja E2E ${RUN}` }),
      ).toBeVisible({ timeout: 15000 });
      await kitchenPage.locator('[data-testid="kds-view-board"]').click();
      await expect(historyCard).toBeVisible({ timeout: 15000 });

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
      expect(recallResponse.status()).toBe(200);
      await expect(historyCard).toHaveAttribute('data-ticket-status', 'ready', {
        timeout: 15000,
      });

      await kitchenPage.locator('[data-testid="kds-scope-active"]').click();
      await expect(
        kitchenPage.locator('[data-testid="kds-ticket-card"]').filter({ hasText: PRODUCT_NAME }),
      ).toBeVisible({ timeout: 15000 });
    } finally {
      await kitchenContext.close().catch(() => undefined);
      await cashierContext.close().catch(() => undefined);
    }
  });

  test('tiket dengan void sebagian menampilkan Konfirmasi Void, mengunci Selesaikan, dan membuka kunci setelah Terima Void', async ({
    page,
  }) => {
    test.setTimeout(60_000);
    await loginKitchen(page);
    await selectOurStation(page);

    const voidCard = page
      .locator('[data-testid="kds-lane-ready"] [data-testid="kds-ticket-card"]')
      .filter({ hasText: VOID_PRODUCT_NAME });
    await expect(voidCard).toBeVisible({ timeout: 15000 });
    await expect(voidCard.locator('[data-testid="kds-ticket-status"]')).toContainText(
      'VOID PERLU KONFIRMASI',
    );
    await expect(voidCard.locator('[data-testid="kds-ticket-bump-btn"]')).toBeDisabled();
    await expect(voidCard).toContainText('Konfirmasi void dulu');

    const [ackResponse] = await Promise.all([
      page.waitForResponse(
        (response) =>
          response.request().method() === 'POST' && response.url().includes('/ack-void'),
      ),
      voidCard.locator('[data-testid="kds-ack-void"]').click(),
    ]);
    expect(ackResponse.status()).toBe(200);
    await expect(voidCard.locator('[data-testid="kds-ticket-bump-btn"]')).toBeEnabled({
      timeout: 15000,
    });
    await expect(voidCard.locator('[data-testid="kds-ticket-status"]')).not.toContainText(
      'VOID PERLU KONFIRMASI',
    );
  });

  test('layout 1280x720: header/control bar ramping, 3 lane >= 320px, font >= 14px, aksi utama >= 56px, dan tema bertahan', async ({
    browser,
  }) => {
    test.setTimeout(60_000);
    const context = await browser.newContext({ baseURL, viewport: { width: 1280, height: 720 } });
    const page = await context.newPage();

    try {
      await loginKitchen(page);
      await selectOurStation(page);
      await expect(page.locator('[data-testid="kds-ticket-card"]').first()).toBeVisible({
        timeout: 15000,
      });

      const headerBox = await page.locator('[data-testid="kds-layout-header"]').boundingBox();
      const controlBox = await page.locator('[data-testid="kds-control-bar"]').boundingBox();
      expect(headerBox).not.toBeNull();
      expect(controlBox).not.toBeNull();
      expect(headerBox!.height).toBeLessThanOrEqual(64);
      expect(controlBox!.height).toBeLessThanOrEqual(52);

      await expect(page.locator('[data-testid="kds-all-day-counts"]')).toHaveCount(0);
      for (const lane of ['new', 'in_progress', 'ready']) {
        const laneBox = await page.locator(`[data-testid="kds-lane-${lane}"]`).boundingBox();
        expect(laneBox).not.toBeNull();
        expect(laneBox!.width).toBeGreaterThanOrEqual(320);
      }

      const primaryBox = await page
        .locator('[data-testid="kds-ticket-card"] button.kds-action-primary')
        .first()
        .boundingBox();
      expect(primaryBox).not.toBeNull();
      expect(primaryBox!.height).toBeGreaterThanOrEqual(56);

      const smallText = await page.evaluate(() => {
        const root = document.querySelector('[data-testid="kds-layout"]');
        if (!root) return ['missing root'];
        const offenders: string[] = [];
        const tags = new Set(['SCRIPT', 'STYLE', 'OPTION', 'SVG', 'PATH', 'NOSCRIPT']);

        for (const element of Array.from(root.querySelectorAll('*'))) {
          if (tags.has(element.tagName)) continue;
          const html = element as HTMLElement;
          if (html.getClientRects().length === 0) continue;
          const hasText = Array.from(element.childNodes).some(
            (node) => node.nodeType === Node.TEXT_NODE && (node.textContent ?? '').trim() !== '',
          );
          if (!hasText) continue;
          const size = Number.parseFloat(getComputedStyle(element).fontSize);
          if (Number.isFinite(size) && size < 14) {
            offenders.push(
              `${element.tagName}.${String(element.className).slice(0, 60)}:${size}px:${(element.textContent ?? '').trim().slice(0, 30)}`,
            );
          }
        }

        return offenders;
      });
      expect(smallText).toEqual([]);

      await page.locator('[data-testid="kds-settings-btn"]').click();
      await expect(page.locator('#kds-settings-panel')).toBeVisible();
      await page.locator('[data-testid="kds-theme-light"]').click();
      await expect(page.locator('[data-testid="kds-layout"]')).toHaveAttribute(
        'data-kds-theme',
        'light',
      );
      await page.reload({ waitUntil: 'domcontentloaded' });
      await expect(page.locator('[data-testid="kds-layout"]')).toHaveAttribute(
        'data-kds-theme',
        'light',
        { timeout: 15000 },
      );
    } finally {
      await context.close().catch(() => undefined);
    }
  });

  test('layout 1440x900: sidebar Total Item Aktif terbuka dan klik item menyorot tiket', async ({
    browser,
  }) => {
    test.setTimeout(60_000);
    const context = await browser.newContext({ baseURL, viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();

    try {
      await loginKitchen(page);
      await selectOurStation(page);

      const sidebar = page.locator('[data-testid="kds-all-day-counts"]');
      await expect(sidebar).toBeVisible({ timeout: 15000 });
      await expect(sidebar).toContainText('Total Item Aktif');
      await expect(sidebar).toContainText('seluruh outlet');
      const sidebarBox = await sidebar.boundingBox();
      expect(sidebarBox).not.toBeNull();
      expect(sidebarBox!.width).toBeGreaterThanOrEqual(240);

      const itemButton = sidebar.locator('[data-testid="kds-all-day-item"]').filter({
        hasText: SIDEBAR_PRODUCT_NAME,
      });
      await expect(itemButton).toBeVisible();
      const targetCard = page
        .locator('[data-testid="kds-ticket-card"]')
        .filter({ hasText: SIDEBAR_PRODUCT_NAME });
      await expect(targetCard).toHaveAttribute('data-highlighted', 'false');

      await itemButton.click();
      await expect(targetCard).toHaveAttribute('data-highlighted', 'true');

      await itemButton.click();
      await expect(targetCard).toHaveAttribute('data-highlighted', 'false');
    } finally {
      await context.close().catch(() => undefined);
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
