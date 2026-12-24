import { expect, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';

export const DEMO_PASSWORD = 'selarasa01';

/**
 * Login ke Back Office dengan akun demo (admin/manager/inventory/cashier).
 * Menggantikan salinan helper login di tiap spec untuk spec baru.
 */
export async function loginAs(
  page: Page,
  username: string,
  password: string = DEMO_PASSWORD,
): Promise<void> {
  await page.context().clearCookies();

  // Clearing cookies can make an in-flight request from the previous page
  // return 401, whose interceptor calls window.location.replace('/login')
  // while goto() is still navigating. Retry the aborted navigation.
  for (let attempt = 1; ; attempt += 1) {
    try {
      await page.goto('/login', { waitUntil: 'networkidle', timeout: 30000 });
      break;
    } catch (error) {
      if (attempt >= 3) throw error;
      await page.waitForLoadState('domcontentloaded').catch(() => undefined);
    }
  }

  const usernameInput = page.locator('input[placeholder="Enter your username"]');
  await expect(usernameInput).toBeVisible({ timeout: 15000 });
  await usernameInput.fill(username);
  await page.fill('input[placeholder="••••••••"]', password);

  await Promise.all([
    page.waitForURL(/\/dashboard/, { timeout: 20000 }),
    page.click('button[type="submit"]'),
  ]);
  await page.waitForLoadState('networkidle');
}

/**
 * Membersihkan cache backend (rate limiter) di antara test, sama seperti
 * spec lama. Kegagalan diabaikan agar tidak menggagalkan test.
 */
export function clearBackendCache(): void {
  try {
    const containerName = process.env.BACKEND_CONTAINER || 'selarasa_backend';
    execSync(`docker exec ${containerName} php artisan cache:clear`, { stdio: 'ignore' });
  } catch {
    // Ignore cache clear errors
  }
}

/**
 * Sufiks unik per pemanggilan agar data test tidak bentrok dengan sisa run
 * sebelumnya maupun test lain yang berjalan paralel.
 */
export function uniqueSuffix(): string {
  const time = Date.now().toString(36).slice(-5);
  const rand = Math.floor(Math.random() * 1296)
    .toString(36)
    .padStart(2, '0');
  return `${time}${rand}`.toUpperCase();
}
