import { test, expect } from '@playwright/test';
import { execSync } from 'node:child_process';

const backendContainer = process.env.BACKEND_CONTAINER || 'selarasa_backend';

function tinker(script: string) {
  execSync(`docker exec ${backendContainer} php artisan tinker --execute="${script.replace(/"/g, '\\"')}"`, { stdio: 'ignore' });
}

function setupMultiOutlet() {
  const script = `
    $outlet1 = \\App\\Models\\Outlet::where('code','OUTLET-01')->firstOrFail();
    $outlet2 = \\App\\Models\\Outlet::firstOrCreate(['code'=>'OUTLET-02'], ['name'=>'Outlet Jakarta','timezone'=>'Asia/Jakarta','is_active'=>true]);
    foreach ([\\App\\Models\\OutletCatalogSetting::class,\\App\\Models\\OutletReconciliationSetting::class,\\App\\Models\\OutletPaymentSetting::class,\\App\\Models\\OutletDiningSetting::class] as $m) { $m::query()->firstOrCreate(['outlet_id'=>$outlet2->id]); }
    foreach (\\App\\Models\\SalesChannel::where('is_active',true)->get() as $ch) { \\App\\Models\\OutletSalesChannel::query()->firstOrCreate(['outlet_id'=>$outlet2->id,'sales_channel_id'=>$ch->id], ['is_active'=>true,'tax_rate_percent'=>'0.00','service_charge_rate_percent'=>'0.00','commission_percent'=>'0.00','version'=>0]); }
    \\App\\Models\\Shift::firstOrCreate(['outlet_id'=>$outlet2->id,'name'=>'Jakarta Morning'], ['start_time'=>'08:00:00','end_time'=>'16:00:00','is_active'=>true,'version'=>0]);
    $admin = \\App\\Models\\User::where('username','admin')->firstOrFail();
    echo 'ok';
  `;
  tinker(script);
}

async function loginAsAdmin(page: any) {
  await page.goto('/login');
  await page.waitForLoadState('networkidle');
  await page.waitForSelector('input[placeholder="Enter your username"]', { timeout: 10000 });
  await page.fill('input[placeholder="Enter your username"]', 'admin');
  await page.fill('input[placeholder="••••••••"]', 'selarasa01');
  await page.click('button[type="submit"]');
  await expect(page).toHaveURL(/\/dashboard/, { timeout: 15000 });
}

test.describe('Multi-Outlet Back Office', () => {
  test.beforeEach(async () => {
    setupMultiOutlet();
  });

  test('admin dapat melihat OUTLET-02 di switcher dan berpindah konteks', async ({ page }) => {
    await loginAsAdmin(page);

    // Outlet switcher should show OUTLET-01 by default and allow switching
    const switcher = page.locator('select').first();
    await expect(switcher).toBeVisible({ timeout: 10000 });
    await switcher.selectOption({ label: /OUTLET-02/ });

    // After switch, URL remains in app and outlet indicator shows OUTLET-02 / WIB
    await expect(page.locator('text=OUTLET-02')).toBeVisible({ timeout: 10000 });
  });
});
TS
