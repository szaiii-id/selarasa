import { test, expect, type Page, type APIRequestContext } from '@playwright/test';
import { execSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';
const apiBase =
  process.env.PLAYWRIGHT_API_URL ??
  (process.env.CI ? 'http://127.0.0.1:8001/api/v1' : 'http://selarasa:8001/api/v1');

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

interface SelfOrderSeed {
  token: string;
  table_id: number;
  table_name: string;
}

function seedSelfOrder(): SelfOrderSeed {
  const output = tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $outlet->update(['is_active' => true]);
    $channel = \\App\\Models\\SalesChannel::query()
      ->where('code', 'dine_in')
      ->orWhere('channel_type', 'direct')
      ->orderByRaw("CASE WHEN code = 'dine_in' THEN 0 ELSE 1 END")
      ->firstOrFail();
    \\App\\Models\\OutletSalesChannel::query()->updateOrCreate(
      ['outlet_id' => $outlet->id, 'sales_channel_id' => $channel->id],
      ['is_active' => true],
    );
    \\App\\Models\\OutletSelfOrderSetting::query()->updateOrCreate(
      ['outlet_id' => $outlet->id],
      [
        'self_order_enabled' => true,
        'self_order_require_confirmation' => true,
        'self_order_sales_channel_id' => $channel->id,
        'max_pending_per_table' => 5,
        'max_items_per_request' => 30,
        'request_ttl_minutes' => 30,
      ],
    );

    $area = \\App\\Models\\DiningArea::query()->firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'Self Order E2E'],
      ['sort_order' => 99, 'is_active' => true, 'version' => 0],
    );
    $table = \\App\\Models\\DiningTable::query()->updateOrCreate(
      ['outlet_id' => $outlet->id, 'code' => 'SO01'],
      [
        'dining_area_id' => $area->id,
        'name' => 'Meja SO01',
        'capacity' => 4,
        'sort_order' => 99,
        'is_active' => true,
      ],
    );

    $user = \\App\\Models\\User::query()->firstOrCreate(
      ['username' => 'e2e_self_order'],
      [
        'name' => 'E2E Self Order',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'cashier',
        'is_active' => true,
      ],
    );
    $user->update(['role' => 'cashier', 'is_active' => true, 'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01')]);
    \\App\\Models\\UserOutlet::query()->updateOrCreate(
      ['user_id' => $user->id, 'outlet_id' => $outlet->id],
      ['is_primary' => true],
    );
    $master = \\App\\Models\\Shift::query()->firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'E2E 24H'],
      ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true],
    );
    if (! \\App\\Models\\CashierShift::query()->where('user_id', $user->id)->where('status', 'open')->exists()) {
      \\App\\Models\\CashierShift::query()->create([
        'outlet_id' => $outlet->id,
        'user_id' => $user->id,
        'shift_id' => $master->id,
        'opening_balance' => '500000.00',
        'status' => 'open',
        'started_at' => now(),
      ]);
    }

    $station = \\App\\Models\\KdsStation::query()
      ->where('outlet_id', $outlet->id)
      ->where('role', 'kitchen')
      ->where('is_active', true)
      ->orderByDesc('is_default_for_role')
      ->first();
    if ($station === null) {
      $station = \\App\\Models\\KdsStation::query()->create([
        'outlet_id' => $outlet->id,
        'code' => 'e2e-kitchen',
        'name' => 'Dapur E2E',
        'role' => 'kitchen',
        'linked_printer_id' => null,
        'warning_minutes' => 10,
        'overdue_minutes' => 15,
        'recall_window_minutes' => 120,
        'sound_enabled' => false,
        'is_default_for_role' => true,
        'is_active' => true,
        'version' => 1,
      ]);
    } elseif (! $station->is_default_for_role && ! \\App\\Models\\KdsStation::query()
      ->where('outlet_id', $outlet->id)
      ->where('role', 'kitchen')
      ->where('is_default_for_role', true)
      ->exists()) {
      $station->update(['is_default_for_role' => true]);
    }

    $admin = \\App\\Models\\User::query()->where('username', 'admin')->firstOrFail();
    $qr = app(\\App\\Services\\SelfOrder\\TableQrService::class)->generate((int) $outlet->id, (int) $table->id, $admin);
    echo json_encode([
      'token' => $qr['token'],
      'table_id' => (int) $table->id,
      'table_name' => (string) $table->name,
    ]);
  `);
  const lines = output.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
  return JSON.parse(lines[lines.length - 1] ?? '{}') as SelfOrderSeed;
}

function cleanupSelfOrder(tableId: number): void {
  tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $open = \\App\\Models\\OpenBill::query()
      ->where('outlet_id', $outlet->id)
      ->where('dining_table_id', ${tableId})
      ->whereIn('status', ['open', 'split'])
      ->get();
    foreach ($open as $bill) {
      try {
        app(\\App\\Services\\Dining\\OpenBillService::class)->forceCancel(
          $bill,
          (int) $bill->version,
          'E2E Self Order cleanup',
          (string) \\Illuminate\\Support\\Str::uuid(),
          $admin,
        );
      } catch (\\Throwable) {
      }
    }
    \\App\\Models\\SelfOrderRequest::query()
      ->where('outlet_id', $outlet->id)
      ->where('dining_table_id', ${tableId})
      ->where('status', 'pending_confirmation')
      ->update(['status' => 'cancelled']);
    echo 'ok';
  `);
}

