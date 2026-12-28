# Runbook Self Order QR Meja (`PRD-SR-SO-001 v1.1`)

Runbook operasional untuk aktivasi, pengelolaan QR meja, dan penanganan insiden keamanan
Self Order QR Meja. Self Order MVP hanya untuk dine-in: tamu memindai QR, mengirim pesanan
**staging**, kasir mengonfirmasi atau menolak, lalu pesanan masuk Open Bill + KDS. Pembayaran
tetap di kasir.

## 1. Aktivasi

### Prasyarat global

1. Pastikan backend memakai HTTPS publik dan `FRONTEND_POS_URL` mengarah ke origin POS publik.
2. Isi environment backend (contoh di `backend/.env.example`):
   - `SELF_ORDER_ENABLED=true` — feature flag global. Default `false`; backend menolak
     halaman menu dengan `403 self_order_disabled` bila false.
   - `SELF_ORDER_PUBLIC_BASE_URL=https://pos.example.com` — origin yang dicetak ke QR. Bila
     kosong, fallback ke `FRONTEND_POS_URL`. Jangan pernah memakai header `Host` request.
     Produksi wajib `https://` (`422 self_order_public_url_insecure`).
   - `SELF_ORDER_TRACKING_HMAC_KEY=<minimal 32 byte acak>` — kunci HMAC untuk token tracking
     tamu yang deterministik. Bila kosong, fallback ke `APP_KEY`. Setelah production roll-out
     sebaiknya tetapkan kunci khusus dan simpan di secret manager.
3. Jalankan `php artisan config:cache` lalu reload app/worker/scheduler. Pastikan `php artisan schedule:list` memuat `self-order:expire-pending` setiap menit (`withoutOverlapping(2)`, `onOneServer()`).
4. Pastikan migrasi berjalan (`php artisan migrate --force`): `public_id` UUID pada tabel
   katalog, `outlet_self_order_settings`, `table_qr_tokens`, `self_order_requests`,
   `self_order_request_items`, `self_order_events`, serta kolom penanda
   `open_bill_items.self_order_request_id` dan `kds_tickets.is_self_order`.
5. Di Back Office buka **Self Order QR → Pengaturan** (admin):
   - aktifkan **Aktifkan Self Order di outlet ini**;
   - pilih **Channel penjualan** direct yang aktif di outlet (disarankan channel dine-in);
   - atur batas pending per meja (1–10), maks. baris item per request (1–100), dan TTL
     request (5–180 menit). Konfirmasi kasir wajib aktif di MVP
     (`self_order_require_confirmation=false` ditolak `422`).

### Verifikasi cepat

```bash
# backend siap
curl -fsS https://api.example.com/up

# menu publik dengan token QR yang baru dibuat (token hanya tampil sekali di BO)
curl -fsS -H 'Accept: application/json' \
  https://api.example.com/api/v1/public/self-order/<token>/menu | head
```

Respons menu harus memuat `table_label`, `is_accepting_orders`, `categories`, `products`
(hanya UUID `product_ref`/`variant_ref`/`modifier_ref`, tanpa ID internal/HPP/stok), dan
`pricing`. Pastikan respons memiliki header `Cache-Control: no-store`, `X-Robots-Tag:
noindex, nofollow`, dan `Referrer-Policy: no-referrer`.

Checklist operasional sebelum go-live outlet:

- [ ] Shift kasir dibuka pada jam operasional; tanpa shift aktif API menu mengembalikan
      `is_accepting_orders=false` dan submit ditolak `409 outlet_not_accepting_orders`.
- [ ] Meja aktif dan belum memiliki tagihan split/equal-split yang terkunci.
- [ ] QR sudah ditempel, dicetak dari modal BO (token plaintext tidak pernah ditampilkan
      lagi setelah modal ditutup; regenerate = QR lama langsung 404).
- [ ] Kasir dan supervisor memahami antrean **Self Order** di topbar POS:
      konfirmasi mengirim item ke Open Bill meja sebagai ronde baru + tiket KDS berbadge
      `Self Order`; tolak wajib alasan ≥ 5 karakter.
- [ ] Pelanggan memahami pembayaran dilakukan di kasir.

## 2. Operasi QR Meja

- **Generate / Regenerate**: BO **Self Order QR → Meja & QR** → tombol pada kartu meja.
  Server hanya menyimpan hash SHA-256 token; token plaintext dikembalikan sekali pada
  respons generate dan ditampilkan di modal (salin link, unduh PNG, atau cetak).
  Regenerate mencabut QR aktif lama dengan alasan `regenerated`; QR lama langsung tidak
  berlaku. Hanya admin yang dapat generate/regenerate/revoke; manager read-only;
  inventory tidak memiliki akses halaman/route.
