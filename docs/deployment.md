# Deployment Guide & Runbook

Dokumen ini adalah acuan operasional SelaRasa: build/release image, konfigurasi runtime, scheduler, backup/restore, observability, SOP insiden pembayaran, rotasi secret, checklist go-live Midtrans, rollback, serta aktivasi channel remote & PCI SAQ-A (lihat [`payment-channels-runbook.md`](payment-channels-runbook.md)), dan aktivasi/operasi/keamanan Self Order QR Meja (lihat [`self-order-runbook.md`](self-order-runbook.md)).

## 1. Status Repository Saat Ini

Repository sudah menyertakan target produksi dan CI build image:

| Bagian | Kondisi aktual |
|---|---|
| `frontend-pos/dockerfile`, `frontend-back-office/dockerfile` | Multi-stage `node:24-alpine`: `dev` (Vite dev server untuk compose lokal), `build` (`npm ci` + `npm run build`), `prod` (default, `nginx:alpine` menyajikan `dist/` + SPA fallback). |
| `backend/dockerfile` | Image `dunglas/frankenphp:php8.4` + `pcntl`/`phpredis` (base sudah menyertakan `posix`); `COMPOSER_FLAGS` dapat diisi `--no-dev` untuk produksi; `HEALTHCHECK` ke `/up`; satu image dipakai ulang untuk app/worker/scheduler. |
| `backend/docker/entrypoint.sh` | `config:cache` di produksi, `migrate --force` default hanya untuk peran app (worker/scheduler tidak race migrasi), symlink relatif `public/storage -> ../storage/app/public` idempoten untuk peran app, seeding hanya jika `RUN_SEEDERS=true`, lalu `exec docker-php-entrypoint "$@"` sebagai PID 1 untuk graceful `SIGTERM`. |
| `.github/workflows/docker-build.yml` | Build 3 image produksi pada PR/push `main`; **belum push ke registry**. |
| `docker-compose.yml` | Lingkungan pengembangan lokal: `backend` app `:8000`, `worker` (`queue:work redis`), `scheduler` (`schedule:work`), `backend_test` `:8001`, POS `:5173`, Back Office `:5174`, Postgres `:5432`, PgBouncer `:6432`, Redis `:6379`. Bukan topologi produksi. |
| Rollback | Runbook ada di dokumen ini; image belum diberi tag rilis/registry. |

Health endpoint: `GET /up` (Laravel liveness) dan `GET /api/v1/backoffice/ops/health` (admin-only, zero-secret; `200` healthy / `503` degraded/fail).

## 2. Build Image Produksi

```bash
GIT_SHA=$(git rev-parse --short HEAD)

# POS
docker build -t selarasa-pos:${GIT_SHA} --target prod \
  --build-context frontend-shared=./frontend-shared \
  --build-arg VITE_API_BASE_URL=https://api.example.com/api/v1 \
  --build-arg VITE_APP_NAME="SelaRasa POS" \
  ./frontend-pos

# Back Office
docker build -t selarasa-backoffice:${GIT_SHA} --target prod \
  --build-context frontend-shared=./frontend-shared \
  --build-arg VITE_API_BASE_URL=https://api.example.com/api/v1 \
  --build-arg VITE_APP_NAME="SelaRasa Back Office" \
  ./frontend-back-office

# Backend
docker build -t selarasa-backend:${GIT_SHA} \
  --build-arg COMPOSER_FLAGS="--no-interaction --prefer-dist --optimize-autoloader --no-dev" \
  ./backend
```

Catatan:

- `VITE_*` di-inline saat build; satu image per environment, ganti API URL berarti rebuild.
- SPA mengasumsikan domain root. Subpath memerlukan `base` Vite + `alias` nginx.
- Frontend `prod` memakai nginx dengan SPA fallback, gzip, cache immutable untuk asset ber-hash, dan `no-cache` untuk `index.html`.

## 3. Runtime Backend & Environment

Konfigurasi berasal dari environment, bukan dari image. Lihat `backend/.env.example`. Minimum produksi:

- `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL`
- `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `SESSION_SECURE_COOKIE=true`, `SANCTUM_STATEFUL_DOMAINS`, `FRONTEND_POS_URL`, `FRONTEND_BCK_URL`
  - `SANCTUM_STATEFUL_DOMAINS` harus memuat origin SPA POS dan Back Office (development: `localhost:5173`, `localhost:5174`; produksi: domain masing-masing).
- `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_CLIENT=phpredis`
  - Isolasi DB wajib: `REDIS_DB=0` (default), `REDIS_CACHE_DB=1` (cache/rate limiter/lock), `REDIS_QUEUE_DB=2` (`REDIS_QUEUE_CONNECTION=queue`, `HORIZON_PREFIX=selarasa_horizon:`), `REDIS_SESSION_DB=3` (`SESSION_CONNECTION=session`). `REDIS_PREFIX`/`REDIS_CACHE_PREFIX`/`REDIS_QUEUE_PREFIX`/`REDIS_SESSION_PREFIX` dapat di-set untuk namespace tambahan.
  - **`CACHE_STORE=redis` dan `QUEUE_CONNECTION=redis` wajib** untuk produksi: cache/rate limiter/`onOneServer()` scheduler tidak boleh berbagi DB dengan antrean, dan `ops:health` gagal bila cache/queue bukan Redis atau DB cache == queue. Jangan gunakan `file`/`array` untuk produksi.
  - Instance/VPS Redis wajib **`maxmemory-policy noeviction`** (atau instance terpisah untuk queue) agar job pembayaran/webhook tidak ter-evict saat RAM penuh.
- `LOG_CHANNEL=stderr` (atau stack JSON yang dikirim ke log platform) agar log terstruktur dengan `X-Request-Id` dapat dikumpulkan terpusat. Default `.env.example` `LOG_STACK=single` harus diubah di produksi.
- Payment gateway:
  - `PAYMENT_SANDBOX_DEFAULT_WEBHOOK_PROFILE`, `PAYMENT_SANDBOX_SERVER_KEY`, `PAYMENT_SANDBOX_CLIENT_KEY`, `PAYMENT_SANDBOX_WEBHOOK_SECRET`
  - `PAYMENT_MIDTRANS_DEFAULT_WEBHOOK_PROFILE` (boleh kosong; lihat di bawah)
  - `PAYMENT_MIDTRANS_BASE_URL`, `PAYMENT_MIDTRANS_IS_PRODUCTION`
  - `PAYMENT_MIDTRANS_SERVER_KEY`, `PAYMENT_MIDTRANS_CLIENT_KEY`
  - `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY` (slot `current`, minimal 32 karakter acak)
  - `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS` (slot `previous`, opsional, kosong/whitespace = nonaktif)
  - `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS_EXPIRES_AT` (opsional, ISO-8601 UTC eksplisit, mis. `2026-12-31T23:59:59Z`)
  - `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK` (produksi: `false`)
  - `PAYMENT_MIDTRANS_ACQUIRER` (`gopay` default atau `airpay shopee`)
  - `PAYMENT_REFUND_PROCESSING_SLA_HOURS`
- Self Order QR Meja (`PRD-SR-SO-001 v1.1`, default **nonaktif**):
  - `SELF_ORDER_ENABLED=false` — feature flag global; harus `true` agar menu publik/antrean POS aktif walaupun toggle outlet aktif.
  - `SELF_ORDER_PUBLIC_BASE_URL=https://pos.example.com` — origin publik untuk URL QR `/order/{token}` (fallback `FRONTEND_POS_URL`; produksi wajib HTTPS, tidak memakai header Host).
  - `SELF_ORDER_TRACKING_HMAC_KEY` — kunci HMAC token tracking tamu (fallback `APP_KEY`; gunakan secret khusus di produksi).
  - Aktivasi per outlet di BO `/self-order?tab=pengaturan` (admin): channel direct aktif, batas pending/item/TTL; konfirmasi kasir wajib aktif. Detail runbook: [`self-order-runbook.md`](self-order-runbook.md).
- Multi-channel remote (default **nonaktif**, aktifkan bertahap per channel setelah smoke test):
  - `PAYMENT_VA_ENABLED=false`, `PAYMENT_VA_BANKS=bca,bni,bri,permata,mandiri`, `PAYMENT_VA_EXPIRY_MINUTES=1440`
  - `PAYMENT_EWALLET_ENABLED=false`, `PAYMENT_EWALLET_PROVIDERS=gopay,shopeepay`, `PAYMENT_EWALLET_EXPIRY_MINUTES=15`
  - `PAYMENT_CARD_3DS_ENABLED=false`, `PAYMENT_CARD_EXPIRY_MINUTES=60`
  - `PAYMENT_MIDTRANS_SNAP_BASE_URL=https://app.sandbox.midtrans.com` (produksi `https://app.midtrans.com`)
  - `PAYMENT_LINK_PUBLIC_BASE_URL=https://pos.example.com` (origin halaman publik `/pay/:token`; fallback `FRONTEND_POS_URL`)
  - `PAYMENT_LINK_DEFAULT_TTL_MINUTES=1440`
  - `PAYMENT_ALLOWED_REDIRECT_HOSTS` dan `PAYMENT_ALLOWED_DEEPLINK_SCHEMES` wajib ketat (hanya host/skema resmi Midtrans + simulator staging; jangan wildcard)
