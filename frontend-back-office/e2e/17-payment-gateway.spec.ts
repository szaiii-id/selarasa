import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';
import { clearBackendCache, loginAs, uniqueSuffix } from './helpers/session';

/**
 * Spec 17 - Payment Gateway Phase 3 (PRD-SR-PAY-003).
 *
 * Seed deterministik via tinker: satu intent captured_unsettled dengan
 * refund manual_required, lalu verifikasi antrean BO, resolve manual,
 * resolve unsettled, laporan dua perspektif, dan RBAC manager.
 */

const RUN = uniqueSuffix();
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

interface Seed {
  intent_uuid: string;
  refund_uuid: string;
  merchant_order_id: string;
  batch_file: string;
}

const seedPaymentGateway = (): Seed => {
  const run = uniqueSuffix();
  const output = tinker(`
    $outlet = \\App\\Models\\Outlet::where('code', config('outlet.default_code'))->firstOrFail();
    $admin = \\App\\Models\\User::where('username', 'admin')->firstOrFail();
    $cashier = \\App\\Models\\User::firstOrCreate(
      ['username' => 'e2e_pay_cashier'],
      [
        'name' => 'E2E Payment Cashier',
        'password' => \\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),
        'pin_code' => \\Illuminate\\Support\\Facades\\Hash::make('123456'),
        'role' => 'cashier',
        'is_active' => true,
      ],
    );
    \\App\\Models\\UserOutlet::query()->firstOrCreate(
      ['user_id' => $cashier->id, 'outlet_id' => $outlet->id],
      ['is_primary' => true],
    );
    $shift = \\App\\Models\\Shift::firstOrCreate(
      ['outlet_id' => $outlet->id, 'name' => 'E2E Payment Gateway'],
      ['start_time' => '00:00:00', 'end_time' => '23:59:59', 'is_active' => true, 'version' => 0],
    );
    $cashierShift = \\App\\Models\\CashierShift::query()
      ->where('user_id', $cashier->id)
      ->where('status', 'open')
      ->orderByDesc('id')
      ->first();
    if (! $cashierShift) {
      $cashierShift = \\App\\Models\\CashierShift::create([
        'outlet_id' => $outlet->id,
        'user_id' => $cashier->id,
        'shift_id' => $shift->id,
        'opening_balance' => '0.00',
        'status' => 'open',
        'started_at' => now(),
      ]);
    }

    $uuid = (string) \\Illuminate\\Support\\Str::uuid();
    $merchant = 'SR-E2E-PAY-${run}';
    $intent = \\App\\Models\\PaymentIntent::create([
      'uuid' => $uuid,
      'outlet_id' => $outlet->id,
      'cashier_shift_id' => $cashierShift->id,
      'created_by_user_id' => $cashier->id,
      'source_type' => 'direct_checkout',
      'provider' => 'sandbox',
      'credential_profile_key' => 'sandbox_default',
      'payment_method' => 'qris',
      'merchant_order_id' => $merchant,
      'external_payment_id' => 'EXT-E2E-${run}',
      'qr_string' => 'SECRET-QR-E2E-DO-NOT-LEAK',
      'qr_image_url' => null,
      'amount' => '55000.00',
      'captured_amount' => '54000.00',
      'snapshot_version' => 1,
      'pricing_snapshot' => ['snapshot_version' => 1, 'pricing' => []],
      'cart_snapshot' => ['items' => []],
      'idempotency_key' => $uuid,
      'request_fingerprint' => hash('sha256', $uuid),
      'status' => 'captured_unsettled',
      'unsettled_reason' => 'amount_mismatch',
      'unsettled_detail' => 'E2E nominal mismatch',
      'settled_after_shift_close' => false,
      'version' => 0,
      'expires_at' => now()->addMinutes(5),
      'captured_at' => now(),
    ]);

    $refundUuid = (string) \\Illuminate\\Support\\Str::uuid();
    $refund = \\App\\Models\\PaymentRefund::create([
      'uuid' => $refundUuid,
      'outlet_id' => $outlet->id,
      'payment_intent_id' => $intent->id,
      'order_id' => null,
      'provider' => 'sandbox',
      'refund_type' => 'full',
      'amount' => '54000.00',
      'reason' => 'E2E manual refund',
      'status' => 'manual_refund_required',
      'resolution_mode' => null,
      'refund_key' => 'RF-E2E-${run}',
      'idempotency_key' => (string) \\Illuminate\\Support\\Str::uuid(),
      'request_fingerprint' => hash('sha256', 'refund-${run}'),
      'requested_by_user_id' => $admin->id,
      'failure_code' => 'manual_fallback',
      'created_at' => now(),
      'updated_at' => now(),
    ]);

    $batch = \\App\\Models\\PaymentSettlementBatch::create([
      'outlet_id' => $outlet->id,
      'provider' => 'sandbox',
      'settlement_date' => now()->toDateString(),
      'source_filename' => 'e2e-payout-${run}.csv',
      'file_sha256' => hash('sha256', 'e2e-batch-${run}'),
      'provider_gross_total' => '54000.00',
      'provider_mdr_total' => '378.00',
      'provider_net_total' => '53622.00',
      'matched_count' => 0,
      'mismatch_count' => 1,
      'uploaded_by_user_id' => $admin->id,
    ]);
    \\App\\Models\\PaymentSettlementLine::create([
      'batch_id' => $batch->id,
      'merchant_order_id' => $merchant,
      'external_payment_id' => 'EXT-E2E-${run}',
      'payment_intent_id' => $intent->id,
      'provider_gross_amount' => '54000.00',
      'provider_mdr_amount' => '378.00',
      'provider_net_amount' => '53622.00',
      'match_status' => 'amount_mismatch',
    ]);

    echo json_encode([
      'intent_uuid' => $intent->uuid,
      'refund_uuid' => $refund->uuid,
      'merchant_order_id' => $merchant,
      'batch_file' => $batch->source_filename,
    ]);
  `);

  const lines = output.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
  return JSON.parse(lines[lines.length - 1] ?? '{}') as Seed;
};

