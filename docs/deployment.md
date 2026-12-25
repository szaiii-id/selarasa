# Deployment Guide & Runbook

Dokumen ini adalah acuan operasional SelaRasa: build/release image, konfigurasi runtime, scheduler, backup/restore, observability, SOP insiden pembayaran, rotasi secret, checklist go-live Midtrans, dan rollback.

## 1. Status Repository Saat Ini

Repository sudah menyertakan target produksi dan CI build image:

| Bagian | Kondisi aktual |
|---|---|
| `frontend-pos/dockerfile`, `frontend-back-office/dockerfile` | Multi-stage `node:24-alpine`: `dev` (Vite dev server untuk compose lokal), `build` (`npm ci` + `npm run build`), `prod` (default, `nginx:alpine` menyajikan `dist/` + SPA fallback). |
| `backend/dockerfile` | Image `dunglas/frankenphp:php8.4` + ekstensi PHP; `COMPOSER_FLAGS` dapat diisi `--no-dev` untuk produksi; `HEALTHCHECK` ke `/up`. |
| `backend/docker/entrypoint.sh` | Production: `config:cache`, `migrate --force`, lalu `frankenphp run`. Seeding hanya jika `RUN_SEEDERS=true` (jangan di produksi). |
| `.github/workflows/docker-build.yml` | Build 3 image produksi pada PR/push `main`; **belum push ke registry**. |
| `docker-compose.yml` | Lingkungan pengembangan lokal: backend `:8000`, backend_test `:8001`, POS `:5173`, Back Office `:5174`, Postgres `:5432`, PgBouncer `:6432`, Redis `:6379`. Bukan topologi produksi. |
| Rollback | Runbook ada di dokumen ini; image belum diberi tag rilis/registry. |

Health endpoint: `GET /up` (Laravel health).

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
- `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`
- **`CACHE_STORE=redis` wajib** untuk produksi: dipakai rate limiter, cache, dan koordinasi `onOneServer()` scheduler antar-replica/container. Jangan gunakan `file`/`array` untuk produksi.
- `LOG_CHANNEL=stderr` (atau stack JSON yang dikirim ke log platform) agar log terstruktur dengan `X-Request-Id` dapat dikumpulkan terpusat. Default `.env.example` `LOG_STACK=single` harus diubah di produksi.
- Payment gateway:
  - `PAYMENT_SANDBOX_DEFAULT_WEBHOOK_PROFILE`, `PAYMENT_SANDBOX_SERVER_KEY`, `PAYMENT_SANDBOX_CLIENT_KEY`, `PAYMENT_SANDBOX_WEBHOOK_SECRET`
  - `PAYMENT_MIDTRANS_DEFAULT_WEBHOOK_PROFILE` (boleh kosong; lihat di bawah)
  - `PAYMENT_MIDTRANS_BASE_URL`, `PAYMENT_MIDTRANS_IS_PRODUCTION`
  - `PAYMENT_MIDTRANS_SERVER_KEY`, `PAYMENT_MIDTRANS_CLIENT_KEY`
  - `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY`
  - `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK` (produksi: `false`)
  - `PAYMENT_MIDTRANS_ACQUIRER` (`gopay` default atau `airpay shopee`)
  - `PAYMENT_REFUND_PROCESSING_SLA_HOURS`
- Sejak perubahan Access Keys Midtrans 28 Oktober 2026, verifikasi signature webhook memakai **Signature Secret Key** (`PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY`) yang dapat berbeda dari Server Key API. Di steady state `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK=false`; flag hanya boleh `true` sementara saat rotasi dan pemakaian fallback server-key dicatat `Log::warning`.
- Bila `PAYMENT_MIDTRANS_DEFAULT_WEBHOOK_PROFILE` kosong (default), daftarkan **Payment Notification URL dengan profil eksplisit**:
  `https://<api-host>/api/v1/webhooks/payments/midtrans/{profile}` — misalnya `.../api/v1/webhooks/payments/midtrans/midtrans_default`.
  URL tanpa profil akan gagal `401` dan Midtrans akan retry gagal.
- `sandbox` provider/profil ditolak di produksi (`422 sandbox_forbidden_in_production`).

### Alur Start Container

`backend/docker/entrypoint.sh`:

1. `APP_ENV=production` → `php artisan config:cache` (non-produksi: clear cache).
2. `php artisan migrate --force` — skema terbaru sebelum server menerima trafik.
3. Seeding demo hanya bila `RUN_SEEDERS=true` (compose lokal); **jangan aktifkan di produksi**.
4. `frankenphp run` di `:8000`.

Catatan multi-replica:

- Jangan menjalankan `migrate --force` di setiap replica; jalankan sekali sebagai one-off job (`docker run --rm ... php artisan migrate --force`) dan pertahankan migrasi backward-compatible (expand/contract).
- `QUEUE_CONNECTION=database` disiapkan tetapi belum ada job antrean; belum perlu worker. Saat nanti ada job, jalankan `php artisan queue:work --tries=3` sebagai proses terpisah.
- Upload file disimpan di `storage/app`; mount volume persisten.
- Terminate TLS di reverse proxy/ingress; FrankenPHP mendengarkan HTTP `:8000`.

### Scheduler Payment Gateway (Wajib)

Jalankan cron/scheduler sidecar setiap menit:

```cron
* * * * * php artisan schedule:run >> /dev/null 2>&1
```

Tiga command pemulihan (`payment:intents:expire`, `payment:intents:retry-settlement`, `payment:refunds:sync`) dijadwalkan `everyMinute()` dengan:

- `withoutOverlapping(5)` — overlap lock berlaku **5 menit**, bukan default 1440 menit, agar lock tidak mengunci 24 jam bila container mati mendadak;
- `onOneServer()` — hanya satu replica yang menjalankan tiap command; **mensyaratkan `CACHE_STORE=redis`** yang dipakai bersama seluruh replica (bukan `file`/`array`);
- `onFailure(...)` — kegagalan command dicatat `Log::error` terstruktur (`command`, `context`, `failed_at`) tanpa secret/PII.

Semua HTTP call Midtrans memakai `connectTimeout=5` detik dan `timeout=15` detik, dan pemrosesan per-intent/per-refund memakai transaksi/lock baris; jaga monitoring durasi command bila antrean besar. Verifikasi jadwal dengan `php artisan schedule:list`.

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
- **Uptime**: monitor `GET /up` dan halaman frontend.
- **Heartbeat cron**: aplikasi belum memiliki endpoint heartbeat internal. Gunakan monitor eksternal (mis. healthchecks.io/dead-man switch): ping dari wrapper cron setelah `php artisan schedule:run`, atau pastikan scheduler sidecar memancarkan heartbeat tiap menit; alert bila tidak ada heartbeat > 2 menit.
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

## 7. Rotasi `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY`

Batasan kode saat ini: profil kredensial hanya menyimpan **satu** `signature_secret_key` aktif. Belum ada dukungan dual-secret (menerima secret lama dan baru sekaligus). Fallback yang tersedia hanya `server_key` bila secret kosong atau flag `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK=true`; ini bukan dual-secret dan default produksi harus `false`.

Prosedur yang jujur sesuai kemampuan saat ini (menerima kemungkinan 401 sementara, jangan menjanjikan zero-401):

1. Pilih jendela maintenance singkat; siapkan akses Dashboard Midtrans dan environment secret manager.
2. Ganti **Signature Secret Key** di Dashboard Midtrans.
3. Perbarui `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY` di semua replica backend.
4. Terapkan konfigurasi: `php artisan config:cache` (jika config di-cache) lalu rolling restart seluruh replica; pastikan tidak ada replica yang tertinggal dengan secret lama.
5. Pantau log `401` webhook Midtrans dan antrean `payment_events`. Notifikasi yang gagal akan di-retry Midtrans; setelah secret konsisten, verifikasi dengan transaksi kecil di outlet canary.
6. Untuk intent yang belum masuk/terlewat, jalankan `php artisan payment:intents:expire` / `payment:intents:retry-settlement` atau refresh status dari POS (`fetchStatus`), dan pastikan tidak ada order/stock yang dobel.
7. Jika memerlukan fallback sementara server-key, aktifkan flag hanya sementara, pantau `Log::warning`, lalu matikan kembali (`false`) setelah rotasi selesai.

Dual-secret (menerima secret lama + baru bersamaan) dapat dipertimbangkan sebagai perubahan kode terpisah bila nanti dibutuhkan rotasi tanpa 401.

## 8. Checklist Go-Live Midtrans Produksi

Jangan set `gateway_enabled=true` di produksi sebelum seluruh checklist ini selesai:

- [ ] Kredensial **production** terpisah dari Sandbox: `PAYMENT_MIDTRANS_IS_PRODUCTION=true`, base URL produksi, Server/Client Key produksi, Signature Secret Key produksi.
- [ ] `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK=false`.
- [ ] URL webhook eksplisit `https://<api-host>/api/v1/webhooks/payments/midtrans/{profile}` terdaftar di Dashboard Midtrans.
- [ ] `CACHE_STORE=redis` aktif dan `schedule:run` berjalan tiap menit dengan heartbeat monitor.
- [ ] Backup harian + restore drill pernah berhasil; RPO/RTO terisi.
- [ ] Alerting `captured_unsettled`, `needs_attention`, refund `processing`, dan `401` webhook aktif.
- [ ] Konfirmasi tertulis Midtrans terkait **MDR BI 0% untuk transaksi ≤ Rp100.000** (jika diklaim) dan tarif MDR final; masukkan tarif di menu Tarif MDR.
- [ ] Konfirmasi **acquirer QRIS produksi** (`gopay` atau `airpay shopee`) dan dukungan partial refund; flag refund tetap `false` sampai disetujui.
- [ ] Uji terkontrol (sandbox/staging) termasuk settlement, cancel, expire, refund, replay webhook, dan `captured_unsettled` selesai.
- [ ] **Canary rollout**: aktifkan `gateway_enabled=true` hanya di **1 outlet kecil** dengan nominal riil kecil; pantau transaksi, webhook, order, `SALE_OUT`, MDR, dan alert minimal beberapa hari kerja sebelum rollout outlet lain.
- [ ] Siapkan rollback: bisa mematikan `gateway_enabled` per outlet tanpa menghapus data intent/order/ledger.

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

Compose lokal tetap memakai target `dev` dan bind mount source untuk hot reload; backend menyalakan `RUN_SEEDERS=true` berisi akun demo. Jangan pakai konfigurasi seed/password demo di produksi.

## 11. Follow-up di Luar Dokumen Ini

- Registry image + workflow release/tagging + deployment otomatis.
- Manifests produksi/orchestrator dan secret manager.
- `route:cache` belum bisa karena closure route di `routes/web.php`; saat ini memakai `config:cache`.
- Endpoint heartbeat internal (saat ini memakai monitor eksternal).