- Sejak perubahan Access Keys Midtrans 28 Oktober 2026, verifikasi signature webhook memakai **Signature Secret Key** (`PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY`) yang dapat berbeda dari Server Key API. Dual-secret menerima `current` lalu `previous` selama `now(UTC) < previous_expires_at`; `previous` dengan timestamp rusak/tanpa timezone atau sudah kedaluwarsa ditolak `401` generik (fail-closed). Di steady state `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK=false`; flag hanya boleh `true` sementara saat darurat dan fallback server-key dicatat `Log::warning` tanpa secret.
- Antrean/scheduler: `REDIS_QUEUE_RETRY_AFTER=90` (> `QUEUE_WORKER_TIMEOUT=60`), `QUEUE_WORKER_QUEUES=webhooks,payments,default`, `QUEUE_WORKER_MAX_TIME=3600`, `QUEUE_WORKER_MEMORY=128`, `OPS_SCHEDULER_HEARTBEAT_MAX_AGE_SECONDS=180`, `OPS_SCHEDULER_HEARTBEAT_TIMEOUT_SECONDS=5`, `OPS_SCHEDULER_HEARTBEAT_URL` (opsional). `HORIZON_*` hanya placeholder Plan A; **Plan B `queue:work` aktif** karena `laravel/horizon` v5 belum mendukung Laravel 13 (`HORIZON_DASHBOARD_ENABLED=false`; tidak ada route `/horizon`).
- Bila `PAYMENT_MIDTRANS_DEFAULT_WEBHOOK_PROFILE` kosong (default), daftarkan **Payment Notification URL dengan profil eksplisit**:
  `https://<api-host>/api/v1/webhooks/payments/midtrans/{profile}` — misalnya `.../api/v1/webhooks/payments/midtrans/midtrans_default`.
  URL tanpa profil akan gagal `401` dan Midtrans akan retry gagal.
- `sandbox` provider/profil ditolak di produksi (`422 sandbox_forbidden_in_production`).

### Alur Start Container

`backend/docker/entrypoint.sh`:

1. `APP_ENV=production` → `php artisan config:cache` (non-produksi: clear cache).
2. `php artisan migrate --force` — default hanya peran app (HTTP); worker/scheduler memakai image yang sama dengan `RUN_MIGRATIONS=false` otomatis agar tidak balapan migrasi.
3. Peran app memastikan symlink relatif `public/storage -> ../storage/app/public` tersedia (idempoten; worker/scheduler tidak menjalankannya) agar gambar katalog `/storage/products/*` tersaji.
4. Seeding demo hanya bila `RUN_SEEDERS=true` (compose lokal); **jangan aktifkan di produksi**.
5. `exec docker-php-entrypoint "$@"`: argumen Compose menjalankan `frankenphp run` (app), `php artisan queue:work redis ...` (worker), atau `php artisan schedule:work` (scheduler); `exec` menjaga PHP sebagai PID 1 sehingga `SIGTERM` memicu graceful shutdown.

Catatan multi-replica & worker:

- Jangan menjalankan `migrate --force` di setiap replica; jalankan sekali sebagai one-off job (`docker run --rm -e RUN_MIGRATIONS=true ... php artisan migrate --force`) dan pertahankan migrasi backward-compatible (expand/contract).
- Satu image backend dipakai ulang untuk **app**, **worker**, dan **scheduler**. Plan B worker menjalankan `php artisan queue:work redis --queue=webhooks,payments,default --sleep=1 --tries=3 --timeout=60 --max-time=3600 --memory=128` dengan `stop_grace_period: 105s` (> timeout 60s). Saat ini belum ada job aplikasi yang di-dispatch; fondasi Redis+worker siap untuk job async berikutnya.
- Konfigurasi antrean Redis: `connection=queue` (DB 2), prefix `HORIZON_PREFIX` (`selarasa_horizon:`), `retry_after=90` > timeout 60, `after_commit=true` agar job di dalam transaksi DB tidak dibaca sebelum commit.
- Worker/scheduler healthcheck Compose memeriksa proses PID 1 (`/proc/1/cmdline` memuat `queue:work`/`schedule:work`). Deploy graceful: `docker compose exec worker php artisan queue:restart` (atau `horizon:terminate` bila Plan A), tunggu job aktif selesai dalam grace period, lalu recreate container dengan image baru.
- Upload file disimpan di `storage/app`; mount volume persisten.
- Terminate TLS di reverse proxy/ingress; FrankenPHP mendengarkan HTTP `:8000`.