test.describe('Payment Gateway Back Office', () => {
  test.afterEach(() => {
    clearBackendCache();
  });

  test('admin menyelesaikan refund manual, resolve captured_unsettled, dan melihat laporan dua perspektif', async ({ page }) => {
    const seed = seedPaymentGateway();

    await loginAs(page, 'admin');
    await expect(page.getByRole('link', { name: 'Pembayaran', exact: true })).toBeVisible();

    await page.goto('/payments', { waitUntil: 'networkidle' });
    const row = page.locator(`[data-testid="intent-row-${seed.intent_uuid}"]`);
    await expect(row).toBeVisible({ timeout: 15000 });
    await expect(row).toContainText('Beda nominal');
    await expect(row).toContainText('Unsettled');

    await page.locator(`[data-testid="intent-detail-${seed.intent_uuid}"]`).click();
    const detail = page.locator('[data-testid="intent-detail-panel"]');
    await expect(detail).toBeVisible();
    await expect(detail).not.toContainText('SECRET-QR-E2E-DO-NOT-LEAK');
    await expect(detail).toContainText('captured_unsettled');

    // Resolve manual refund from the detail history.
    await page.locator(`[data-testid="detail-manual-${seed.refund_uuid}"]`).click();
    await page.locator('#manual-refund-reference').fill(`MTR-E2E-${RUN}`);
    await page.locator('#manual-refund-note').fill('Refund selesai via dashboard Midtrans');
    await page.locator('[data-testid="resolve-manual-form"]').getByRole('button', { name: 'Simpan Resolusi Manual' }).click();

    await expect(detail).toContainText('succeeded');
    await expect(detail).toContainText('manual');

    // With full refund succeeded, resolve unsettled without a manual note.
    await expect(page.locator('[data-testid="resolve-unsettled-form"]')).toBeVisible({ timeout: 15000 });
    await page.locator('[data-testid="resolve-unsettled-form"]').getByRole('button', { name: 'Selesaikan Unsettled' }).click();
    await expect(page.locator('[data-testid="resolve-unsettled-form"]')).toHaveCount(0, { timeout: 15000 });
    await expect(page.locator(`[data-testid="intent-row-${seed.intent_uuid}"]`)).toContainText('Unsettled selesai');

    // MDR and settlement tabs are accessible and show seeded data.
    await page.locator('[data-tab="mdr"]').click();
    await expect(page.locator('[data-testid="mdr-rates-panel"]')).toBeVisible();
    await expect(page.locator('[data-testid="mdr-create-toggle"]')).toBeVisible();

    await page.locator('[data-tab="settlement"]').click();
    await expect(page.locator('[data-testid="settlement-import-form"]')).toBeVisible();
    await expect(page.getByText(seed.batch_file)).toBeVisible({ timeout: 15000 });

    // Reports show both payment perspectives side by side.
    await page.goto('/reports', { waitUntil: 'networkidle' });
    await expect(page.locator('[data-testid="payment-perspectives"]')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('[data-testid="order-revenue-view"]')).toBeVisible();
    await expect(page.locator('[data-testid="gateway-cashflow-view"]')).toBeVisible();
    await expect(page.locator('[data-testid="order-revenue-view"]')).toContainText('Net tertagih');
    await expect(page.locator('[data-testid="gateway-cashflow-view"]')).toContainText('Dana unsettled ditahan');
  });

  test('manager hanya membaca halaman pembayaran dan pengaturan gateway', async ({ page }) => {
    const seed = seedPaymentGateway();

    await loginAs(page, 'manager');
    await page.goto('/payments', { waitUntil: 'networkidle' });

    const row = page.locator(`[data-testid="intent-row-${seed.intent_uuid}"]`);
    await expect(row).toBeVisible({ timeout: 15000 });
    await page.locator(`[data-testid="intent-detail-${seed.intent_uuid}"]`).click();

    const detail = page.locator('[data-testid="intent-detail-panel"]');
    await expect(detail).toBeVisible();
    await expect(page.locator('[data-testid="refund-request-form"]')).toHaveCount(0);
    await expect(page.locator(`[data-testid="detail-manual-${seed.refund_uuid}"]`)).toHaveCount(0);
    await expect(page.locator('[data-testid="resolve-unsettled-form"]')).toHaveCount(0);

    await page.locator('[data-tab="refunds"]').click();
    await expect(page.locator('[data-testid="refunds-panel"]')).toBeVisible();
    await expect(page.locator(`[data-testid="refund-manual-${seed.refund_uuid}"]`)).toHaveCount(0);

    await page.locator('[data-tab="mdr"]').click();
    await expect(page.locator('[data-testid="mdr-create-toggle"]')).toHaveCount(0);

    await page.locator('[data-tab="settlement"]').click();
    await expect(page.locator('[data-testid="settlement-import-form"]')).toHaveCount(0);

    await page.goto('/settings/outlet?tab=pembayaran', { waitUntil: 'networkidle' });
    const paymentForm = page.locator('[data-testid="payment-settings-form"]');
    await expect(paymentForm).toBeVisible();
    await expect(paymentForm.locator('#payment-gateway-enabled')).toBeDisabled();
    await expect(paymentForm.locator('#payment-gateway-provider')).toBeDisabled();
    await expect(paymentForm.locator('#payment-credential-profile-key')).toBeDisabled();
    await expect(paymentForm.locator('#payment-qris-mode')).toBeDisabled();
    await expect(paymentForm.locator('#payment-qris-expiry-seconds')).toBeDisabled();
    await expect(paymentForm.getByRole('button', { name: 'Simpan Pengaturan' })).toHaveCount(0);
  });
});
