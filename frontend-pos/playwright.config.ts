import { defineConfig, devices } from '@playwright/test';

const isCI = !!process.env.CI;

// Env overrides let the suite run against an already-running stack on any
// host/port (a dev machine may already use 5173 for another app).
const baseURL =
  process.env.PLAYWRIGHT_BASE_URL ?? (isCI ? 'http://127.0.0.1:5173' : 'http://selarasa:5173');
const apiURL =
  process.env.PLAYWRIGHT_API_URL ?? (isCI ? 'http://127.0.0.1:8001/api/v1' : 'http://selarasa:8001/api/v1');
const browserPath = process.env.PLAYWRIGHT_BROWSER_PATH ?? (isCI ? null : '/usr/bin/brave');

const server = new URL(baseURL);
const listenHost = ['127.0.0.1', 'localhost'].includes(server.hostname) ? server.hostname : '0.0.0.0';
const port = server.port || '5173';
// Service workers require a secure context. CI uses 127.0.0.1 (secure);
// local E2E uses the selarasa host alias, so Brave/Chromium needs this flag.
const localSecureOriginArgs =
  browserPath !== null && !['127.0.0.1', 'localhost'].includes(server.hostname)
    ? [`--unsafely-treat-insecure-origin-as-secure=${server.origin}`]
    : [];

export default defineConfig({
  testDir: './e2e',
  fullyParallel: true,
  retries: 0,
  workers: 1,
  reporter: 'html',

  use: {
    baseURL,
    trace: 'on-first-retry',
  },

  projects: [
    {
      name: browserPath === null ? 'chromium' : 'brave',
      use: {
        ...devices['Desktop Chrome'],
        launchOptions:
          browserPath === null
            ? {}
            : { executablePath: browserPath, args: localSecureOriginArgs },
      },
    },
  ],

  webServer: {
    command: `npm run dev -- --host ${listenHost} --port ${port}`,
    url: baseURL,
    reuseExistingServer: process.env.PLAYWRIGHT_REUSE_SERVER === '1' || !isCI,
    timeout: 120 * 1000,
    env: {
      VITE_API_BASE_URL: apiURL,
    },
  },
});