async function loginPos(page: Page, username: string): Promise<void> {
  await page.context().clearCookies();
  await page.goto('/login', { waitUntil: 'networkidle' });
  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');
  await page.waitForURL(/\/(home|shift\/open)/, { timeout: 20000 });
  await page.waitForLoadState('networkidle');
}

interface PreparedOrder {
  request_code: string;
  tracking_token: string;
  request_id: number;
}

async function submitViaApi(
  request: APIRequestContext,
  token: string,
  guestName: string,
): Promise<PreparedOrder> {
  const menuResponse = await request.get(`${apiBase}/public/self-order/${token}/menu`);
  expect(menuResponse.ok()).toBeTruthy();
  const menu = (await menuResponse.json()) as {
    data: {
      products: Array<{
        name: string;
        product_ref: string;
        variants: Array<{
          variant_ref: string;
          is_available: boolean;
          modifier_groups: Array<{
            min_select: number;
            options: Array<{ modifier_ref: string; name: string; is_available: boolean }>;
          }>;
        }>;
      }>;
    };
  };
  const product = menu.data.products.find((item) => item.name === 'Nasi Goreng Spesial');
  expect(product).toBeDefined();
  const variant = product?.variants.find((item) => item.is_available);
  expect(variant).toBeDefined();
  const requiredGroup = variant?.modifier_groups.find((group) => group.min_select > 0);
  const option =
    requiredGroup?.options.find((item) => item.is_available && item.name === 'Sedang') ??
    requiredGroup?.options.find((item) => item.is_available);
  const modifiers = option ? [option.modifier_ref] : [];
  const items = [
    {
      product_ref: product?.product_ref,
      variant_ref: variant?.variant_ref,
      qty: 1,
      modifiers,
      item_note: null,
    },
  ];

  const quoteResponse = await request.post(`${apiBase}/public/self-order/${token}/quote`, {
    data: { guest_name: guestName, order_note: null, items },
  });
  expect(quoteResponse.ok()).toBeTruthy();
  const quote = (await quoteResponse.json()) as { data: { pricing: { estimated_total: string } } };

  const submitResponse = await request.post(`${apiBase}/public/self-order/${token}/requests`, {
    headers: { 'Idempotency-Key': randomUUID() },
    data: {
      guest_name: guestName,
      order_note: null,
      expected_total: quote.data.pricing.estimated_total,
      items,
    },
  });
  expect(submitResponse.status()).toBe(201);
  const submitted = (await submitResponse.json()) as {
    data: { request: { request_code: string; id?: number }; tracking_token: string };
  };

  const idOutput = tinker(`
    echo \\App\\Models\\SelfOrderRequest::query()->where('request_code', '${submitted.data.request.request_code}')->value('id');
  `);
  const id = Number(idOutput.split(/\r?\n/).map((line) => line.trim()).filter(Boolean).pop());

  return {
    request_code: submitted.data.request.request_code,
    tracking_token: submitted.data.tracking_token,
    request_id: id,
  };
}