### Scheduler Payment Gateway, Heartbeat & `ops:health` (Wajib)

Jalankan scheduler sebagai service Compose `scheduler` (`php artisan schedule:work`, `replicas: 1`), atau cron sidecar setiap menit:

```cron
* * * * * php artisan schedule:run >> /dev/null 2>&1
```

Empat command pemulihan (`payment:intents:expire`, `payment:intents:retry-settlement`, `payment:refunds:sync`, `payment:reconcile-remote`) dan task heartbeat (`ops:scheduler-heartbeat`, `everyMinute()->withoutOverlapping(2)->onOneServer()`) dijadwalkan dengan:

- `withoutOverlapping(2–5)` — overlap lock pendek agar lock tidak mengunci lama bila container mati mendadak; `payment:reconcile-remote` memakai `withoutOverlapping(2)->onOneServer()` untuk expire link remote, polling status VA/e-wallet/kartu, dan late capture; `payment:intents:expire` hanya memindai intent QRIS in-shift (`is_shift_bound=true`, `payment_method=qris`);
- `onOneServer()` — hanya satu replica yang menjalankan tiap task; **mensyaratkan `CACHE_STORE=redis`** yang dipakai bersama seluruh replica (bukan `file`/`array`);
- heartbeat menulis `ops:scheduler:last_heartbeat_at` (ISO-8601 UTC, TTL 1 jam) ke cache store Redis dan opsional `GET OPS_SCHEDULER_HEARTBEAT_URL` (timeout 5 detik; error hanya `Log::warning` fail-safe tanpa URL/secret);
- `onFailure(...)` — kegagalan command dicatat `Log::error` terstruktur (`command`, `context`, `failed_at`) tanpa secret/PII.

Operasional zero-secret:

```bash
# monitoring / container healthcheck (exit 0 untuk ok/degraded, exit 1 untuk fail)
php artisan ops:health --json
php artisan ops:health --json --allow-stale-heartbeat   # bootstrap sebelum heartbeat pertama

# endpoint admin-only (tanpa X-Outlet-Id): 200 healthy, 503 degraded/fail
curl -fsS -b cookies.txt https://<api-host>/api/v1/backoffice/ops/health
```

`ops:health` memeriksa database, ping `redis_cache`/`redis_queue` + isolasi DB (produksi: cache != queue), heartbeat scheduler (`age > OPS_SCHEDULER_HEARTBEAT_MAX_AGE_SECONDS` default 180s → fail), ukuran antrean + `failed_jobs`, konfigurasi dual-secret Midtrans (produksi: current ≥32 char, fallback `false`, timestamp `previous` valid), flag/counter `payment_channels` (link aktif, intent pending/pending_review/unsettled, dispute terbuka), dan driver produksi (`redis`/`redis`). Output JSON tidak pernah memuat secret, DSN, path, atau stack trace. Semua HTTP call Midtrans memakai `connectTimeout=5` detik dan `timeout=15` detik, dan pemrosesan per-intent/per-refund memakai transaksi/lock baris; jaga monitoring durasi command bila antrean besar. Verifikasi jadwal dengan `php artisan schedule:list`.

## 4. Backup & Restore PostgreSQL

Backup tidak dianggap ada sampai pernah di-restore.

**Kebijakan minimal:**

- Backup harian otomatis `pg_dump -Fc` (custom format) terenkripsi (mis. `age`/`gpg`/KMS) ke object storage terpisah dari server aplikasi, dengan credential berbeda.
- Retensi sesuai kebijakan bisnis (mis. 7 harian + 4 mingguan + 12 bulanan).
- **RPO/RTO target**: isi placeholder berikut setelah disepakati ops — `RPO: [OPS_FILL_RPO]`, `RTO: [OPS_FILL_RTO]`.
- Uji restore nyata berkala (minimal bulanan atau setiap perubahan besar skema) ke database sementara; verifikasi jumlah tabel/row kunci, migrasi, dan aplikasi bisa boot.

