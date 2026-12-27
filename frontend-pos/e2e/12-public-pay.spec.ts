import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string =>
  execSync(
    `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
    { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
  ).trim();

function seedPublicLink(): { token: string; order_number: string; amount: string } {
  const output = tinker(`
    config()->set('payments.channels.va_enabled', true);
    config()->set('payments.channels.ewallet_enabled', true);
    config()->set('payments.channels.card_3ds_enabled', true);
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $channel = \\App\\Models\\OutletSalesChannel::query()
      ->where('outlet_id', $outlet->id)
      ->where('is_active', true)
      ->orderBy('id')
      ->firstOrFail();
    $variantId = \\Illuminate\\Support\\Facades\\DB::table('product_variants as v')
      ->join('products as p', 'p.id', '=', 'v.product_id')
      ->where('p.sku', 'PRD-DEMO-TEH')
      ->value('v.id');
    if ($variantId === null) {
      $variantId = \\Illuminate\\Support\\Facades\\DB::table('variant_recipes')
        ->orderBy('product_variant_id')
        ->value('product_variant_id');
    }
    if ($variantId === null) {
      $variantId = \\App\\Models\\ProductVariant::query()->value('id');
    }
    $result = app(\\App\\Services\\Payment\\PaymentLinkService::class)->create(
      (int) $outlet->id,
      [
        'idempotency_key' => (string) \\Illuminate\\Support\\Str::uuid(),
        'sales_channel_id' => (int) $channel->sales_channel_id,
        'items' => [['variant_id' => (int) $variantId, 'quantity' => 1]],
        'allowed_channels' => ['va', 'ewallet'],
        'customer_label' => 'E2E Public Pay',
        'fulfillment_mode' => 'preorder',
        'suppress_kds' => true,
      ],
      $admin,
    );
    echo json_encode([
      'token' => $result['token'],
      'order_number' => $result['link']->order->order_number,
      'amount' => (string) $result['link']->amount,
    ]);
  `);
  const lines = output.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
  return JSON.parse(lines[lines.length - 1] ?? '{}') as {
    token: string;
    order_number: string;
    amount: string;
  };
}

test.describe('Public payment link page (POS)', () => {
  test('opens /pay/:token without staff login and renders the billing page', async ({
    page,
    context,
  }) => {
    const seed = seedPublicLink();
    await context.clearCookies();
    await page.evaluate(() => window.localStorage.clear()).catch(() => undefined);

    await page.goto(`/pay/${seed.token}`, { waitUntil: 'networkidle' });

    await expect(page).toHaveURL(new RegExp(`/pay/${seed.token}$`));
    await expect(page.locator('[data-testid="public-pay-page"]')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('[data-testid="pay-amount"]')).toBeVisible();
    await expect(page.getByText(seed.order_number)).toBeVisible();
    await expect(page.locator('[data-testid="link-status-badge"]')).toContainText('Aktif');
    await expect(page.locator('[data-testid="pay-channel-picker"]')).toBeVisible();
  });

  test('shows an explicit unavailable state for an invalid token', async ({ page }) => {
    await page.goto('/pay/token-yang-tidak-ada', { waitUntil: 'networkidle' });

    await expect(page.locator('[data-testid="public-pay-page"]')).toBeVisible();
    await expect(page.locator('[data-testid="public-pay-error"]')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('[data-testid="public-pay-error"]')).toContainText('tidak ditemukan');
  });
});
