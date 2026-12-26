# AGENTS.md

SelaRasa is a restaurant POS + back-office system: one Laravel API and two Vue SPAs, all in one repo with no workspace tooling. Always `cd` into the app directory before running its commands.

## Layout

| Directory | What it is |
|---|---|
| `backend/` | Laravel 13 API (PHP 8.3+, Octane/FrankenPHP, PostgreSQL, Pest) |
| `frontend-pos/` | Vue 3 + TS SPA for cashiers |
| `frontend-back-office/` | Vue 3 + TS SPA for admin / manager / inventory roles |

`docker-compose.yml` at the root runs everything: backend `:8000`, POS `:5173`, back office `:5174`, Postgres `:5432`, PgBouncer `:6432`, Redis. Compose reads a root `.env` (not committed) with `PROJECT_NAME`, `DB_*`, `REDIS_PASSWORD`. The backend container entrypoint runs `migrate --force` and seeds `UserSeeder` on every start.

## Commands

### Backend (`backend/`)

- `composer test` = `php artisan config:clear` + `php artisan test` (Pest).
- Single file: `./vendor/bin/pest tests/Feature/Api/V1/BackOffice/UserControllerTest.php`; single test: `php artisan test --filter=<name>`.
- Format with `vendor/bin/pint` (no `pint.json`; defaults apply).
- Tests need PostgreSQL: `phpunit.xml` hard-codes `DB_HOST=selarasa_db` (the Docker service name), so `php artisan test` on the host fails unless you override `DB_HOST` or run inside the `backend_test` compose service. `.env.testing` targets PgBouncer on `6432`.

### Frontends (`frontend-pos/`, `frontend-back-office/`) — identical scripts

- `npm run dev`, `npm run build` (runs `vue-tsc` type-check and Vite build in parallel).
- `npm run lint` is the read-only gate: oxlint (`--deny-warnings`) then eslint (`--max-warnings=0`) over the app and `frontend-shared/src`, with no `--fix` and no `--cache`. `npm run lint:fix` runs the auto-fixing variants (`--fix`). Both frontend CI workflows run `npm run lint` before Vitest/build.
- `npm test` is Vitest in **watch mode**; use `npx vitest run` for one-shot, `npx vitest run <path>` for one file, `npm run test:coverage` for coverage.
- `npm run test:e2e` is Playwright, headed. It needs the full Docker stack up and seeded. It clears backend cache via `docker exec selarasa_backend ...` (CI sets `BACKEND_CONTAINER`). Locally it launches Brave from `/usr/bin/brave`; CI uses Chromium.
- Node engine: `^22.18.0 || >=24.12.0`.

## Backend architecture & quirks

- All API routes are versioned under `/api/v1` in `routes/api.php`, split into shared auth, `/backoffice/*` (admin, manager, inventory) and `/pos/*` (admin, manager, cashier). Access uses the `role:` and `active` middleware aliases registered in `bootstrap/app.php`.
- Layering is Controller -> Service -> Repository. Repositories implement interfaces in `app/Contracts/Repositories` and are bound in `app/Providers/RepositoryServiceProvider.php`; register new bindings there.
- Auth is Sanctum **SPA cookie** auth (`statefulApi()`), not bearer tokens. Clients fetch `/sanctum/csrf-cookie` first; `src/api/authApi.ts` derives that URL by stripping `/api/v1` from `VITE_API_BASE_URL`.
- Rate limiters live in `AppServiceProvider`: `auth-strict` (5/min per username+IP, plus 30/min per IP), `api` (60/min), `pos-catalog` & `catalog-preview` (120/min), `report-export` (10/min), and `pin-verification` (conditional dual cap: 5/min per actor+target supervisor, 10/min per actor). They are active in tests; auth tests call `RateLimiter::clear(...)` in `beforeEach`, so do the same for new ones.
- `routes/api_testing.php` duplicates the API surface without throttling for k6; it is mounted at `/api-test/v1` only outside production (`bootstrap/app.php`). When adding an endpoint, update both route files.
- Model observers (`User`, `Shift`, `RawMaterialCategory`) are registered in `AppServiceProvider`.