Contoh job backup (nilai diambil dari secret manager, jangan hardcode):

```bash
STAMP=$(date -u +%Y%m%dT%H%M%SZ)
pg_dump -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc \
  | age -r "$BACKUP_AGE_PUBLIC_KEY" -o "/tmp/selarasa-${STAMP}.dump.age"
# upload ke object storage terpisah + simpan checksum & catat hasil
```

Contoh restore drill (wajib ke database sementara, bukan produksi):

```bash
createdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" selarasa_restore_drill
age -d -i "$BACKUP_AGE_IDENTITY" "/path/selarasa-${STAMP}.dump.age" \
  | pg_restore -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" -d selarasa_restore_drill --no-owner --clean --if-exists
# jalankan smoke check (jumlah migrasi, tabel payment_intents/orders, health boot test)
dropdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USERNAME" selarasa_restore_drill
```

- Backup database tidak mencakup file `storage/app` (mount volume) dan secret `.env`; backup terpisah untuk volume upload.
- `docker-compose.yml` bukan topologi produksi; backup dijalankan terhadap database produksi yang dikelola orchestrator.

## 5. Observability & Alerting

- **Log terstruktur**: konfigurasi channel JSON/stderr; `X-Request-Id` sudah berada di log context. Jangan pernah mencatat secret, PAN, `qr_string`, atau signature.
- **Error tracking**: pasang Sentry (atau setara) untuk exception backend; sambungkan alert ke kanal tim.
- **Uptime**: monitor `GET /up`, halaman frontend, dan `GET /api/v1/backoffice/ops/health` (admin-only; `503` saat degraded/fail).
- **Heartbeat cron & worker**: `ops:scheduler-heartbeat` menulis `ops:scheduler:last_heartbeat_at` tiap menit; `ops:health` gagal bila heartbeat hilang/basi > 180 detik (`--allow-stale-heartbeat` hanya untuk bootstrap awal). Alert eksternal dapat memakai `OPS_SCHEDULER_HEARTBEAT_URL` atau polling endpoint admin. `queue_worker` melaporkan mode `queue_work`, ukuran antrean (`webhooks`, `payments`, `default`), serta `failed_jobs_total`/`failed_jobs_24h`.
- **Query/alert operasional pembayaran** (jalankan berkala/alert threshold):

```sql
-- 1) captured_unsettled yang belum ditangani: alert bila > 0 (atau age > 15 menit)
SELECT COUNT(*) FROM payment_intents
WHERE status = 'captured_unsettled' AND unsettled_resolved_at IS NULL;

-- 2) dispatch webhook butuh perhatian: alert bila > 0
SELECT COUNT(*) FROM payment_event_dispatches
WHERE status = 'needs_attention' AND processed_at IS NULL;

-- 3) refund tertahan processing / requested basi: alert bila > 0
SELECT COUNT(*) FROM payment_refunds
WHERE status = 'processing'
   OR (status = 'requested' AND updated_at <= NOW() - INTERVAL '15 minutes');

-- 4) sisa intent pending lama yang tidak punya qr_string (indikasi recovery crash)
SELECT COUNT(*) FROM payment_intents
WHERE status = 'pending' AND qr_string IS NULL AND created_at <= NOW() - INTERVAL '5 minutes';

-- 5) remote: kartu menunggu FDS review / jumlah dispute terbuka
SELECT COUNT(*) FROM payment_intents WHERE status = 'pending_review';
SELECT COUNT(*) FROM payment_intents WHERE dispute_status = 'open';

-- 6) remote: link aktif sudah lewat expiry (scheduler reconcile tertinggal)
SELECT COUNT(*) FROM payment_links WHERE status = 'active' AND expires_at <= NOW();

-- 7) remote: order selesai dengan SALE_OUT deferred
SELECT COUNT(*) FROM orders
WHERE is_remote_order = true AND status = 'completed'
  AND inventory_deduction_status = 'deferred';
```

Ambang waktu di atas adalah baseline awal; sesuaikan dengan traffic. Alert juga untuk error log scheduler (`Scheduled payment recovery command failed.`), lonjakan `401` webhook, dan command yang tiba-tiba tidak berjalan.

## 6. SOP Insiden Pembayaran

### Kasir — layar menampilkan `captured_unsettled`

