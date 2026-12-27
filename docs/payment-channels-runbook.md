# Multi-Channel Payment Gateway & PCI SAQ-A Runbook (`PRD-SR-PAY-003 v1.1`)

Runbook ini melengkapi [`deployment.md`](deployment.md) untuk channel remote **Virtual Account (VA)**, **E-Wallet deeplink**, dan **Kartu online 3DS**, termasuk batas kepatuhan **PCI DSS SAQ-A** dan langkah aktivasi/smoke test.

> Catatan CP0: verifikasi langsung ke Midtrans Sandbox live dengan kredensial nyata belum dijalankan pada lingkungan pengembangan ini (tidak ada kredensial/jaringan provider). Implementasi mengikuti kontrak HTTP/Snap resmi + mock kontrak di test (`RemoteChannelMidtransTest`, `RemotePaymentLinkApiTest`). Sebelum flag channel diaktifkan di produksi, selesaikan **§4 Smoke Test Aktivasi** di Sandbox dengan kredensial asli.

## 1. Ruang Lingkup & Feature Flag

Semua channel remote **default nonaktif** dan diaktifkan global lewat environment backend:

| Env | Default | Arti |
|---|---|---|
| `PAYMENT_VA_ENABLED` | `false` | Izinkan pembuatan link/channel Virtual Account. |
| `PAYMENT_VA_BANKS` | `bca,bni,bri,permata,mandiri` | Daftar bank VA yang ditawarkan ke pelanggan. |
| `PAYMENT_VA_EXPIRY_MINUTES` | `1440` | Batas waktu sesi VA (dibatasi juga oleh `payment_links.expires_at`). |
| `PAYMENT_EWALLET_ENABLED` | `false` | Izinkan E-Wallet deeplink/QR. |
| `PAYMENT_EWALLET_PROVIDERS` | `gopay,shopeepay` | Provider e-wallet yang ditawarkan. |
| `PAYMENT_EWALLET_EXPIRY_MINUTES` | `15` | Batas waktu sesi e-wallet. |
| `PAYMENT_CARD_3DS_ENABLED` | `false` | Izinkan kartu online via Snap redirect + 3DS/FDS. |
| `PAYMENT_CARD_EXPIRY_MINUTES` | `60` | Batas waktu halaman Snap kartu. |
| `PAYMENT_MIDTRANS_SNAP_BASE_URL` | `https://app.sandbox.midtrans.com` | Base URL Snap; produksi `https://app.midtrans.com`. |
| `PAYMENT_LINK_PUBLIC_BASE_URL` | `FRONTEND_POS_URL` | Origin publik halaman `/pay/:token` (mis. `https://pos.example.com`). |
| `PAYMENT_LINK_DEFAULT_TTL_MINUTES` | `1440` | TTL default link publik. |
| `PAYMENT_ALLOWED_REDIRECT_HOSTS` | `app.sandbox.midtrans.com,app.midtrans.com,api.sandbox.midtrans.com,api.midtrans.com,simulator.sandbox.midtrans.com` | Allowlist host URL redirect/QR dari provider. |
| `PAYMENT_ALLOWED_DEEPLINK_SCHEMES` | `https,gojek,shopeeid` | Allowlist scheme deeplink e-wallet. |

Syarat outlet:

- `outlet_payment_settings.gateway_enabled = true` dengan `gateway_provider` (`midtrans`/`sandbox`) dan `credential_profile_key` yang cocok dengan `config/payments.php` (`profiles.*.provider`).
- `sandbox` tetap ditolak di produksi (`422 sandbox_forbidden_in_production`).
- Channel hanya muncul di link jika flag channel global aktif dan termasuk `payment_links.allowed_channels`.

Urutan aktivasi yang disarankan: **VA → E-Wallet → Kartu 3DS**, masing-masing di satu outlet canary, pantau minimal beberapa hari transaksi sebelum rollout penuh. Untuk mematikan channel baru, set flag ke `false` + `config:cache` + reload app/worker/scheduler: link/intent yang sudah ada tetap dapat diselesaikan lewat webhook dan halaman publik tetap menampilkan status, tetapi pembuatan link/initiate channel baru ditolak.

