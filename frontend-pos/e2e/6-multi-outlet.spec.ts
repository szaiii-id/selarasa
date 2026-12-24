// e2e/6-multi-outlet.spec.ts
import { test, expect, type Page } from '@playwright/test';
import { execSync } from 'child_process';

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

function setupMultiOutlet() {
  const script = `
$outlet1 = \\App\\Models\\Outlet::where('code','OUTLET-01')->firstOrFail();
$outlet2 = \\App\\Models\\Outlet::firstOrCreate(['code'=>'OUTLET-02'], ['name'=>'Outlet Jakarta','timezone'=>'Asia/Jakarta','is_active'=>true]);
foreach ([\\App\\Models\\OutletCatalogSetting::class,\\App\\Models\\OutletReconciliationSetting::class,\\App\\Models\\OutletPaymentSetting::class,\\App\\Models\\OutletDiningSetting::class] as $m) { $m::query()->firstOrCreate(['outlet_id'=>$outlet2->id]); }
foreach (\\App\\Models\\SalesChannel::where('is_active',true)->get() as $ch) { \\App\\Models\\OutletSalesChannel::query()->firstOrCreate(['outlet_id'=>$outlet2->id,'sales_channel_id'=>$ch->id], ['is_active'=>true,'tax_rate_percent'=>'0.00','service_charge_rate_percent'=>'0.00','commission_percent'=>'0.00','version'=>0]); }
\\App\\Models\\Shift::firstOrCreate(['outlet_id'=>$outlet2->id,'name'=>'Jakarta Morning'], ['start_time'=>'08:00:00','end_time'=>'16:00:00','is_active'=>true,'version'=>0]);
$cashier = \\App\\Models\\User::where('username','cashier')->firstOrFail();
$only1 = \\App\\Models\\User::where('username','cashier_only1')->first();
if (!$only1) { $only1 = \\App\\Models\\User::factory()->create(['name'=>'Cashier Only 1','username'=>'cashier_only1','role'=>'cashier','is_active'=>true,'password'=>\\Illuminate\\Support\\Facades\\Hash::make('selarasa01'),'pin_code'=>\\Illuminate\\Support\\Facades\\Hash::make('123456')]); }
\\App\\Models\\UserOutlet::query()->updateOrCreate(['user_id'=>$cashier->id,'outlet_id'=>$outlet1->id],['is_primary'=>true]);
\\App\\Models\\UserOutlet::query()->updateOrCreate(['user_id'=>$cashier->id,'outlet_id'=>$outlet2->id],['is_primary'=>false]);
\\App\\Models\\UserOutlet::query()->where('user_id',$only1->id)->delete();
\\App\\Models\\UserOutlet::query()->updateOrCreate(['user_id'=>$only1->id,'outlet_id'=>$outlet1->id],['is_primary'=>true]);
\\App\\Models\\CashierShift::query()->where('status','open')->update(['status'=>'closed','ended_at'=>now()]);
echo 'ok';
`;
  const output = execSync(`docker exec -i ${backendContainer} sh -lc 'cd /app && php artisan tinker --execute="$(cat)"'`, { input: script });
  if (!String(output).includes('ok')) {
    throw new Error('setupMultiOutlet failed: ' + output);
  }
}

async function loginAs(page: Page, username: string = 'cashier') {
  await page.context().clearCookies();
  await page.goto('/login');
  await page.waitForLoadState('networkidle');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 15000 });
  await page.fill('input[placeholder="Enter your username"]', username);
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');
  await page.waitForURL(/\/(home|shift\/open)/, { timeout: 15000 });
}

async function enterPin(page: Page, pin: string = '123456') {
  for (const digit of pin) {
    await page.click(`[data-testid="pin-pad"] button:has-text("${digit}")`);
  }
}

test.describe('Multi-Outlet POS', () => {
  test.beforeEach(async () => {
    setupMultiOutlet();
  });

  test('kasir memilih OUTLET-02, melihat shift OUTLET-02 saja, dan membuka shift dengan badge cabang', async ({ page }) => {
    await loginAs(page, 'cashier');

    // Outlet picker harus tampil
    await expect(page.locator('#shift-outlet')).toBeVisible({ timeout: 10000 });

    // Pilih OUTLET-02
    await page.selectOption('#shift-outlet', 'OUTLET-02 — Outlet Jakarta');

    // Hanya shift Jakarta Morning yang muncul
    await expect(page.locator('button:has-text("Jakarta Morning")')).toBeVisible({ timeout: 10000 });
    await expect(page.locator('button:has-text("Morning Shift")')).toHaveCount(0);

    await page.click('button:has-text("Jakarta Morning")');
    await page.locator('input[inputmode="numeric"]').fill('500000');
    await page.click('button:has-text("Continue")');
    await expect(page.locator('text=Verify your shift details')).toBeVisible();
    await enterPin(page, '123456');
    await page.click('button:has-text("Start Shift Now")');

    await page.waitForURL(/\/home/, { timeout: 20000 });
    await expect(page.locator('text=OUTLET-02')).toBeVisible({ timeout: 10000 });
  });
});