## Scope Pengaturan Outlet (satu halaman, empat tabel terpisah)

- Semua pengaturan operasional outlet ada di halaman BO `/settings/outlet?tab=katalog|rekonsiliasi|pembayaran|dining`. Halaman lama (`/catalog/recipes`, `/shifts`, `/dining`) hanya menyediakan link pintas.
- `outlet_catalog_settings` → target food cost (`GET/PUT /backoffice/catalog/settings`) di tab `katalog`; chip target di `/catalog/recipes` hanya info + link ke tab tersebut.
- `outlet_reconciliation_settings` → kebijakan blind close & ambang variance/approval kas keluar (`GET/PUT /backoffice/cashier-shifts/reconciliation-settings`) di tab `rekonsiliasi`.
- `outlet_payment_settings` → metode bayar aktif, pembulatan tunai, aturan referensi & batas split (`GET/PUT /backoffice/payments/settings`) di tab `pembayaran`.
- `outlet_dining_settings` → kebijakan Open Bill saja: `enforce_stock_soft_check`, `require_pin_for_reprint`, `allow_hold_without_table` (`GET/PUT /backoffice/dining/settings`) di tab `dining`.
- `outlet_sales_channels` (pajak, service charge, komisi, tax-inclusive) tetap di `/catalog/sales-channels`; profil `/outlets` tetap di Outlet Management — keduanya hanya catatan/link di tab `katalog`, bukan form di halaman ini.
- RBAC halaman: `admin` editable, `manager` read-only, `inventory` tidak punya akses route/tab. Outlet nonaktif memaksa semua form read-only (`409 outlet_inactive` dari backend). Form di-remount per outlet lewat `:key="activeOutletId"` dan tab disinkronkan ke query kanonik `?tab=...`.

## Laporan Operasional Inventory (`PRD-SR-REP-002` v1.0)

- UI BO `/reports/inventory?tab=ringkasan|opname|waste|kartu-stok` (`?raw_material_id=` untuk Kartu Stok), sidebar terpisah **Laporan Inventory** untuk `admin`/`manager`/`inventory`; `/reports` finansial tetap `admin`/`manager` saja. Container laporan di-remount via `:key="activeOutletId"`; tab aktif dipertahankan saat ganti cabang. `MovementIndex` menyediakan link pintas ke `/reports/inventory`.
- API `/api/v1/backoffice/reports/inventory/{summary,adjustments,waste,stock-card,export}` (role `admin,manager,inventory`, `cashier` 403). `export` route terpisah memakai throttle `report-export` 10/menit; `routes/api_testing.php` mencerminkan route tanpa throttle. Semua query memakai `outlet_id` eksplisit dari `OutletContext` + range UTC half-open `ReportDateRangeResolver` (maks. 92 hari); opening balance `SUM(qty_delta)` (kolom NOT NULL).
- Proyeksi RBAC server-side terpisah (`InventoryReportProjector`): `admin`/`manager` Qty + nilai Rp (`opening_value`, `value_delta`, `closing_value`, `net_waste_value`); `inventory` Qty-only tanpa key/kolom biaya, `cost_source`, WAC, nilai, atau `unvalued_*`. Jangan reuse `StockMovementResource` untuk laporan inventory. Export CSV dibatasi 10.000 baris (`422 export_limit_exceeded`), filename `laporan-inventory-{type}-{outlet_code}-{date_from}_{date_to}.csv`.
- Guard baseline inbound reguler (`InventoryService`): inbound berbiaya ke `stock_qty > 0` yang `needs_cost_baseline=true` (atau WAC ≤ 0) ditolak `409 inventory_target_needs_cost_baseline`; inbound berbiaya ke saldo kosong membentuk baseline dan membersihkan flag; inbound unvalued (`IN`/tanpa biaya) ke stok bernilai non-kosong ditolak `409 inventory_unvalued_into_valued_stock`; inbound unvalued ke saldo kosong menandai `needs_cost_baseline=true`. Semua dicek sebelum menulis movement sehingga rollback atomik.
- Nilai historis hanya dari snapshot `stock_movements` (bukan WAC terkini `outlet_ingredients`). Baris unvalued = `cost_source = 'legacy_unvalued'`, `cost_source IS NULL`, `value_delta IS NULL`, atau `unit_cost_snapshot IS NULL`; agregat semua-unvalued mengembalikan `null` (UI menampilkan `—`/“Belum bernilai”), campuran menyertakan `unvalued_movements_count` + `has_legacy_unvalued` dan banner UI. Reversal di Waste/penjualan di-anchor hanya dalam periode yang sama (`reference_movement_id` + `outlet_id`); Kartu Stok memakai `period_opening_qty`/`period_closing_qty` dan nilai period sebagai header penuh meski `movement_type` difilter.
- Outlet nonaktif: admin boleh GET/export audit read-only (`ResolveOutletContext`), `manager`/`inventory` dengan `X-Outlet-Id` ke outlet nonaktif mendapat `409 outlet_inactive`; fallback non-admin tanpa header memilih assignment aktif lain bila primary nonaktif.
- CORS `config/cors.php` mengekspos `Content-Disposition`; `src/features/reports/utils/csvDownload.ts` mem-parse `filename*`/`filename=` untuk `reportStore` dan `inventoryReportStore`, serta memetakan `422 export_limit_exceeded` dan `429` ke pesan jelas.
- Migrasi indeks laporan: `stock_movements(outlet_id, created_at, id)`, `stock_movements(outlet_id, raw_material_id, created_at, id)`, `stock_movement_requests(outlet_id, created_at, id)`, `stock_movement_requests(outlet_id, raw_material_id, created_at)`; trigger `prevent_stock_movement_mutation` dan data historis tidak diubah.
- Scope multi-outlet repository movement/request dari PR #62 wajib dipertahankan: `StockMovementRepository::getAll()/getCostHistory()`, `StockMovementRequestRepository::getAll()` selalu memfilter `outlet_id` dari `OutletContext`; resource movement/request menyembunyikan seluruh field biaya dari `inventory`.

