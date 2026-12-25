# SelaRasa POS (`frontend-pos`)

SPA Vue 3 + TypeScript untuk kasir: shift, katalog per channel, checkout, Open Bill/split bill, dan QRIS dinamis/manual. Lihat [`README.md`](../README.md) di root untuk gambaran lengkap aplikasi, role, modul, dan glossary; arsitektur ada di [`docs/architecture.md`](../docs/architecture.md).

## Menjalankan

Prasyarat Node.js `^22.18.0 || >=24.12.0`. Dari root repository, `docker compose up -d` menjalankan POS di `http://selarasa:5173` beserta backend dan database.

```bash
cd frontend-pos
npm install
npm run dev      # Vite dev server
npm run lint     # read-only gate: oxlint + eslint (termasuk frontend-shared)
npx vitest run   # unit test
npm run build    # vue-tsc type-check + vite build
```

## E2E

Butuh full Docker stack berjalan dan ter-seed:

```bash
PLAYWRIGHT_REUSE_SERVER=1 npx playwright test
# satu spec: npx playwright test e2e/2-shift.spec.ts
```

Konfigurasi Playwright membaca `PLAYWRIGHT_BASE_URL`, `PLAYWRIGHT_API_URL`, dan `PLAYWRIGHT_BROWSER_PATH` (default lokal memakai Brave; CI memakai Chromium headless).