function closeSelfOrderShift(): void {
  tinker(`
    $user = \\App\\Models\\User::query()->where('username', 'e2e_self_order')->first();
    if ($user) {
      \\App\\Models\\CashierShift::query()
        ->where('user_id', $user->id)
        ->where('status', 'open')
        ->update(['status' => 'closed', 'ended_at' => now()]);
    }
    echo 'ok';
  `);
}

test.describe('Self Order QR (POS + public page)', () => {
  test.afterAll(() => {
    closeSelfOrderShift();
  });

  test.afterEach(() => {
    try {
      execSync(
        `docker exec ${backendContainer} php artisan cache:clear`,
        { stdio: 'ignore' },
      );
    } catch {
      // ignore
    }
  });

  test('tamu scan QR, pilih menu + modifier, kirim pesanan, dan lihat status', async ({
    page,
    context,
  }) => {
    const seed = seedSelfOrder();
    cleanupSelfOrder(seed.table_id);

    await context.clearCookies();
    await page.goto(`/order/${seed.token}`, { waitUntil: 'networkidle' });

    await expect(page.locator('[data-testid="self-order-outlet"]')).toHaveText('Outlet Utama', {
      timeout: 15000,
    });
    await expect(page.getByText('Meja SO01')).toBeVisible();

    const product = page.getByRole('button', { name: /Nasi Goreng Spesial/ }).first();
    await expect(product).toBeVisible({ timeout: 15000 });
    await product.click();

    const modal = page.locator('[data-testid="self-order-product-modal"]');
    await expect(modal).toBeVisible();
    const sedang = modal.getByRole('button', { name: /Sedang/ }).first();
    if (await sedang.count()) {
      await sedang.click();
    }
    await page.locator('[data-testid="self-order-add-to-cart"]').click();
    await expect(modal).toBeHidden();

    await page.locator('[data-testid="self-order-review-button"]').click();
    await expect(page.locator('[data-testid="self-order-estimated-total"]')).toBeVisible({ timeout: 15000 });
    await page.fill('#self-order-guest-name', 'Tamu E2E');
    await page.locator('[data-testid="self-order-submit"]').click();

    await expect(page.locator('[data-testid="self-order-status-badge"]')).toContainText(
      'Menunggu Konfirmasi Kasir',
      { timeout: 15000 },
    );
    const requestCode = (await page.locator('[data-testid="self-order-status-card"] h2').innerText()).trim();
    expect(requestCode).toMatch(/^SO-\d{8}-\d{6}$/);

    await page.reload({ waitUntil: 'networkidle' });
    await expect(page.locator('[data-testid="self-order-last-request-banner"]')).toContainText(requestCode, {
      timeout: 15000,
    });
    await page.getByRole('button', { name: 'Lihat Status' }).click();
    await expect(page.locator('[data-testid="self-order-status-badge"]')).toContainText('Menunggu Konfirmasi Kasir');

    await page.locator('[data-testid="self-order-cancel"]').click();
    await expect(page.locator('[data-testid="self-order-status-badge"]')).toContainText('Dibatalkan', {
      timeout: 15000,
    });

    cleanupSelfOrder(seed.table_id);
  });

  test('kasir konfirmasi & tolak pesanan dari antrean; konfirmasi membuat Open Bill + KDS Self Order', async ({
    page,
    request,
    context,
  }) => {
    const seed = seedSelfOrder();
    cleanupSelfOrder(seed.table_id);

    const confirmedOrder = await submitViaApi(request, seed.token, 'Konfirmasi E2E');

    await loginPos(page, 'e2e_self_order');
    await page.locator('[data-testid="self-order-queue-trigger"]').click();
    const modal = page.locator('[data-testid="self-order-queue-modal"]');
    await expect(modal).toBeVisible();
    await expect(modal).toContainText(confirmedOrder.request_code, { timeout: 15000 });
    await modal.locator(`[data-testid="self-order-confirm-${confirmedOrder.request_id}"]`).click();
    await expect(modal.locator('[data-testid="self-order-queue-success"]')).toContainText('dikonfirmasi', {
      timeout: 15000,
    });

    const backendState = tinker(`
      $request = \\App\\Models\\SelfOrderRequest::query()->findOrFail(${confirmedOrder.request_id});
      $item = \\App\\Models\\OpenBillItem::query()->where('self_order_request_id', $request->id)->firstOrFail();
      $ticket = \\App\\Models\\KdsTicket::query()->where('open_bill_id', $request->open_bill_id)->first();
      echo json_encode([
        'status' => $request->status,
        'round_no' => (int) $request->open_bill_round_no,
        'item_status' => $item->status,
        'ticket_self_order' => $ticket ? (bool) $ticket->is_self_order : null,
      ]);
    `);
    const lines = backendState.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
    const parsed = JSON.parse(lines[lines.length - 1] ?? '{}') as {
      status: string;
      round_no: number;
      item_status: string;
      ticket_self_order: boolean | null;
    };
    expect(parsed.status).toBe('confirmed');
    expect(parsed.round_no).toBe(1);
    expect(parsed.item_status).toBe('fired');
    if (parsed.ticket_self_order !== null) {
      expect(parsed.ticket_self_order).toBe(true);
    }

    const rejectedOrder = await submitViaApi(request, seed.token, 'Tolak E2E');
    await modal.locator('[data-testid="self-order-queue-refresh"]').click();
    await expect(modal).toContainText(rejectedOrder.request_code, { timeout: 15000 });
    await modal.locator(`[data-testid="self-order-reject-${rejectedOrder.request_id}"]`).click();
    await modal.locator('[data-testid="self-order-reject-reason"]').fill('Menu sedang habis');
    await modal.locator('[data-testid="self-order-reject-submit"]').click();
    await expect(modal.locator('[data-testid="self-order-queue-success"]')).toContainText('ditolak', {
      timeout: 15000,
    });

    const statusResponse = await request.get(
      `${apiBase}/public/self-order/${seed.token}/requests/${rejectedOrder.tracking_token}`,
    );
    expect(statusResponse.ok()).toBeTruthy();
    const statusBody = (await statusResponse.json()) as {
      data: { status: string; reject_reason: string };
    };
    expect(statusBody.data.status).toBe('rejected');
    expect(statusBody.data.reject_reason).toBe('Menu sedang habis');

    await context.clearCookies();
    cleanupSelfOrder(seed.table_id);
  });

  test('halaman publik menampilkan QR tidak valid dan guard offline saat review', async ({
    page,
    context,
  }) => {
    const seed = seedSelfOrder();
    cleanupSelfOrder(seed.table_id);

    await context.clearCookies();
    await page.goto('/order/token-tidak-valid', { waitUntil: 'networkidle' });
    await expect(page.locator('[data-testid="self-order-load-error"]')).toContainText('QR Tidak Valid', {
      timeout: 15000,
    });

    await page.goto(`/order/${seed.token}`, { waitUntil: 'networkidle' });
    const product = page.getByRole('button', { name: /Es Teh Manis/ }).first();
    await expect(product).toBeVisible({ timeout: 15000 });
    await product.click();
    await page.locator('[data-testid="self-order-add-to-cart"]').click();
    await page.locator('[data-testid="self-order-review-button"]').click();
    await expect(page.locator('[data-testid="self-order-estimated-total"]')).toBeVisible({ timeout: 15000 });

    await context.setOffline(true);
    await page.evaluate(() => window.dispatchEvent(new Event('offline')));
    await expect(page.locator('[data-testid="self-order-offline-banner"]')).toBeVisible();
    await expect(page.locator('[data-testid="self-order-submit"]')).toBeDisabled();

    await context.setOffline(false);
    await page.evaluate(() => window.dispatchEvent(new Event('online')));
    await expect(page.locator('[data-testid="self-order-offline-banner"]')).toBeHidden();
    await expect(page.locator('[data-testid="self-order-submit"]')).toBeEnabled();

    cleanupSelfOrder(seed.table_id);
  });
});