## 2. Model Operasional Singkat

- **Link publik** (`payment_links`): hanya `token_hash` SHA-256 yang disimpan; token asli dikembalikan sekali saat create/reissue (response/URL) dan tidak dapat dipulihkan. Status `active → paid|expired|cancelled`; partial unique index memastikan maksimal satu link aktif per order. Reissue hanya untuk link `expired`; cancel membatalkan order `awaiting_remote_payment` yang belum dibayar.
- **Order remote** dibuat saat link dibuat (`status = awaiting_remote_payment`, `is_remote_order=true`, `cashier_shift_id=NULL`, `completed_at=NULL`, `stock_plan` sudah dibekukan). Tidak membutuhkan shift kasir.
- **Payment intent remote** (`source_type=payment_link`, `is_shift_bound=false`, `cashier_shift_id=NULL`) memiliki status `pending → pending_review → captured|failed|expired|cancelled → settled`. Hanya satu intent `pending`/`pending_review` aktif per link/order.
- **3DS/FDS**: webhook `capture` + `fraud_status=challenge` masuk `pending_review` dan **tidak menulis** `captured_amount`/`captured_at` (dijaga constraint + trigger). `accept`/`settlement` membawa ke `captured` lalu settle; `deny` menjadi `failed`. Metadata kartu hanya `masked_card`, `card_type`, `card_bank`, `approval_code` (write-once).
- **Chargeback/dispute**: webhook chargeback membuka `dispute_status='open'` (hanya pada intent captured/settled/unsettled) dan menambah `payment_channel_events` append-only (`chargeback_received`), lalu dispatch BO `needs_attention`.
- **Settlement remote** terjadi di webhook/dispatch: order existing dilengkapi `order_payments` (`va|ewallet|card_3ds`, `provider=midtrans|sandbox`), lalu `OrderCompletionService::complete` menjalankan `SALE_OUT` dalam nested transaction (SAVEPOINT). Bila stok kurang/baseline WAC terblokir: order tetap `completed`, `inventory_deduction_status='deferred'`, `sync_review_status='needs_review'`, event `stock_deferred`; admin/manager retry lewat `POST /backoffice/orders/{order}/retry-stock` (atau `/retry-stock-deduction`). `suppress_kds` menahan tiket KDS sampai `POST /backoffice/orders/{order}/release-kds`.
- **Refund**: `VA` diarahkan ke **manual bank transfer** (`manual_refund_required`, event `manual_refund_routed`, selesaikan via `POST /backoffice/payments/refunds/{uuid}/resolve-manual`); `ewallet`/`card_3ds` memakai `RemoteChannelGatewayInterface::refund` (Midtrans Core `/v2/{order_id}/refund`). Resource refund menyertakan `payment_method`, `channel_provider`, `refund_routing` (`manual|gateway`).
- **Scheduler**: `payment:reconcile-remote` berjalan tiap menit (`withoutOverlapping(2)->onOneServer()`) untuk expire link/`pending`/`pending_review` remote, polling status provider, dan menangkap late capture. `payment:intents:expire` dibatasi hanya intent in-shift QRIS (`is_shift_bound=true`, `payment_method=qris`); blocker shift/Open Bill juga memfilter `is_shift_bound=true`.
- **Laporan**: order remote (`cashier_shift_id=NULL`) memakai `leftJoin` pada laporan shift/post-close; `by_payment_method` mengelompokkan `va/ewallet/card_3ds` pada `provider_group='remote'`; laporan memberi `remote` group pada laporan shift. `payment_views` tetap memisahkan order/revenue dan gateway cashflow.
- **Ops health**: `ops:health` / `GET /backoffice/ops/health` menyertakan `checks.payment_channels` (`flags` + counters `links_active`, `intents_pending`, `intents_pending_review`, `intents_unsettled`, `disputes_open`).

### Endpoint utama