- **Nonaktifkan QR**: tombol **Nonaktifkan QR** mencabut token aktif. Riwayat token tetap
  tersimpan (trigger PostgreSQL menolak DELETE dan perubahan identitas/token hash).
  QR tidak dapat diaktifkan kembali; buat QR baru untuk meja tersebut.
- **Meja nonaktif**: QR yang mengarah ke meja nonaktif ditolak generik
  `404 table_qr_not_found` (tidak membocorkan detail meja/outlet).
- **QR disalahgunakan / bocor**: nonaktifkan QR atau regenerate dari BO, lalu periksa
  `self_order_events` dan riwayat request untuk aktivitas mencurigakan. Token yang sudah
  dicabut tidak dapat dipakai lagi; tracking token tamu tetap valid hanya untuk request
  lama selama token QR aktif (status request mengikuti QR yang sama).
- **Outlet nonaktif**: semua mutasi Self Order ditolak `409 outlet_inactive`; admin tetap
  dapat membaca daftar meja/pengaturan/riwayat untuk audit.
- **Rotasi `SELF_ORDER_TRACKING_HMAC_KEY`**: tracking token diturunkan dari
  `HMAC-SHA256(secret, "so-track:v1|{table_qr_token_id}|{request_code}|{idempotency_key}")`.
  Rotasi kunci membuat token tracking lama tidak dapat diturunkan ulang dari replay
  idempotensi; request lama tetap dapat diakses tamu selama token tracking yang sudah
  diterima tersimpan (DB hanya menyimpan hash SHA-256). Lakukan rotasi bersamaan dengan
  pencabutan QR lama dan komunikasikan ke kasir.

## 3. Alur Kasir & Kegagalan

- Antrean POS `GET /api/v1/pos/self-orders` mengembalikan
  `{enabled: false, data: [], pending_count: 0}` bila fitur/outlet nonaktif; selain itu
  daftar request `pending_confirmation` yang belum kedaluwarsa.
- **Konfirmasi** (`POST /api/v1/pos/self-orders/{id}/confirm`) mengeksekusi ulang harga,
  pajak/service charge, ketersediaan item, dan soft-check stok di server. Bila harga
  berubah sejak submit → `409 price_changed_since_submit`; item habis/stok kurang →
  `422 item_unavailable`; request tetap `pending_confirmation` dan event
  `request_confirm_failed` tercatat. Minta tamu memindai ulang/memuat ulang menu.
- Konfirmasi membuat atau memakai ulang Open Bill meja, menambah item sebagai draft
  khusus Self Order, lalu fire hanya item Self Order sehingga draft kasir lain tidak ikut
  terkirim. Item menyimpan `self_order_request_id`; tiket KDS membawa `is_self_order=true`.
- Konflik yang ditolak tanpa mengubah request (tetap pending, dengan audit failure):
  - `409 open_bill_locked_by_split` — meja memiliki split group/equal-split share/parent.
  - `409 open_bill_channel_mismatch` — bill meja memakai sales channel berbeda.
  - `409 open_bill_has_pending_payment` — ada payment intent `pending`, `pending_review`,
    `captured`, `captured_unsettled` belum resolve, atau order `partially_paid`.
  - `409 self_order_invalid_state` / `self_order_request_expired` — request sudah
    diproses/kedaluwarsa oleh kasir lain atau waktu.
- **Tolak** (`POST /api/v1/pos/self-orders/{id}/reject`) wajib alasan 5–255 karakter;
  status menjadi `rejected`, alasan tampil ke tamu.
- Request yang melewati `request_ttl_minutes` di-lazy-expire menjadi `expired` saat
  diakses tamu/kasir atau saat antrean/riwayat dimuat.

## 4. Keamanan & Penyalahgunaan

- **Permukaan publik** `/api/v1/public/self-order/{token}` tidak memakai Sanctum/CSRF,
  dikecualikan dari CSRF stateful, dan dilindungi security headers publik
  (`no-store`, `noindex`, `no-referrer`) serta `RejectCardDataFields` (PCI guard).
  Rate limit: `public-self-order-read` 60/menit per IP; `public-self-order-submit`
  10/menit per `(token_hash + IP)` + 30/menit per IP (key memakai SHA-256 hash token QR,
  bukan plaintext token); `public-self-order-tracking` 30/menit per IP untuk status/cancel.
