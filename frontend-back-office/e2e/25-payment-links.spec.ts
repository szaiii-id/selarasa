import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

const tinker = (script: string): string => {
  try {
    return execSync(
      `docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`,
      { input: script, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] },
    ).trim();
  } catch (error) {
    const failure = error as { stderr?: string; stdout?: string };
    throw new Error(`tinker failed: ${failure.stderr ?? ''} ${failure.stdout ?? ''}`);
  }
};

function seedPaymentLink(): { id: number; order_number: string; customer_label: string } {
  const suffix = uniqueSuffix();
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
        'customer_label' => 'E2E Link ${suffix}',
        'fulfillment_mode' => 'preorder',
        'suppress_kds' => true,
      ],
      $admin,
    );
    echo json_encode([
      'id' => (int) $result['link']->id,
      'order_number' => $result['link']->order->order_number,
      'customer_label' => (string) $result['link']->customer_label,
    ]);
  `);
  const lines = output.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
  return JSON.parse(lines[lines.length - 1] ?? '{}') as {
    id: number;
    order_number: string;
    customer_label: string;
  };
}

test.describe('Finance payment links (Back Office)', () => {
  test.afterEach(() => {
    clearBackendCache();
  });

  test('admin sees the finance menu, lists remote links, opens detail and cancels', async ({
    page,
  }) => {
    const seed = seedPaymentLink();

    await loginAs(page, 'admin');
    await expect(page.getByRole('link', { name: 'Link Pembayaran' })).toBeVisible();

    await page.goto('/finance/payment-links', { waitUntil: 'networkidle' });
    await expect(page.locator('[data-testid="payment-links-page"]')).toBeVisible();
    await expect(page.locator('[data-testid="create-payment-link-btn"]')).toBeVisible();
    await expect(page.locator('[data-testid="channel-status-va"]')).toBeVisible();

    const row = page.locator(`[data-testid="payment-link-row-${seed.id}"]`);
    await expect(row).toBeVisible({ timeout: 15000 });
    await expect(row).toContainText(seed.customer_label);
    await expect(row).toContainText(seed.order_number);

    await page.locator(`[data-testid="link-detail-${seed.id}"]`).click();
    const detail = page.locator('[data-testid="link-detail-modal"]');
    await expect(detail).toBeVisible();
    await expect(detail).toContainText(seed.order_number);

    await page.locator('[data-testid="cancel-link-detail-btn"]').click();
    await expect(detail).toContainText('Dibatalkan', { timeout: 15000 });
  });
});