- BO: `GET/POST /api/v1/backoffice/payment-links`, `GET /{id}`, `GET /{id}/events`, `POST /{id}/cancel`, `POST /{id}/reissue`, `GET /api/v1/backoffice/payment-links/channels` (alias `/payments/remote-channels`), `POST /backoffice/orders/{order}/retry-stock-deduction|retry-stock|release-kds`. Role `admin|manager` + `outlet.context`.
- POS staff: route yang sama di bawah `/api/v1/pos/payment-links*` (role `admin|manager|cashier`, `outlet.context`, tanpa `pos.shift`).
- Publik (tanpa Sanctum/CSRF, token = kredensial): `GET /api/v1/public/pay/{token}`, `POST /api/v1/public/pay/{token}/intents` (header `Idempotency-Key`), `GET /intents/{uuid}`, `POST /intents/{uuid}/refresh`, `POST /intents/{uuid}/cancel`. Rate limit `public-pay-read` 30/menit/IP dan `public-pay-initiate` 10/menit/IP.
- Midtrans webhook tetap memakai endpoint lama `POST /api/v1/webhooks/payments/{provider}/{profile}` (signature dual-secret).

## 3. Alert & Query Operasional

```sql
-- 1) Intent kartu menunggu review FDS
SELECT COUNT(*) FROM payment_intents WHERE status = 'pending_review';

-- 2) Dispute/chargeback terbuka
SELECT COUNT(*) FROM payment_intents WHERE dispute_status = 'open';

-- 3) Link aktif yang sudah lewat expiry (scheduler terlambat)
SELECT COUNT(*) FROM payment_links WHERE status = 'active' AND expires_at <= NOW();

-- 4) Order remote selesai tapi stok masih deferred
SELECT COUNT(*) FROM orders
WHERE is_remote_order = true AND status = 'completed'
  AND inventory_deduction_status = 'deferred';

-- 5) Intent remote gagal membuat charge (provider error/URL allowlist)
SELECT COUNT(*) FROM payment_intents
WHERE source_type = 'payment_link' AND status = 'failed'
  AND created_at >= NOW() - INTERVAL '15 minutes';

-- 6) Refund VA manual yang belum selesai
SELECT COUNT(*) FROM payment_refunds r
JOIN payment_intents i ON i.id = r.payment_intent_id
WHERE i.payment_method = 'va' AND r.status = 'manual_refund_required';

-- 7) Event keamanan/channel terbaru
SELECT event_type, COUNT(*) FROM payment_channel_events
WHERE created_at >= NOW() - INTERVAL '1 day' GROUP BY event_type;
```

Alert juga untuk `stock_deferred`, `fds_denied`, `chargeback_received`, lonjakan `invalid_gateway_url`, serta scheduler `payment:reconcile-remote` yang gagal/log error.

## 4. Smoke Test Aktivasi (Wajib Sebelum Go-Live Channel)

Lakukan di Sandbox dengan kredensial asli (Server Key, Client Key, Snap, Signature Secret Key, webhook terdaftar):

1. Set profile `midtrans_default` Sandbox, `PAYMENT_MIDTRANS_BASE_URL=https://api.sandbox.midtrans.com`, `PAYMENT_MIDTRANS_SNAP_BASE_URL=https://app.sandbox.midtrans.com`, `gateway_enabled=true`, `gateway_provider=midtrans` di 1 outlet staging; nyalakan satu channel pada satu waktu.
2. **VA**: buat link via BO `/finance/payment-links` atau API, buka `/pay/:token` tanpa login, pilih bank, pastikan nomor VA / Mandiri biller+bill key tampil; bayar di simulator Sandbox; pastikan webhook `settlement` menandai intent `settled`, link `paid`, order `completed`, `SALE_OUT` satu kali, dan refund VA masuk `manual_refund_required`.
3. **E-Wallet**: pilih GoPay/ShopeePay, pastikan deeplink/QR memakai host/scheme allowlist; selesaikan di simulator; ulangi cek webhook + refund API.
4. **Kartu 3DS**: pilih kartu, pastikan redirect ke `app.sandbox.midtrans.com` (Snap), uji kartu challenge Sandbox: webhook `capture`+`challenge` → `pending_review` dengan `captured_amount`/`captured_at` NULL, lalu `accept` → `settled`; uji `deny` → `failed`; cek metadata `masked_card/card_type/card_bank/approval_code` tersimpan dan tidak ada PAN/CVV.
5. **Chargeback/refund**: uji notifikasi chargeback Sandbox (dispute `open` + event), refund penuh/parsial e-wallet/kartu, dan replay webhook idempoten.
6. **Expiry/cancel**: buat link TTL pendek, tunggu `payment:reconcile-remote` menandai link/intent expired; reissue link baru; cancel link aktif dan pastikan order `cancelled`.
7. **Stok/KDS**: kosongkan stok bahan lalu bayar remote; pastikan order `completed` + `inventory_deduction_status=deferred` + event `stock_deferred`; isi stok dan retry dari BO; uji `suppress_kds` + release KDS.
8. **Scheduler & health**: `php artisan schedule:list`, `php artisan payment:reconcile-remote`, `php artisan ops:health --json`; pastikan `payment_channels` melaporkan flag/counter.
9. **Keamanan**: kirim URL redirect/deeplink di luar allowlist (mock/provider test) → `422 invalid_gateway_url`, intent `failed`; pastikan token link tidak muncul di log/DB plaintext (`token_hash` saja), `qr_string`/`qr_image_url` tidak bocor ke BO, response publik tidak memuat secret/PAN/CVV.