1. **Jangan minta pelanggan membayar ulang** dan jangan buat order manual untuk nominal yang sama.
2. Catat nomor referensi/merchant order bila tampil, lalu kabari admin/manager.
3. Untuk direct checkout tidak mengikat meja: kasir tetap boleh menutup shift malam (closeShift tidak diblokir oleh `captured_unsettled`).
4. Untuk Open Bill: tagihan tetap terblokir sampai admin menyelesaikan antrean `captured_unsettled` / refund.
5. Jangan mencoba mengulang charge baru untuk intent yang sama.

### Admin Back Office — `captured_unsettled`

1. Buka **Pembayaran → Antrean & Transaksi**, filter `captured_unsettled`.
2. Cocokkan `captured_amount` dengan transaksi provider (QRIS/dashboard) dan periksa alasan (`amount_mismatch`, `insufficient_stock`, `product_inactive`, `late_capture_after_terminal`, dll).
3. Tindak lanjuti sesuai kasus:
   - refund penuh sebesar `captured_amount` (bukan `amount`) via tombol refund; atau
   - selesaikan tindak lanjut manual, lalu `resolve-unsettled` (khusus admin) dengan catatan yang dapat diaudit.
4. Pastikan antrean berkurang dan dispatch terkait tidak lagi `needs_attention`.

### Admin Back Office — `manual_refund_required`

1. Refund gagal diproses otomatis (mis. partial refund tanpa dukungan acquirer atau error validasi provider).
2. Verifikasi di dashboard provider apakah refund sudah terjadi/butuh tindakan manual.
3. Selesaikan refund manual di Back Office dengan referensi bukti yang jelas; hanya admin yang boleh `resolve-manual`.
4. Jangan mengulang request API untuk refund yang sudah manual; catat nomor referensi.

## 7. Rotasi `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY` (Dual-Secret, Zero-Downtime)

`WebhookSignatureVerifier` memeriksa signature Midtrans secara constant-time berurutan: `current` → `previous` (hanya selama belum melewati expiry) → `server_key` (hanya bila flag fallback aktif/legacy). `previous` menerima nilai lama sementara transit; `previous_expires_at` wajib ISO-8601 UTC eksplisit (mis. `2026-12-31T23:59:59Z`) dan fail-closed bila format salah. `previous` yang sama dengan `current` dilaporkan `previous_matches_current` di `ops:health` (warning).

### A. Rotasi Rutin (Zero-Downtime)

1. Generate kunci baru acak (≥ 32 byte/64 hex/base64url) dari secret manager.
2. Aktifkan dual-secret: salin kunci lama ke `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS`, pasang kunci baru di `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY`, isi `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS_EXPIRES_AT` (mis. +48 jam UTC), biarkan `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK=false`.
3. Terapkan `php artisan config:cache` dan reload `app` + `worker` + `scheduler`. Pantau log `webhook_signature_previous_key_used` (`matched_key_slot=previous`, `profile`, `previous_expires_at`; **tanpa secret/signature/payload**) sampai turun ke 0 selama minimal 24 jam atau melewati expiry. `ops:health --json` harus melaporkan `previous_configured=true`, `previous_expired=false`.
4. Cabut kunci lama: kosongkan `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS` dan `..._PREVIOUS_EXPIRES_AT`, `config:cache`, reload, lalu verifikasi `ops:health --json` (`previous_configured=false`, status sehat).

### B. Rotasi Darurat (Kunci Diduga Bocor)

Langsung ganti `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY` ke kunci baru **tanpa** mengisi `PREVIOUS`, jalankan `php artisan config:cache`, dan reload `app`/`worker`/`scheduler` segera; akses kunci lama putus seketika. Pantau `401` webhook dan antrean `payment_events`; verifikasi transaksi kecil di outlet canary.

### C. Fallback Server Key (Darurat Saja)

Default produksi `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK=false`; hanya aktifkan sementara bila terpaksa, pantau `Log::warning`, lalu matikan kembali. `ops:health` gagal di produksi bila flag `true` atau `current` < 32 karakter.

## 8. Checklist Go-Live Midtrans Produksi

Jangan set `gateway_enabled=true` di produksi sebelum seluruh checklist ini selesai:

- [ ] Kredensial **production** terpisah dari Sandbox: `PAYMENT_MIDTRANS_IS_PRODUCTION=true`, base URL produksi, Server/Client Key produksi, Signature Secret Key produksi.
- [ ] `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY` ≥32 karakter acak, `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY_PREVIOUS`/`..._PREVIOUS_EXPIRES_AT` kosong setelah rotasi, dan `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK=false`.
- [ ] URL webhook eksplisit `https://<api-host>/api/v1/webhooks/payments/midtrans/{profile}` terdaftar di Dashboard Midtrans.
- [ ] `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, DB cache/queue terpisah (`REDIS_CACHE_DB=1`, `REDIS_QUEUE_DB=2`), `maxmemory-policy noeviction`, serta service `worker` + `scheduler` berjalan.
- [ ] `php artisan ops:health --json` exit `0` dengan heartbeat segar (<180 detik), `redis_cache.isolated_db=true`, `queue_worker.worker_mode=queue_work`, dan endpoint admin `GET /api/v1/backoffice/ops/health` merespons `200` tanpa secret.
- [ ] Backup harian + restore drill pernah berhasil; RPO/RTO terisi.
- [ ] Alerting `captured_unsettled`, `needs_attention`, refund `processing`, dan `401` webhook aktif.
- [ ] Konfirmasi tertulis Midtrans terkait **MDR BI 0% untuk transaksi ≤ Rp100.000** (jika diklaim) dan tarif MDR final; masukkan tarif di menu Tarif MDR.
- [ ] Konfirmasi **acquirer QRIS produksi** (`gopay` atau `airpay shopee`) dan dukungan partial refund; flag refund tetap `false` sampai disetujui.
- [ ] Uji terkontrol (sandbox/staging) termasuk settlement, cancel, expire, refund, replay webhook, dan `captured_unsettled` selesai.
- [ ] **Self Order QR** (`PRD-SR-SO-001 v1.1`): `SELF_ORDER_ENABLED=true` hanya setelah `SELF_ORDER_PUBLIC_BASE_URL` HTTPS final dan `SELF_ORDER_TRACKING_HMAC_KEY` terisi; uji scan `/order/:token` tanpa login, konfirmasi/tolak kasir, item masuk Open Bill/KDS berbadge Self Order, serta nonaktifkan QR dari BO. Pastikan endpoint publik tidak membocorkan ID internal/HPP dan header `no-store`/`noindex`/`no-referrer` aktif.
- [ ] **Remote channels** (`PRD-SR-PAY-003 v1.1`): `PAYMENT_VA_ENABLED`, `PAYMENT_EWALLET_ENABLED`, `PAYMENT_CARD_3DS_ENABLED` default `false`; aktifkan bertahap **VA → E-Wallet → Kartu 3DS** dan ikuti smoke test §4 [`payment-channels-runbook.md`](payment-channels-runbook.md) dengan kredensial Sandbox asli sebelum canary.
- [ ] Snap card: `PAYMENT_MIDTRANS_SNAP_BASE_URL` produksi, Snap + 3DS/FDS aktif di dashboard Midtrans, `PAYMENT_CARD_3DS_ENABLED=true` hanya setelah uji challenge/accept/deny + verify tidak ada PAN/CVV di SelaRasa (SAQ-A).
- [ ] `PAYMENT_ALLOWED_REDIRECT_HOSTS`/`PAYMENT_ALLOWED_DEEPLINK_SCHEMES`/`PAYMENT_LINK_PUBLIC_BASE_URL` sudah final; halaman `/pay/:token` memakai HTTPS dan tidak di-cache service worker.
- [ ] **Canary rollout**: aktifkan `gateway_enabled=true` hanya di **1 outlet kecil** dengan nominal riil kecil (mulai QRIS); setelah stabil, aktifkan satu channel remote per canary window; pantau transaksi, webhook, order, `SALE_OUT`, MDR, `payment_channels` health, dan alert minimal beberapa hari kerja sebelum rollout outlet lain.
- [ ] Siapkan rollback: bisa mematikan `gateway_enabled` per outlet atau mematikan flag channel di env tanpa menghapus data intent/order/ledger; webhook & scheduler tetap hidup untuk menyelesaikan transaksi berjalan.

## 9. Rollback Runbook

Prinsip: rollback frontend aman; rollback image backend hanya aman bila migrasi backward-compatible; rollback database adalah pilihan terakhir.

### 1. Frontend (static)

1. Redeploy tag image sebelumnya (`selarasa-pos:<previous-sha>`, `selarasa-backoffice:<previous-sha>`).
2. Verifikasi halaman login dan satu route terautentikasi.
3. `index.html` `no-cache` dan asset ber-hash, klien mengambil versi lama pada request berikutnya.

### 2. Backend (image)

1. Biarkan container sekarang berjalan sampai image sebelumnya siap.
2. Redeploy `selarasa-backend:<previous-sha>`.
3. Cek `curl -fsS https://api.example.com/up` dan log `X-Request-Id`.
4. Image rollback **tidak** me-rollback skema; pertahankan kompatibilitas expand/contract.
5. Bila migrasi memang harus dibatalkan: ambil backup database lebih dulu, preferensikan forward migration, dan hanya jika terpaksa jalankan `php artisan migrate:rollback --step=1 --force` dengan pemahaman `down()` dapat menghapus data.