## Cancel POS vs Force-Cancel BO

- `cancel` di POS: wajib PIN supervisor untuk `cashier` bila bill `fired`/`printed`; sama berlaku untuk void item `fired`, merge bill `printed`, dan reprint bila diaktifkan. `admin`/`manager` tidak memerlukan PIN tambahan.
- `force-cancel` di BO: aksi `admin`/`manager` (tanpa PIN), wajib alasan + `expected_version`.
- Pest feature tests opt into `RefreshDatabase` per file (`uses(RefreshDatabase::class)`); it is not global in `tests/Pest.php`.

## Split Bill Open Bill (`PRD-SR-OBL-002` v1.1)

- Model flat: `open_bill_groups` (satu grup aktif per meja) + `open_bills.split_group_id` NOT NULL; split/merge mempertahankan grup, nested split diperbolehkan, dan anak tetap flat (tanpa parent-child). Merge dari child mengembalikan item ke bill tujuan, mempertahankan grup, dan menutup grup bila tidak ada bill terbuka tersisa.
- POS `POST /api/v1/pos/open-bills/{id}/split` menerima `expected_version`, legacy `item_ids[]` atau `items[{open_bill_item_id, qty?}]`, `reason?`, `approval_username?`, `approval_pin?` + `Idempotency-Key`; response `201 { data: { source_bill, child_bill } }`. Item `fired` utuh memakai transfer lama; qty parsial membelah baris secara append-only (`open_bill_items.status='split'`, `split_from_item_id`, `order_items` clone `status='fired'`, `open_bill_item_materials.release_reason='item_split'`) dengan reservasi proporsional 4 desimal dan sisa (termasuk `0.0001`) dipertahankan di sumber/remainder. Snapshot reservasi `DiningReservationService` mengalikan recipe per-unit dengan quantity baris. Sumber `printed` wajib reason 5–255 dan untuk `cashier` wajib approval supervisor (`pin-verification`); `admin`/`manager` tanpa PIN. Replay key sama mengembalikan child yang sama; payload berubah → `409 idempotency_conflict`.
- `POST /api/v1/pos/open-bills/{id}/equal-split` body `expected_version`, `parts` 2–20, `reason?`, approval PIN untuk printed bill; membuat parent `status='split'` immutable (`equal_split_count`) + share `open_bills` bernominal (`equal_split_parent_bill_id`, `equal_split_index`, `equal_split_allocated_*`). Alokasi integer IDR: `grand_total` dibagi floor lalu sisa Rp1 diberikan ke share terakhir; komponen dialokasikan sama dan `equal_split_allocated_rounding` menyeimbangkan tiap share. Share memblokir add/update/remove/fire/void/merge/move-table/split/equal-split (`409 cannot_modify_equal_split_share`). Cancel share membatalkan seluruh share sebelum ada yang settle; bila ada share settle → `409 equal_split_partially_settled`.
- Share settle (cash atau QRIS per share) menulis `order_items` sintetis non-produk (`is_equal_split_synthetic=true`, `product_id`/`product_variant_id` NULL) + `orders.equal_split_parent_bill_id`; `SALE_OUT` dan release reservasi parent dieksekusi tepat sekali pada share terakhir (event `BILL_SETTLED` share memakai idempotency key null untuk QRIS). Laporan produk/top variant dan BOM mengecualikan baris sintetis, lalu menghitung item parent kanonik sekali setelah semua share settle pada periode order share terakhir. `PaymentIntent` dinamis QRIS mendukung nominal per share dengan fingerprint share.
- `POST /api/v1/pos/open-bills/{id}/move-group` body `expected_group_version`, `expected_bill_version`, `target_dining_table_id`, `reason?` + `Idempotency-Key` memindahkan semua bill terbuka dalam grup; sibling terminal mempertahankan meja historis. Lock order: `cashier_shifts → dining_tables [from,to] ASC → open_bill_groups → seluruh open_bills grup ASC → payment_intents ASC`; replay key sama idempoten. `moveTable` lama tetap ditolak `409 cannot_move_split_bill` selama grup punya >1 bill terbuka. Resource menyertakan `split_group_version`, `is_split_group`, `active_siblings_count`, `sibling_bills`, field share (`is_equal_split_share`, `is_equal_split_parent`, allocated amounts).
- BO `GET /api/v1/backoffice/open-bills` memakai `OpenBillResource::collection` agar ringkasan sibling tersedia; `GET /backoffice/open-bill-events?event_type=BILL_SPLIT_OUT|BILL_SPLIT_IN` memfilter audit split (actor/approver/reason tersimpan). Halaman BO Dining menampilkan filter event split serta badge grup/sibling.
- POS memakai mode `Pilih Item` di `OpenBillPanel` dengan stepper `Qty Split` untuk `quantity > 1`, dialog `Bagi Rata` + preview alokasi + PIN untuk printed bill, tampilan share read-only yang menyembunyikan add/void/merge/re-split, tombol `Pindah Grup`, tab sibling, dan picker multi-bill di `TablesPage` (`table-split-badge`, `table-printed-badge`). Kode error baru dipetakan di `diningError.ts` (`cannot_modify_equal_split_share`, `equal_split_partially_settled`). `PosLayout` tidak membuat stacking context `z-0` pada `<main>` supaya overlay `fixed` tampil di atas sticky topbar. E2E: `frontend-pos/e2e/7-split-bill.spec.ts` dan `frontend-back-office/e2e/16-split-bill-audit.spec.ts`; clear cache backend per test untuk mereset throttle.