## 5. PCI DSS SAQ-A Runbook

### 5.1 Batas SAQ-A (Cardholder Data Environment)

SelaRasa dirancang **SAQ-A** untuk kartu online:

- **Tidak pernah menerima, memproses, menyimpan, atau meneruskan PAN, CVV/CVC, track data, PIN, atau expiry kartu.** Tidak ada field kartu di POS/BO/halaman publik/API; backend tidak memiliki endpoint input kartu.
- Kartu online hanya memakai **Midtrans Snap hosted redirect** (`credit_card.secure=true`, `enabled_payments=['credit_card']`). Pelanggan memasukkan data kartu di domain Midtrans (di luar origin SelaRasa), lalu kembali ke `/pay/:token?status=return`.
- SelaRasa hanya menyimpan metadata non-sensitif dari webhook: `masked_card` (mis. `481111-1114`), `card_type`, `card_bank`, `approval_code`, `fraud_status`, `dispute_status`, nominal, dan ID transaksi/provider. `PaymentPayloadSanitizer` membuang key sensitif (`pan`, `card_number`, `cvv`, `cvc`, `expiry*`, `signature*`, `token`, `qr_string`, secret).
- Frontend publik tidak memuat SDK kartu/iframe entry PAN; tombol kartu hanya berupa link keluar ke `redirect_url` yang sudah lolos allowlist host HTTPS.

Jika suatu saat ada kebutuhan menampilkan form kartu di dalam SelaRasa atau menerima PAN/CVV di server/iframe sendiri, **berhenti**: itu memperluas scope menjadi SAQ-A-EP/SAQ-D dan wajib penilaian compliance terpisah.

### 5.2 Kontrol Wajib

- **TLS/HTTPS** untuk API, POS, BO, halaman `/pay/:token`, dan callback; HSTS di reverse proxy; cookie sesi `Secure` + `SameSite=Lax`.
- **Allowlist URL & skema**: `PAYMENT_ALLOWED_REDIRECT_HOSTS`/`PAYMENT_ALLOWED_DEEPLINK_SCHEMES` wajib berisi host resmi Midtrans + simulator staging saja; jangan longgarkan ke wildcard/domain umum. Service memvalidasi setiap `redirect_url`, `deeplink_url`, `qr_url` sebelum disimpan/ditampilkan; URL gagal → `422 invalid_gateway_url`.
- **Token publik**: hanya `token_hash` SHA-256 di DB; token plaintext hanya dikembalikan sekali saat create/reissue, tidak dicatat di log/event/analytics; halaman `/pay/` dan `/api/v1/public/pay/` dikecualikan dari Workbox precache/navigate fallback (NetworkOnly/denylist), rate-limited, dan tidak memakai cookie sesi staf.
- **Sanitasi log & payload**: jangan log request/response mentah provider, PAN, CVV, token, server/client/signature secret, atau URL bertoken. `payment_events.sanitized_payload` sudah disanitasi; `payment_channel_events.payload` hanya metadata aman. Secret hanya di environment/secret manager, tidak di DB/image/API response.
- **Webhook**: verifikasi signature Midtrans constant-time (`WebhookSignatureVerifier`, dual-secret); endpoint publik tanpa auth session tetapi signature wajib; replay idempoten via unique provider event; periksa ukuran/depth JSON; tolak signature/secret salah dengan `401` generik.
- **Least privilege & RBAC**: BO link/channel hanya `admin`/`manager`; halaman publik hanya membaca link dari token; jangan tampilkan `instruction_payload`/`qr_string` QRIS ke BO.
- **Patch & akses**: dependency backend/frontend di-audit (`composer audit`, CI build), akses server/DB/secret manager berbasis peran + MFA, perubahan konfigurasi Midtrans/Snap lewat change log.
- **Vulnerability management**: review tahunan SAQ-A, scan dependency, review CSP/reverse-proxy; catat evidence (konfigurasi TLS, allowlist, RBAC, hasil smoke test, review log).