### 3. Verifikasi Setelah Rollback

- `curl -fsS https://api.example.com/up`
- Login akun nyata dan akses satu endpoint baca.
- Periksa log error berdasarkan `X-Request-Id`.
- Untuk insiden pembayaran: cek query alert di bagian Observability.

## 10. Local Development

```bash
docker compose up -d
```

Compose lokal tetap memakai target `dev` dan bind mount source untuk hot reload; `backend` menyalakan `RUN_SEEDERS=true` berisi akun demo, sedangkan `worker` (`queue:work redis`) dan `scheduler` (`schedule:work`) memakai image backend yang sama tanpa menjalankan seed/migrasi. Jangan pakai konfigurasi seed/password demo di produksi.

## 11. Multi-Channel Payment Gateway & PCI SAQ-A Runbook

Channel remote VA/E-Wallet/Kartu 3DS, aktivasi flag, smoke test provider, alert query, lockdown channel, serta batas/kontrol **PCI DSS SAQ-A** (tidak ada PAN/CVV di SelaRasa; kartu hanya via Snap hosted redirect) dioperasikan sesuai [`payment-channels-runbook.md`](payment-channels-runbook.md).

- Link publik `/pay/:token` adalah halaman publik tanpa login; token plaintext tidak disimpan (hanya `token_hash` SHA-256) dan tidak boleh masuk log/analytics. Workbox POS mengecualikan `/pay/` dan `/api/v1/public/pay/` dari cache/fallback (NetworkOnly/denylist).
- Kill-switch per channel cukup dengan flag env → `config:cache` → reload app/worker/scheduler; jangan drop tabel. Webhook, scheduler `payment:reconcile-remote`, refund, dan retry stok/KDS BO tetap bekerja untuk transaksi yang sudah terlanjur dibuat.
- Refund VA dirutekan manual (bank transfer) dengan event `manual_refund_routed`; e-wallet/kartu memakai API refund Midtrans; chargeback membuka `dispute_status=open` + audit event.
- Detail kontrak, checklist SAQ-A tahunan, insiden token/secret/chargeback, dan smoke test wajib ada di runbook tersebut; jangan aktifkan `PAYMENT_CARD_3DS_ENABLED` sebelum review SAQ-A dan verifikasi Snap 3DS selesai.

## 11a. Self Order QR Meja Runbook

Aktivasi, operasi QR meja (generate/regenerate/revoke, token sekali tampil), alur konfirmasi/tolak kasir beserta kode konflik stabil, rotasi `SELF_ORDER_TRACKING_HMAC_KEY`, query monitoring, dan kill switch didokumentasikan di [`self-order-runbook.md`](self-order-runbook.md).

- Flag global `SELF_ORDER_ENABLED` default `false`; halaman publik `/order/:token` dan `/api/v1/public/self-order/*` tanpa Sanctum/CSRF dengan rate limit per IP+token serta security headers publik. Workbox mengecualikan `/order/` dan `/api/v1/public/self-order/` dari cache/fallback.
- QR plaintext hanya dikembalikan sekali saat generate/regenerate; server menyimpan hash SHA-256. Regenerate mencabut QR lama seketika; jangan menyimpan token QR di log/analytics. `self_order_events` append-only untuk audit.
- Kill switch: matikan `SELF_ORDER_ENABLED` (global) atau toggle outlet, lalu reload app/worker/scheduler; data request/QR tetap utuh untuk audit.

## 12. Follow-up di Luar Dokumen Ini

- Registry image + workflow release/tagging + deployment otomatis.
- Manifests produksi/orchestrator dan secret manager.
- `route:cache` belum bisa karena closure route di `routes/web.php`; saat ini memakai `config:cache`.
- Plan A Laravel Horizon + dashboard `/horizon`: aktifkan hanya setelah rilis Horizon mendukung Laravel 13; gate wajib admin aktif tanpa bypass `APP_ENV`, `HORIZON_DASHBOARD_ENABLED=false` default.