- **Data yang tidak boleh keluar**: menu publik hanya memakai UUID publik katalog; tidak
  pernah menampilkan ID internal, HPP/margin, stok detail, nama staf, data outlet sensitif,
  atau ID open bill. Status request hanya dapat dibaca dengan tracking token 64-hex milik
  request tersebut pada token QR yang sama.
- **Idempotensi**: submit wajib header `Idempotency-Key` (1–64 karakter). Replay payload
  sama mengembalikan `200` + status + tracking token yang sama; payload berbeda
  `422 idempotency_key_payload_mismatch`. Kunci submit unit (bukan token meja) disimpan
  bersama hash payload di `self_order_requests` (unik per `table_qr_token_id`).
- **Batas abuse**: `max_pending_per_table` (default 3), `max_items_per_request` (default
  30), qty per baris 1–99, catatan item 180 karakter, nama tamu 60, catatan pesanan 250.
  Batas pending dihitung ulang di dalam transaksi setelah lock `dining_tables` sehingga
  submit paralel tidak dapat melewati batas.
- **Audit append-only**: `self_order_events` menolak UPDATE/DELETE (trigger), mencatat
  `request_submitted`, `request_confirmed`, `request_rejected`, `request_cancelled_by_guest`,
  `request_expired`, `request_confirm_failed`, `price_changed_rejected`, serta event QR
  (`qr_generated`, `qr_regenerated`, `qr_revoked`). Jangan menghapus baris audit; bila
  perlu retensi, lakukan arsip terkontrol di luar aplikasi.
- **Kebocoran token QR**: cabut/regenerate QR dari BO; reserve token plaintext tidak
  tersimpan di server sehingga tidak bisa dipulihkan. Untuk investigasi gunakan
  `table_qr_tokens.token_hash` (SHA-256) dan `self_order_events`.

## 5. Monitoring & Query Insiden

`php artisan ops:health --json` menyertakan checks.self_order zero-secret: `enabled`, `active_qr_count`, `pending_confirmation_count` (warning bila fitur aktif tanpa QR aktif, fail bila query DB gagal tanpa membocorkan error). Monitoring scheduler: `php artisan schedule:list` memuat `self-order:expire-pending` setiap menit.

```sql
-- Request pending yang sudah lewat TTL (belum di-expire)
SELECT outlet_id, dining_table_id, COUNT(*)
FROM self_order_requests
WHERE status = 'pending_confirmation' AND expires_at <= NOW()
GROUP BY outlet_id, dining_table_id;

-- Antrean konfirmasi / penolakan gagal dalam 24 jam terakhir
SELECT event_type, payload->>'code' AS code, COUNT(*)
FROM self_order_events
WHERE created_at >= NOW() - INTERVAL '24 hours'
  AND event_type IN ('request_confirm_failed', 'price_changed_rejected')
GROUP BY 1, 2;

-- QR aktif per meja (partial unique index menjamin maksimal satu)
SELECT dining_table_id, COUNT(*)
FROM table_qr_tokens
WHERE status = 'active'
GROUP BY dining_table_id
HAVING COUNT(*) > 1;

-- Request tamu terbaru untuk satu meja (audit)
SELECT request_code, status, estimated_total, created_at, reviewed_at, reject_reason
FROM self_order_requests
WHERE dining_table_id = <id>
ORDER BY id DESC
LIMIT 20;
```

Respons pertama bila ada keluhan tamu "pesanan tidak masuk": periksa apakah request masih
`pending_confirmation` (kasir belum konfirmasi), ditolak dengan alasan, kedaluwarsa, atau
gagal konfirmasi dengan `request_confirm_failed` (harga/stok/split/payment). Jangan
mengubah status request langsung di database; selesaikan dari antrean POS/BO atau buat
request baru.

## 6. Rollback / Kill Switch

- **Nonaktifkan cepat**: set `SELF_ORDER_ENABLED=false` (global) atau matikan toggle outlet
  di BO. Menu publik langsung `403 self_order_disabled`, submit ditolak. Request pending
  tetap bisa ditolak/diabaikan; sebaiknya bersihkan antrean lewat POS sebelum menonaktifkan
  bila memungkinkan.
- **Matikan satu meja**: nonaktifkan QR meja atau nonaktifkan meja di master dining.
- **Rollback aplikasi**: kode Self Order bersifat aditif (tabel/kolom baru, `public_id`
  kolom baru); rollback image tidak menghapus data Self Order. Jangan rollback migrasi
  `add_public_ids_to_catalog_tables` saat aplikasi baru masih berjalan.