## Frontend notes

- Both apps: Vue 3 + TS + Vite 8 + Tailwind 4 + Pinia + vue-router; `@` aliases `src/`, `@shared` aliases `frontend-shared/src/`.
- `frontend-shared/` holds cross-app code (utils, types, composables, identical SFCs). There is no build step: each app compiles it through the alias, and only app-agnostic code belongs there (direction: app → shared). Because it has no own `node_modules`, bare imports inside it resolve through `resolve.dedupe` in each Vite config plus the app tsconfig `paths` entries. Each app's `npm run lint` resolves the shared source directory relative to the app package (no machine-specific paths) and lints `frontend-shared/src` with the same oxlint/eslint rules as the app.
- Folder convention (Hybrid): route entries stay in `src/pages/`, domain code in `src/features/<domain>/<layer>/`, cross-feature code in `src/shared/`. Keep folders ≤4 levels under `features/`, create only layers that are used, no barrel `index.ts`, and keep tests colocated. POS and back office use the same convention; `frontend-shared` specs run from both apps' Vitest configs. Auth API/store (and POS `sessionStore`) live in each app's `src/shared/` so shared layouts/components do not import `features/`.
- `.env` files are local, not committed: set `VITE_API_BASE_URL` (e.g. `http://selarasa:8000/api/v1`) and `VITE_APP_NAME`. Root `.gitignore` ignores `.env` everywhere plus `.vite/` and generated `backend/openapi.*.json` (not the tracked `backend/openapi.json`); personal local tooling (`.serena/`, `docs/superpowers/`, `opencode.json`) belongs in `.git/info/exclude`. The dev server only allows host `selarasa` (`allowedHosts`).
- HTTP goes through `src/shared/api/axios.ts` (built on `frontend-shared/src/http/createApiClient.ts`); unit tests mock it (`vi.mock` / axios-mock-adapter) and never need a backend. Tests live in `__tests__/` directories next to the source.
- POS `/home` uses the real catalog (channels, categories, products, modifiers) and the live order engine: split payment & rounding, Open Bill & dining tables, shift/Z-Report, dashboard & reports are all active. There is no master-data module for `supplier` (suppliers are only referenced as free-text reasons in stock movements).

