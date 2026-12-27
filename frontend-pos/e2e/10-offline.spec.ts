// e2e/10-offline.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

/**
 * Offline-first bounded outbox (PRD-SR-OFF-001):
 * login + shift online -> cache bootstrap -> offline cash + EDC orders ->
 * Logout/Tutup Shift blocked -> reload offline app shell -> online auto-sync.
 */

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

const closeOpenShifts = (): void => {
  tinker(`
    \\App\\Models\\CashierShift::query()->where('status', 'open')->whereNull('ended_at')->update(['ended_at' => now()]);
    \\App\\Models\\CashierShift::query()->where('status', 'open')->update(['status' => 'closed']);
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
  await page.waitForURL(/\/(home|shift\/open)/, { timeout: 15000 });
}

async function enterPin(page: Page, pin = '123456'): Promise<void> {
  for (const digit of pin) {
    await page.click(`[data-testid="pin-pad"] button:has-text("${digit}")`);
  }
}

async function ensureShiftAndBootstrap(page: Page): Promise<void> {
  if (page.url().includes('/shift/open')) {
    await page.waitForSelector('button:has-text("Morning Shift")', { timeout: 15000 });
    await page.click('button:has-text("Morning Shift")');
    await page.locator('input[inputmode="numeric"]').fill('500000');
    await page.click('button:has-text("Continue")');
    await expect(page.locator('text=Verify your shift details')).toBeVisible();
    await enterPin(page, '123456');

    const bootstrapResponse = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' && response.url().includes('/pos/offline-bootstrap'),
      { timeout: 20000 },
    );
    await page.click('button:has-text("Start Shift Now")');
    await page.waitForURL(/\/home/, { timeout: 20000 });
    await bootstrapResponse;
  } else {
    await page.waitForURL(/\/home/, { timeout: 20000 });
    // Already-open shift path (seeded): wait for bootstrap from PosTopbar/Home.
    await page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' && response.url().includes('/pos/offline-bootstrap'),
      { timeout: 20000 },
    ).catch(() => undefined);
  }

  await expect(page.locator('[data-testid="offline-status-pill"]')).toContainText('Online', {
    timeout: 15000,
  });
}

async function ensureServiceWorkerControl(page: Page): Promise<void> {
  await page.evaluate(async () => {
    if ('serviceWorker' in navigator) {
      await navigator.serviceWorker.ready;
    }
  });

  const cachedCount = async (): Promise<number> =>
    page.evaluate(async () => {
      if (!('caches' in window)) return 0;
      const names = await caches.keys();
      const shellName = names.find((name) => name.includes('selarasa-app-shell'));
      if (shellName === undefined) return 0;
      const cache = await caches.open(shellName);
      return (await cache.keys()).length;
    });

  // Dev mode serves unbundled modules: reload once under SW control so the
  // app shell modules enter the runtime cache before going offline.
  if ((await cachedCount()) < 8) {
    const bootstrapResponse = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' && response.url().includes('/pos/offline-bootstrap'),
      { timeout: 20000 },
    );
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('[data-testid="offline-status-pill"]')).toBeVisible({
      timeout: 15000,
    });
    await bootstrapResponse;
  }

  await page.waitForFunction(() => !!navigator.serviceWorker?.controller, undefined, {
    timeout: 15000,
  });
  await page.waitForFunction(
    async () => {
      if (!('caches' in window)) return false;
      const names = await caches.keys();
      const shellName = names.find((name) => name.includes('selarasa-app-shell'));
      if (shellName === undefined) return false;
      const cache = await caches.open(shellName);
      return (await cache.keys()).length >= 8;
    },
    undefined,
    { timeout: 15000 },
  );
}

async function addNasiGorengToCart(page: Page): Promise<void> {
  const productCard = page.locator('button', { hasText: 'Nasi Goreng Spesial' }).first();
  await expect(productCard).toBeVisible({ timeout: 15000 });
  await productCard.click();
  await expect(page.locator('text=Level Pedas').first()).toBeVisible();
  await page.locator('label', { hasText: 'Sedang' }).first().click();
  await page.locator('button:has-text("Add to cart")').click();
}

async function parseMoneyText(text: string): Promise<string> {
  const cleaned = text.replace(/[^\d,]/g, '').replace(/\./g, '').replace(',', '.');
  return cleaned === '' ? '0' : cleaned;
}

test.describe('POS offline-first bounded outbox', () => {
  test('creates cash + EDC orders offline, survives reload, blocks logout/close shift, then auto-syncs', async ({ page }) => {
    test.setTimeout(90_000);
    closeOpenShifts();

    const offlineRefs: string[] = [];

    try {
      await loginAs(page, 'cashier');
      await ensureShiftAndBootstrap(page);
      await ensureServiceWorkerControl(page);

      await page.selectOption('#pos-channel', { label: 'Dine In' });
      await expect(page.locator('button', { hasText: 'Nasi Goreng Spesial' }).first()).toBeVisible({
        timeout: 15000,
      });

      await page.context().setOffline(true);
      await expect(page.locator('[data-testid="offline-status-pill"]')).toContainText('Offline', {
        timeout: 15000,
      });

      // Open Bill & KDS are disabled offline.
      await expect(page.locator('[data-testid="open-tables-btn"]')).toBeDisabled();
      await expect(page.locator('[data-testid="open-kds-btn"]')).toBeDisabled();

      // 1) Cash order offline.
      await addNasiGorengToCart(page);
      await expect(page.locator('text=Cart (1)')).toBeVisible();
      await page.locator('button:has-text("Checkout")').first().click();
      await expect(page.locator('[data-testid="checkout-offline-banner"]')).toBeVisible({
        timeout: 15000,
      });
      await page.locator('input[inputmode="decimal"]').first().fill('100000');
      await page.locator('button:has-text("Selesaikan Pembayaran")').click();

      await expect(page.locator('[data-testid="offline-receipt"]')).toBeVisible({
        timeout: 15000,
      });
      await expect(page.locator('[data-testid="offline-receipt-banner"]')).toContainText(
        'STRUK OFFLINE — MENUNGGU SINKRONISASI',
      );
      const cashRef = await page.locator('[data-testid="offline-ref-number"]').innerText();
      expect(cashRef).toMatch(/^OFF-POS\d+-\d{8}-\d{4}$/);
      offlineRefs.push(cashRef);
      await page.locator('[data-testid="offline-receipt-close"]').click();

      // 2) Manual EDC order offline.
      await addNasiGorengToCart(page);
      await page.locator('button:has-text("Checkout")').first().click();
      await expect(page.locator('[data-testid="checkout-offline-banner"]')).toBeVisible({
        timeout: 15000,
      });
      const totalText = await page.locator('[data-testid="checkout-grand-total"]').innerText();
      const totalAmount = await parseMoneyText(totalText);
      await page.locator('[data-testid="payment-method-select-0"]').selectOption('edc_debit');
      await page.locator('[data-testid="payment-amount"]').fill(totalAmount);
      const referenceInput = page.locator('label', { hasText: 'Referensi' }).locator('input');
      await referenceInput.fill('EDC-OFFLINE-001');
      await page.locator('button:has-text("Selesaikan Pembayaran")').click();

      await expect(page.locator('[data-testid="offline-receipt"]')).toBeVisible({
        timeout: 15000,
      });
      const edcRef = await page.locator('[data-testid="offline-ref-number"]').innerText();
      expect(edcRef).toMatch(/^OFF-POS\d+-\d{8}-\d{4}$/);
      expect(edcRef).not.toBe(cashRef);
      offlineRefs.push(edcRef);
      await page.locator('[data-testid="offline-receipt-close"]').click();

      await expect(page.locator('[data-testid="offline-status-pill"]')).toContainText('2 antre');

      // Logout and Tutup Shift are blocked with the pending outbox count.
      await page.locator('[data-testid="pos-logout-btn"]').click();
      await expect(page.locator('[data-testid="offline-guard-modal"]')).toBeVisible();
      await expect(page.locator('[data-testid="offline-guard-count"]')).toHaveText('2');
      await page.locator('[data-testid="offline-guard-close"]').click();

      await page.locator('button[aria-label="End shift"]').click();
      await expect(page.locator('[data-testid="offline-guard-modal"]')).toBeVisible();
      await expect(page.locator('[data-testid="offline-guard-count"]')).toHaveText('2');
      await page.locator('[data-testid="offline-guard-close"]').click();

      // Queue panel lists both OFF numbers.
      await page.locator('[data-testid="offline-status-pill"]').click();
      await expect(page.locator('[data-testid="offline-queue-panel"]')).toBeVisible();
      await expect(page.locator('[data-testid="offline-queue-item"]')).toHaveCount(2);
      await expect(page.locator('[data-testid="offline-queue-panel"]')).toContainText(cashRef);
      await expect(page.locator('[data-testid="offline-queue-panel"]')).toContainText(edcRef);

      // Reload while still offline: app shell + outbox + session remain usable.
      await page.reload({ waitUntil: 'domcontentloaded' });
      await expect(page).toHaveURL(/\/home/, { timeout: 15000 });
      await expect(page.locator('[data-testid="offline-status-pill"]')).toContainText('Offline', {
        timeout: 15000,
      });
      await expect(page.locator('button', { hasText: 'Nasi Goreng Spesial' }).first()).toBeVisible({
        timeout: 15000,
      });

      await page.locator('[data-testid="offline-status-pill"]').click();
      await expect(page.locator('[data-testid="offline-queue-item"]')).toHaveCount(2);
      await expect(page.locator('[data-testid="offline-queue-panel"]')).toContainText(cashRef);
      await expect(page.locator('[data-testid="offline-queue-panel"]')).toContainText(edcRef);
      await page.locator('[data-testid="offline-status-pill"]').click();

      // Back online: auto-sync drains the outbox and issues official numbers.
      await page.context().setOffline(false);
      await expect(page.locator('[data-testid="offline-status-pill"]')).not.toContainText('antre', {
        timeout: 20000,
      });
      await expect(page.locator('[data-testid="offline-status-pill"]')).toContainText('Online', {
        timeout: 20000,
      });

      await page.locator('[data-testid="offline-status-pill"]').click();
      await expect(page.locator('[data-testid="offline-queue-panel"]')).toContainText(
        'Antrean offline kosong',
        { timeout: 15000 },
      );

      const synced = tinker(`
        $refs = ${JSON.stringify(offlineRefs)};
        $rows = \\App\\Models\\Order::query()
          ->whereIn('offline_ref_number', $refs)
          ->get(['offline_ref_number', 'order_number', 'inventory_deduction_status']);
        echo json_encode($rows->toArray());
      `);
      const rows = JSON.parse(synced) as Array<{ offline_ref_number: string; order_number: string }>;
      expect(rows).toHaveLength(2);
      for (const row of rows) {
        expect(row.order_number).toMatch(/^ORD-/);
      }
      expect(rows.map((row) => row.offline_ref_number).sort()).toEqual([...offlineRefs].sort());
    } finally {
      await page.context().setOffline(false).catch(() => undefined);
      try {
        tinker(`
          $refs = ${JSON.stringify(offlineRefs)};
          if ($refs !== []) {
            $orderIds = \\Illuminate\\Support\\Facades\\DB::table('orders')->whereIn('offline_ref_number', $refs)->pluck('id');
            $actor = \\App\\Models\\User::where('username', 'admin')->first();
            // Restore the stock consumed by these test sales so later E2E
            // specs still have enough demo ingredients to check out.
            foreach ($orderIds as $orderId) {
              $movements = \\App\\Models\\StockMovement::query()
                ->where('reference_id', 'order:'.$orderId)
                ->where('movement_type', 'SALE_OUT')
                ->get();
              foreach ($movements as $movement) {
                if ($actor === null) {
                  continue;
                }
                if (\\App\\Models\\StockMovement::query()->where('reference_movement_id', $movement->id)->exists()) {
                  continue;
                }
                app(\\App\\Services\\InventoryService::class)->reverseOrderSaleMovement(
                  (int) $movement->id,
                  $actor,
                  'E2E offline cleanup',
                  'e2e-offline-reversal-'.$movement->id,
                );
              }
            }
            \\Illuminate\\Support\\Facades\\DB::transaction(function () use ($orderIds) {
              \\Illuminate\\Support\\Facades\\DB::statement('SET LOCAL session_replication_role = replica');
              if ($orderIds->isNotEmpty()) {
                \\Illuminate\\Support\\Facades\\DB::table('offline_sync_events')->whereIn('order_id', $orderIds)->delete();
                \\Illuminate\\Support\\Facades\\DB::table('offline_sync_issues')->whereIn('order_id', $orderIds)->delete();
                \\Illuminate\\Support\\Facades\\DB::table('order_payments')->whereIn('order_id', $orderIds)->delete();
                \\Illuminate\\Support\\Facades\\DB::table('order_items')->whereIn('order_id', $orderIds)->delete();
                \\Illuminate\\Support\\Facades\\DB::table('orders')->whereIn('id', $orderIds)->delete();
              }
            });
          }
          echo 'ok';
        `);
      } catch {
        // Cleanup best-effort.
      }
    }
  });
});