### 5.3 Insiden

- **Token link bocor**: `POST /backoffice/payment-links/{id}/cancel` (atau expire/reissue) link terkait; rotasi log/access; jika link sudah dibayar, jangan batalkan paksa—ikuti SOP refund/chargeback.
- **Secret provider bocor**: rotasi Server/Client/Signature Secret Key di Midtrans dan env, `config:cache`, reload app/worker/scheduler; pantau `401` webhook dan transaksi anomal.
- **Chargeback/fraud**: intent `dispute_status=open` + dispatch `needs_attention`; kumpulkan bukti order (`order_payments`, event channel, mask kartu, approval code), tanggapi di dashboard Midtrans; jangan mengubah snapshot order.
- **Dugaan PAN/CVV masuk log/DB**: isolasi bukti, hapus/purge log/row terdampak sesuai kebijakan insiden, evaluasi apakah scope PCI berubah, libatkan tim compliance/acquirer.

### 5.4 Checklist SAQ-A Go-Live

- [ ] Tidak ada field/endpoint/form PAN/CVV di SelaRasa (`grep`/review); kartu hanya redirect Snap.
- [ ] `PAYMENT_CARD_3DS_ENABLED=true` hanya setelah Snap production aktif + 3DS/FDS terverifikasi.
- [ ] Allowlist host/skema ketat (tanpa wildcard), CSP/reverse-proxy mengizinkan hanya domain Midtrans yang diperlukan.
- [ ] TLS/HSTS aktif di semua origin; cookie sesi Secure; halaman publik tanpa session cookie staf.
- [ ] Log terbukti bebas PAN/token/secret (review sample log webhook & aplikasi).
- [ ] Webhook signature dual-secret + fallback nonaktif di produksi; monitoring `401` aktif.
- [ ] Smoke test §4 lulus di Sandbox dengan kredensial nyata; hasil dilampirkan ke change ticket.
- [ ] Runbook insiden & kontak Midtrans tersedia; backup/restore pernah diuji.
- [ ] SAQ-A tahunan ditandatangani penanggung jawab dan disimpan bersama evidence.

## 6. Rollback / Kill-Switch Channel

1. Set `PAYMENT_VA_ENABLED=false`, `PAYMENT_EWALLET_ENABLED=false`, `PAYMENT_CARD_3DS_ENABLED=false` sesuai channel terdampak; `php artisan config:cache`; reload `app`+`worker`+`scheduler`.
2. Jangan hapus tabel/migrasi; biarkan webhook, refund, dan scheduler tetap berjalan untuk menyelesaikan link/intent yang sudah ada. Halaman publik tetap menampilkan status/instruksi pending; channel picker menolak channel nonaktif (`422 channel_disabled`).
3. Bila masalah pada Snap/allowlist: blokir card channel lebih dulu, arahkan pelanggan memakai VA/e-wallet, periksa alert `invalid_gateway_url`.
4. Rollback image mengikuti [`deployment.md` §9](deployment.md); migrasi bersifat expand/contract dan tidak me-drop kolom/tabel baru.