## Multi-Outlet (PRD-SR-MLT-001)

- Akses user per cabang: tabel `user_outlets` (Issue #50). `admin` global; non-admin wajib assignment ke outlet aktif (`OutletAccessService::hasAccess(..., requireActive: true)`).
- Master `shifts` per outlet (Issue #51): `shifts.outlet_id` NOT NULL, unique per outlet.
- BO: header `X-Outlet-Id` opsional, divalidasi dan di-scope oleh `ResolveOutletContext` middleware. Nilai invalid → `422 invalid_outlet_header`; outlet tidak ada → `404 outlet_not_found`; tanpa akses → `403 outlet_access_denied`. Fallback: admin → default outlet (`outlet.default_code`, lalu outlet aktif pertama); non-admin → `user_outlets.is_primary` yang aktif, lalu assignment aktif pertama, atau `403 no_assigned_outlet`. Outlet nonaktif: GET oleh admin diizinkan (audit read-only), `/backoffice/outlets*` tetap boleh dikelola admin, tetapi semua mutasi non-outlet → `409 outlet_inactive`.
- POS: `cashier_shifts.outlet_id` otoritatif saat shift open; `startShift` menerima `outlet_id` opsional dan fallback ke `OutletContext` / default outlet user. Outlet nonaktif atau akses gagal → `409 outlet_inactive` / `409 outlet_access_denied`; tidak ada outlet → `403 no_assigned_outlet`.
- Create user non-admin oleh manager: 2 langkah (POST /users → PUT /users/{id}/outlets); `POST /users` melarang `outlet_ids`. Hanya admin boleh memanggil `PUT /users/{id}/outlets`; manager yang mencoba memutasi user yang punya assignment ganda mendapat `409 user_assigned_to_multiple_outlets`.
- Lock order: outlets → user_outlets → users → shifts → cashier_shifts → ...

## CI

- One workflow per app in `.github/workflows/`, path-filtered (`backend/**`, `frontend-pos/**`, `frontend-back-office/**`, including `frontend-shared/**` for both frontend workflows) on pushes/PRs to `main`.
- Backend CI mencakup gate **Scramble OpenAPI diff** (`openapi.json` vs `openapi.ci.json`).
- Frontend workflows run the mandatory read-only `npm run lint` gate (covering `frontend-shared/src` too), then boot the `backend_test` container, run `npx vitest run`, build, then **Playwright E2E** (POS & BO).
- k6 load tests run only via manual `workflow_dispatch`; scripts are in `backend/tests/Load/`.

## Payment Gateway Phase 3 (`PRD-SR-PAY-003`)

- Backend gateway endpoints live under `/api/v1/pos/payment-intents*` (QRIS dinamis) and `/api/v1/backoffice/payments/*` (`settings`, `mdr-rates`, `settlements`, `intents`, `refunds`), mirrored in `routes/api_testing.php`. Webhooks: public `POST /api/v1/webhooks/payments/{provider}` and `/{provider}/{profile}` with throttle `payment-webhook` 300/m. `GatewayClientInterface` is bound to `GatewayClientRouter` (`midtrans` always; `sandbox` only in `local/testing/staging`); `MidtransCoreApiClient` uses Laravel HTTP without SDK and all HTTP calls happen outside DB transactions.
- Config/env placeholders (fill real values manually in root/backend `.env`, never commit secrets): `PAYMENT_SANDBOX_DEFAULT_WEBHOOK_PROFILE`, `PAYMENT_SANDBOX_SERVER_KEY`, `PAYMENT_SANDBOX_CLIENT_KEY`, `PAYMENT_SANDBOX_WEBHOOK_SECRET`, `PAYMENT_MIDTRANS_DEFAULT_WEBHOOK_PROFILE`, `PAYMENT_MIDTRANS_BASE_URL`, `PAYMENT_MIDTRANS_IS_PRODUCTION`, `PAYMENT_MIDTRANS_SERVER_KEY`, `PAYMENT_MIDTRANS_CLIENT_KEY`, `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY`, `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK`, `PAYMENT_MIDTRANS_ACQUIRER`, `PAYMENT_REFUND_PROCESSING_SLA_HOURS`. Since Midtrans's 28 Oct 2026 Access Keys change, webhook signature verification uses `signature_secret_key` (fallback `server_key` only when empty or explicit rotation flag `allow_server_key_signature_fallback=true`; fallback logs a warning). With `default_webhook_profile` empty, register `.../webhooks/payments/midtrans/{profile}` explicitly. `config/payments.php` maps credential profiles by provider; `outlet_payment_settings.credential_profile_key` stores only the profile key, never secrets. `sandbox` provider and `sandbox` profile are rejected in production (`422 sandbox_forbidden_in_production`).
- UI: POS `CheckoutDrawer`/`QrisPaymentPanel`/`OpenBillPanel`/`CloseShift` handle `qris_mode` `manual_static|dynamic_gateway|both`, countdown, 3s polling, explicit 7 statuses and `captured_unsettled` warning; `qr_string`/`qr_image_url` are only returned to the owning POS shift while `pending` and never to BO, `payment_events`, logs, or CSV. BO `/payments` (`admin`/`manager`, mutations `admin` + active outlet only) has tabs Antrean & Transaksi, Refund, Rekonsiliasi Settlement, Tarif MDR; `/settings/outlet?tab=pembayaran` exposes gateway fields read-only for `manager`/inactive outlet; `/reports` shows QRIS manual vs gateway plus Order/Revenue and Gateway Cashflow views (`payment_views`) and `period_refund_succeeded_total`.
- Scheduled crash recovery (register `php artisan schedule:run` via cron every minute in production): `payment:intents:expire`, `payment:intents:retry-settlement`, `payment:refunds:sync`. Refund sync always calls `fetchRefundStatus()` first and only resends `refund()` with the same `refund_key` when status is `not_found` and `supportsIdempotentRefundRetry()` is true; otherwise it keeps `processing` or escalates to `manual_refund_required` after the SLA.
- PostgreSQL concurrency tests (two PHP processes, committed fixtures, no `RefreshDatabase`): `backend/tests/Feature/Payment/PaymentGatewayConcurrencyTest.php` with worker `backend/tests/Support/payment_gateway_race_worker.php`; `closeShift`/`forceClose` lock the outlet row before the shift row to match the total lock order and avoid deadlocks with settlement. Gateway contract fixtures live in `backend/tests/Fixtures/Midtrans/` (sanitized; no secrets/PAN/QR strings).
