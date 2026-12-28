# Spesifikasi Review — Self Order, Gambar Katalog, dan Redesign KDS

- **Status:** Gambar di Katalog **SELESAI** (`PRD-SR-CAT-001`, PR #81); Redesign KDS **SELESAI** (`PRD-SR-KDS-002 v1.1`, PR #82); Self Order QR Meja **SELESAI** (`PRD-SR-SO-001 v1.1`, PR #83)
- **Tanggal:** 27 Desember 2026 (diperbarui 28 Desember 2026)
- **Ruang lingkup:** POS + Back Office + API
- **Cara membaca:** setiap bagian berisi kondisi saat ini, masalah, spesifikasi usulan, acceptance criteria, dan pertanyaan yang perlu diputuskan sebelum implementasi.

## Ringkasan keputusan yang diminta

| # | Topik | Rekomendasi default | Perlu keputusan |
|---|---|---|---|
| 1 | Self order | Dine-in via QR meja, pesanan masuk Open Bill & KDS, bayar di kasir pada MVP | Ya: auto-fire ke dapur vs konfirmasi kasir, channel penjualan, aturan saat bill sudah split |
| 2 | Gambar katalog | Tampilkan gambar produk yang sudah didukung API di POS + lengkapi seeding/storage | Ya: sumber foto, gaya fallback, apakah perlu normalisasi/resize server |
| 3 | Redesign KDS | Ganti card-soup dark dashboard menjadi board 3 lane, tipografi besar, 1 aksi utama per tiket | Ya: tema gelap/terang, lane berbasis status vs stasiun, istilah `Bump` |

---

# 1. Self Order

> **Status implementasi: SELESAI (`PRD-SR-SO-001 v1.1`, PR #83).** MVP dine-in dengan **konfirmasi kasir wajib**:
> tamu memindai QR meja, memilih menu memakai UUID publik katalog (tanpa ID internal/HPP/stok), mengirim request staging,
> lalu kasir mengonfirmasi/menolak dari antrean POS. Konfirmasi memvalidasi ulang harga, channel, ketersediaan item,
> soft-check stok, dan konflik Open Bill/split/payment sebelum menambah item ke Open Bill meja sebagai ronde baru
> (item bertanda `self_order_request_id`, tiket KDS `is_self_order=true`).
>
> Implementasi kunci:
> - **Token QR & tracking:** `table_qr_tokens` menyimpan hash SHA-256 token plaintext (dikembalikan sekali saat generate/regenerate),
>   partial unique satu QR aktif per meja, trigger menolak DELETE/perubahan identitas dan hanya mengizinkan `active → revoked`;
>   `self_order_requests` menyimpan hash tracking token turunan `HMAC-SHA256("so-track:v1|{qr_id}|{request_code}|{idempotency_key}")`
>   dengan kunci `SELF_ORDER_TRACKING_HMAC_KEY` (fallback `APP_KEY`) dan hash payload untuk idempotensi (replay `200`, payload berubah `422`).
> - **Pengaturan outlet:** `outlet_self_order_settings` (`self_order_enabled` default false, `self_order_require_confirmation` wajib true,
>   channel direct aktif, `max_pending_per_table` 1–10, `max_items_per_request` 1–100, `request_ttl_minutes` 5–180, `version`).
>   Feature flag global `SELF_ORDER_ENABLED` default false; origin publik `SELF_ORDER_PUBLIC_BASE_URL` (fallback `FRONTEND_POS_URL`, wajib HTTPS produksi).
> - **API publik** `/api/v1/public/self-order/{token}` (GET status, GET `/menu`, POST `/quote`, POST `/requests`, GET `/requests/{trackingToken}`,
>   POST `/requests/{trackingToken}/cancel`; alias `/orders` tersedia) tanpa Sanctum/CSRF, dengan security headers publik, `RejectCardDataFields`,
>   rate limit `public-self-order-read` 60/menit per IP, `public-self-order-submit` 10/menit per `(token_hash + IP)` + 30/menit per IP (key memakai SHA-256 hash token QR), dan `public-self-order-tracking` 30/menit per IP.
> - **POS:** `GET /api/v1/pos/self-orders` (disabled → `{enabled:false,data:[],pending_count:0}`), `POST /{id}/confirm`, `POST /{id}/reject`;
>   topbar menampilkan tombol antrean + badge dan modal konfirmasi/tolak (alasan 5–255), dengan guard offline.
> - **Back Office:** `/self-order?tab=meja|pengaturan|riwayat` (admin editable, manager read-only, inventory 403; outlet nonaktif read-only);
>   halaman QR memakai pustaka `qrcode` client-side, modal token sekali tampil dengan salin link/unduh PNG/cetak.
> - **Keamanan & audit:** `self_order_events` append-only; konflik stabil `open_bill_locked_by_split`, `open_bill_channel_mismatch`,
>   `open_bill_has_pending_payment`, `price_changed_since_submit`, `item_unavailable`, `table_pending_limit_reached`, `self_order_invalid_state`;
>   lock order konfirmasi `cashier_shifts → dining_tables → table_qr_tokens → open_bill_groups → open_bills → payment_intents →
>   self_order_requests → orders → catalog → raw_materials → outlet_ingredients`.
> - **Runbook:** aktivasi, operasi QR, dan insiden keamanan ada di [`self-order-runbook.md`](self-order-runbook.md).

## 1.1 Kondisi saat ini

Yang **sudah ada**:

- POS kasir: `/home` (katalog + checkout) dan `/tables` (meja + Open Bill).
- Open Bill per meja dengan grup aktif, split bill, equal split, merge, move table, fire round, void, recall.
- KDS menerima tiket dari Open Bill/Order dan menampilkan item per stasiun.
- Halaman publik `/pay/:token` + API `/api/v1/public/pay/*` **hanya untuk pembayaran** link yang dibuat staf dari BO `/finance/payment-links`.

Yang **belum ada**:

- Route publik untuk melihat menu per meja.
- API publik untuk membuat pesanan dari pelanggan.
- Halaman customer untuk scan QR → pilih menu → cart → kirim pesanan.
- QR token per meja, pengelolaan/regenerasi QR, dan pengaturan self-order per outlet.
- Integrasi pesanan tamu ke Open Bill/KDS/audit/report.

Konsekuensi saat ini: pelanggan tidak bisa memesan sendiri. Semua pesanan harus dimasukkan kasir lewat POS.

## 1.2 Masalah yang ingin diselesaikan

1. Pelanggan harus menunggu kasir untuk memesan.
2. Staf mengetik ulang pesanan dengan tangan.
3. Tidak ada jalur mandiri untuk pesanan dine-in.
4. Modul Open Bill dan KDS sudah kuat, tetapi belum dibuka ke pelanggan.

## 1.3 Tujuan & non-goals (MVP)

**Tujuan:**

- Pelanggan dine-in memindai QR di meja, melihat menu yang tersedia di outlet tersebut, dan mengirim pesanan tanpa login.
- Pesanan otomatis tercatat di meja yang benar dan masuk alur dapur (KDS).
- Kasir tetap mengontrol meja, tagihan, dan pembayaran lewat Open Bill.
- Harga, stok, modifier, dan ketersediaan dihitung server; client tidak pernah mengirim harga.

**Non-goals MVP:**

- Takeaway/delivery pickup ordering.
- Akun pelanggan, loyalty, login/OTP, atau pembayaran online dari halaman self-order (fase 2).
- Perubahan mekanisme split bill / equal split / multi-tender.
- Multi-bahasa.
- Self-order untuk outlet yang tidak memakai meja/dine-in.

## 1.4 Alur pengguna yang diusulkan

### Pelanggan

1. Scan QR fisik di meja → buka `https://<host-pos>/order/<token>` (route publik tanpa login/shift).
2. Halaman menampilkan nama outlet + nama meja.
3. Pelanggan memilih kategori → produk → varian → modifier → catatan item → tambah ke cart.
4. Pelanggan bisa tambah/kurang qty, ubah catatan, dan melihat estimasi subtotal/pajak/service charge.
5. Klik **Kirim Pesanan**. Server memvalidasi ulang semuanya.
6. Pelanggan melihat layar konfirmasi + status pesanan (diterima, diproses dapur, siap). Status hanya untuk pesanan milik sesi itu.
7. Pelanggan membayar ke kasir saat selesai makan (MVP). Kasir membuka bill meja dan menyelesaikan pembayaran seperti biasa.

### Kasir / staf

1. Menyiapkan meja dan QR melalui BO.
2. Melihat pesanan self-order masuk sebagai item/tambahan ronde pada Open Bill meja tersebut.
3. Bisa melihat badge **Self Order** pada item/tiket agar tahu asal pesanan.
4. Tetap bisa menambah item, mencetak, void dengan aturan yang berlaku, dan menutup bill.
5. Bisa menonaktifkan self-order untuk outlet/meja tertentu atau regenerasi QR bila QR disalahgunakan.

### Back Office

- Pengaturan outlet: aktif/nonaktif self-order, pilih sales channel yang dipakai.
- Halaman meja: tombol **Generate/Regenerate QR**, **Cetak QR**, nonaktifkan QR per meja.
- Daftar order/dining: penanda sumber `self_order` dan audit event.

## 1.5 Keputusan desain yang diusulkan

| Topik | Usulan |
|---|---|
| Target awal | Dine-in saja, per meja |
| Identitas pelanggan | Opsional nama tamu; tanpa telepon/email di MVP |
| Channel harga | Sales channel outlet yang dikonfigurasi khusus untuk self-order (disarankan channel dine-in yang sudah ada) |
| Auto-fire ke KDS | **Rekomendasi: langsung fire ke KDS** setelah submit, dengan batas laju dan kemampuan staf menonaktifkan QR. Alternatif: butuh konfirmasi kasir |
| Penyatuan bill | Gabung ke Open Bill grup aktif meja tersebut sebagai ronde baru |
| Pembayaran | Bayar di kasir (Open Bill) pada MVP; online payment fase 2 |
| Bahasa | Indonesia |
| Modul yang dipakai ulang | `OpenBillService`, pricing/quote order engine, KDS routing, reserved stock/soft check yang sudah ada |
| Route publik POS | `/order/:token` terpisah dari `/pay/:token` |

## 1.6 Aturan bisnis & edge cases

### Validasi saat membuka menu

- Token tidak valid/dicabut → tampilan **QR tidak valid** (HTTP 404 generik, jangan bocorkan detail meja/outlet).
- Outlet nonaktif, meja nonaktif, atau self-order outlet/meja nonaktif → tampilan **Self order sedang tidak tersedia**.
- Meja hanya menampilkan produk yang aktif dan tersedia di outlet + channel terpilih.
- Produk/varian sold out atau modifier wajib tidak tersedia → tombol tambah nonaktif dengan alasan jelas.
- Harga yang ditampilkan adalah harga channel resmi dari server.

### Validasi saat submit

- Server menghitung ulang harga, pajak, service charge, dan ketersediaan; payload client tidak dipercaya.
- Qty per baris dibatasi (usulan: maks 20), jumlah baris dibatasi (usulan: maks 50), panjang catatan maks 255 karakter per item.
- `Idempotency-Key` wajib. Replay key yang sama dengan payload sama mengembalikan submission yang sama; payload berbeda → `409 idempotency_conflict`.
- Nama tamu opsional, maks 60 karakter, di-escape/di-sanitasi.

### Interaksi dengan Open Bill

- Jika meja belum punya Open Bill aktif: server membuat grup + Open Bill aktif secara atomik.
- Jika sudah ada satu Open Bill aktif tanpa split: item ditambahkan sebagai ronde baru.
- **Tolak dengan pesan "Pesanan belum dapat dikirim, silakan panggil staf"** bila:
  - grup memiliki lebih dari satu bill aktif (split group),
  - ada equal-split share/parent,
  - ada payment intent pending/QRIS aktif yang mengunci bill,
  - bill sedang dalam status yang tidak mengizinkan mutasi.
- Aturan ini mencegah self-order merusak split/equal split yang sudah dibuat kasir.
- Perlu keputusan: apakah self-order boleh saat tidak ada shift kasir terbuka. Rekomendasi: **tidak**, sampai ada shift aktif di outlet, agar konsisten dengan Open Bill.

### Stok

- Self-order memakai jalur reservasi/soft-check Open Bill dan `outlet_dining_settings.enforce_stock_soft_check` yang sudah berlaku.
- Pengurangan stok final tetap mengikuti ledger yang ada saat settle/`SALE_OUT`; jangan membuat mekanisme stok baru.
- Bila stok berubah antara menu dibuka dan submit, server mengembalikan error item tidak tersedia dan pelanggan perlu memuat ulang menu.

### KDS

- Pesanan self-order membuat tiket KDS melalui routing stasiun yang sudah ada.
- Tiket menampilkan nama meja + penanda **Self Order**; kode bill internal boleh tetap ada untuk audit tetapi bukan elemen utama.
- Bila item di-void kasir, perilaku void/ack di KDS tetap sama.

## 1.7 API publik yang diusulkan

Semua endpoint di bawah `/api/v1/public/self-order/{token}`:

| Method | Path | Fungsi |
|---|---|---|
| `GET` | `/` | Info meja/outlet + status self-order + `catalog_version` |
| `GET` | `/menu` | Kategori + produk + varian + modifier + harga + ketersediaan |
| `POST` | `/quote` | Estimasi subtotal/pajak/service charge dari cart server-side |
| `POST` | `/orders` | Submit pesanan; header `Idempotency-Key`; mengembalikan `submission_uuid` + token sesi tamu |
| `GET` | `/orders/{uuid}` | Status submission; wajib menyertakan sesi tamu di header, bukan hanya token meja |

Catatan:

- Tanpa Sanctum/CSRF; gunakan security headers publik + rate limit khusus (`public-self-order-read` 60/menit per IP, `public-self-order-submit` 10/menit per `(token_hash + IP)` + 30/menit per IP, `public-self-order-tracking` 30/menit per IP; key memakai SHA-256 hash token QR).
- CORS hanya untuk origin POS publik.
- Endpoint publish juga harus dicerminkan di `routes/api_testing.php` (tanpa throttle) sesuai konvensi repo.
- Response error memakai kode stabil, misalnya: `self_order_unavailable`, `self_order_table_inactive`, `self_order_item_unavailable`, `self_order_bill_locked`, `self_order_shift_closed`, `idempotency_conflict`.

## 1.8 Data model usulan

Perlu ditambahkan/dievaluasi (nama kolom final dibahas saat implementasi):

1. **Token QR meja** — usulan tabel `dining_table_qr_tokens`:
   - `id`, `outlet_id`, `dining_table_id`, `token_hash` (SHA-256, unik), `is_active`, `revoked_at`, `created_by_user_id`, `created_at`.
   - Token plaintext hanya dikembalikan sekali saat generate/regenerate dan dipakai di URL QR.
   - Boleh ada maksimal satu token aktif per meja; regenerasi mencabut token lama.
2. **Pengaturan self-order outlet** — usulan tabel/kolom:
   - `self_order_enabled` (default false),
   - `self_order_sales_channel_id`,
   - opsional `self_order_require_confirmation` bila nanti diperlukan.
3. **Submission self-order** — usulan tabel `self_order_submissions`:
   - `id`, `uuid`, `outlet_id`, `dining_table_id`, `open_bill_id`, `open_bill_group_id`,
   - `guest_name`, `guest_session_hash`, `idempotency_key`, `payload_hash`, `status`,
   - `created_at`, `updated_at`.
   - Dipakai untuk idempotensi, audit, dan pengecekan status oleh pelanggan.
4. **Jejak di Open Bill/Order**:
   - Penanda sumber item/round `self_order` (atau relasi `self_order_submission_id` di item),
   - event audit `SELF_ORDER_SUBMITTED` di `open_bill_events`,
   - KDS ticket membawa sumber `self_order` untuk badge dan filter/report.
5. **Tidak ada perubahan** pada skema split/equal split/payment intent yang sudah ada selain aturan penolakan di §1.6.

## 1.9 UX halaman pelanggan

### Prinsip

- Mobile-first 390px, tetap layak di tablet.
- Tanpa login; minimal friksi.
- Fokus pada menu, foto produk, harga jelas, dan tombol tambah yang besar.
- Bahasa Indonesia konsisten.

### Layar minimum

1. **Menu**
   - Header: nama outlet, label meja (`Meja A01`), status buka/tutup.
   - Kategori horizontal scroll.
   - Kartu produk: foto (jika ada), nama, harga mulai, badge habis.
   - Bottom bar cart: jumlah item + estimasi total + tombol **Lihat Pesanan**.
2. **Modal/detail produk**
   - Varian, modifier wajib/opsional, qty, catatan item.
3. **Review pesanan**
   - Daftar item, qty, catatan, estimasi total, nama tamu opsional, tombol **Kirim Pesanan**.
   - Error validasi ditampilkan jelas di dekat aksi.
4. **Status setelah kirim**
   - Nomor/submission referensi singkat, meja, status (`Diterima`, `Diproses`, `Siap`), tombol **Tambah Pesanan** (kembali ke menu) dan info **Bayar di kasir**.
5. **State khusus**
   - QR tidak valid/kedaluwarsa, self-order nonaktif, outlet tutup, bill terkunci, item habis, offline/retry.

## 1.10 Keamanan & pencegahan penyalahgunaan

- Token QR acak minimal 32 byte, disimpan sebagai hash; tidak memakai ID meja berurutan.
- Token hanya memberi akses ke menu + pembuatan pesanan untuk satu meja; tidak bisa membaca bill/order meja lain.
- Status pesanan pelanggan memakai token sesi tamu acak yang dikembalikan saat submit dan disimpan di `localStorage`; bukan idempotency key atau ID internal saja.
- Rate limit per token+IP dan per IP; batas ukuran payload; validasi ketat tiap field.
- Staf dapat menonaktifkan/regenerasi QR kapan saja; QR lama langsung 404.
- Tidak menampilkan data internal: HPP, margin, stok detail, nama staf, data outlet sensitif.
- Log tidak memuat token plaintext atau data pribadi tamu.
- Menjaga `RejectCardDataFields`/security headers publik yang sudah ada untuk endpoint publik pembayaran bila relevan.

## 1.11 Acceptance criteria MVP

- [ ] QR meja bisa dibuat, dicetak, dinonaktifkan, dan diregenerasi dari BO; token lama langsung tidak berlaku.
- [ ] `/order/:token` bisa dibuka tanpa login dan tanpa shift kasir.
- [ ] Menu hanya menampilkan produk/varian/modifier yang tersedia untuk outlet + channel self-order; harga sesuai server.
- [ ] Submit membuat/menambah item ke Open Bill meja yang benar dan tiket KDS muncul dengan penanda Self Order.
- [ ] Retry dengan `Idempotency-Key` sama tidak membuat pesanan ganda; payload berubah → 409.
- [ ] Self-order ditolak aman saat outlet/meja nonaktif, token dicabut, bill split/equal-split, payment pending, atau shift tidak aktif.
- [ ] Perubahan stok/harga di tengah proses tidak bisa dimanipulasi client.
- [ ] Pelanggan hanya bisa melihat status submission milik sesinya.
- [ ] Unit/feature test backend, Vitest/Vue test, dan E2E Playwright mencakup alur utama + error utama.
- [ ] Lint frontend (oxlint + eslint) dan PHPStan/pint backend lulus.

## 1.12 Pertanyaan review self order

1. Auto-fire ke KDS langsung setelah submit, atau perlu persetujuan kasir dulu?
2. Self-order hanya untuk dine-in, atau perlu takeaway pickup di fase awal?
3. Saat meja sudah split/equal split atau ada QRIS pending: blokir (rekomendasi) atau tetap izinkan masuk ke salah satu bill?
4. Wajib ada shift kasir aktif saat self-order? (rekomendasi: ya)
5. Pembayaran online langsung dari halaman self-order masuk MVP atau fase berikutnya?
6. Apakah pelanggan boleh menambah pesanan beberapa kali ke bill yang sama? (rekomendasi: ya, sampai bill dikunci)
7. Perlu nama tamu wajib atau opsional?
8. Sales channel mana yang merepresentasikan self-order di laporan dan harga?

---

# 2. Gambar di Katalog

> **Status implementasi: SELESAI (`PRD-SR-CAT-001 v1.0`).** 5 aset lokal `800×600` (4:3) di `backend/database/seeders/assets/products/` disemai idempoten ke disk `public`; kartu POS memakai bingkai `aspect-[4/3]` dengan lazy loading dan fallback `@error`; symlink `public/storage` relatif dijamin di `backend/docker/entrypoint.sh`; proxy `/storage` ditambahkan di Vite dev; Workbox mengecualikan `/storage` dari `navigateFallback` dan meng-cache `/storage/products/*` (`CacheFirst`, maks. 100 entri, TTL 7 hari); file orphan dibersihkan dengan command `catalog:prune-orphan-images [--dry-run]`.
>
> Catatan: keputusan final rasio kartu POS adalah **4:3** (bukan 1:1) sesuai `PRD-SR-CAT-001`; teks 1:1 di bawah dipertahankan sebagai riwayat review.

## 2.1 Kondisi saat ini

| Area | Kondisi |
|---|---|
| Schema `products` | Kolom `image_path` nullable sudah ada |
| Upload BO | Endpoint `POST /api/v1/backoffice/catalog/products/{id}/image` dan `DELETE .../image` sudah ada |
| Validasi upload | `jpg/jpeg/png/webp`, maks 2 MB, dimensi maks 4000×4000 |
| Penyimpanan | Disimpan ke disk `catalog.media_disk` (default `public`) folder `products/` dengan nama UUID; gambar lama dihapus setelah replace |
| Response BO | `ProductResource` mengembalikan `image_url`; tabel & form BO sudah bisa menampilkan preview, upload, hapus, dan placeholder ikon |
| Response POS | `PosCatalogService` + `PosCatalogProductResource` **sudah mengembalikan `image_url`**; tipe `frontend-shared/src/types/posCatalog.ts` sudah punya `image_url: string \| null` |
| UI POS | `frontend-pos/src/pages/cashier/Home.vue` **belum merender gambar sama sekali**; kartu produk hanya teks |
| Data saat ini | 5 produk demo; **0** punya `image_path` |
| File storage | Ada 11 file PNG masing-masing 68 byte di `storage/app/public/products`, tidak terhubung ke produk mana pun (orphan/sisa test) |
| Serving | Symlink `public/storage` **belum ada** di host maupun container; URL `/storage/...` belum bisa diakses |

Kesimpulan: backend dan BO sudah setengah jalan, tetapi POS belum menampilkan gambar, data produk belum punya gambar, dan file storage belum tersaji.

## 2.2 Masalah

1. Pelanggan/kasir melihat katalog teks polos; produk makanan sulit dikenali cepat.
2. Penanda visual produk tidak konsisten: BO punya fitur upload tetapi data kosong.
3. Jika gambar diisi sekarang, POS tetap tidak menampilkannya karena UI belum memakai `image_url`.
4. Jika URL gambar dipakai, request `/storage/...` gagal karena symlink belum ada.
5. Ada file orphan 68 byte yang bisa membingungkan saat audit/debug.
6. Tidak ada panduan ukuran/rasio foto produk, sehingga tampilan kartu berisiko tidak konsisten.

## 2.3 Tujuan & non-goals

**Tujuan:**

- Setiap produk dapat memiliki satu gambar utama yang tampil di BO, katalog POS, dan halaman self-order.
- Upload/replace/delete berfungsi end-to-end, termasuk serving file publik.
- POS menampilkan gambar dengan rasio konsisten dan fallback yang rapi.
- Data demo memiliki gambar produk yang layak.
- Tidak ada layout shift, broken image, atau URL storage yang salah.

**Non-goals tahap awal:**

- Gambar per varian atau per modifier (schema saat ini hanya gambar produk).
- Video produk, galeri multi-foto, atau 360°.
- Transformasi gambar kompleks/CDN bila belum diperlukan.
- Mengubah struktur katalog/harga.

## 2.4 Spesifikasi fungsional

### Upload & validasi (BO)

- Format: JPG/JPEG, PNG, WebP.
- Ukuran maks 2 MB (konsisten dengan validasi sekarang).
- Dimensi maks 4000×4000.
- Rekomendasi konten: **rasio 1:1**, resolusi minimal 600×600, subjek produk jelas, background bersih.
- Upload baru menggantikan gambar lama; gambar lama dihapus setelah commit (sudah ada).
- Delete idempoten; jika produk tidak punya gambar tetap sukses.
- Error validasi ditampilkan di form (format/ukuran/dimensi) dan file input di-reset.
- Setelah upload/delete, state tabel/daftar produk langsung memperbarui `image_url` (sudah ada di `productStore`).

### Storage & serving

- Pastikan disk `public` benar-benar tersaji:
  - Jalankan `php artisan storage:link` saat provisioning/deploy/entrypoint (atau pastikan volume symlink tersedia di container).
  - `APP_URL` harus URL yang dapat diakses browser user (mis. `http://selarasa:8000` di lokal), karena `Storage::disk('public')->url()` membentuk URL dari `APP_URL`.
  - Verifikasi `GET <image_url>` mengembalikan 200 dan content-type gambar.
- Jika deployment memakai S3/object storage, `CATALOG_MEDIA_DISK` dan URL disk harus dikonfigurasi dan diuji; tidak perlu hardcode path lokal.
- Bersihkan file orphan 68 byte di `storage/app/public/products` setelah dipastikan tidak ada referensi DB, atau ganti dengan file demo yang benar.
- Tambahkan pengecekan/smoke test: `curl -I <image_url>` 200.

### Data & seeding demo

- Sediakan gambar untuk 5 produk demo:
  - Nasi Goreng Spesial
  - Kopi Susu
  - Es Teh Manis
  - Keripik Singkong
  - Air Mineral
- Sumber gambar: foto asli milik outlet atau aset stand-in berlisensi yang memang boleh dipakai; jangan hotlink URL eksternal yang bisa mati. Simpan file di repo/seed asset lalu seeder menyalin ke storage dan mengisi `image_path` secara idempoten.
- Pastikan seeder tidak menimpa gambar yang sudah diunggah manual oleh admin.

### Response API

- `image_url` tetap dikembalikan di endpoint katalog BO dan POS.
- Pastikan `image_url` berupa URL absolut yang bisa dijangkau browser; null jika tidak ada gambar.
- Tambahkan test kontrak yang memastikan `image_url` ada di response POS catalog dan bernilai null/URL valid.

### UI POS

- `Home.vue` card produk menampilkan gambar bila `product.image_url` ada.
- Rasio gambar: **4:3** (`aspect-[4/3]`), `object-cover`, sudut atas mengikuti radius kartu.
- Gunakan `loading="lazy"`, `decoding="async"`, atribut `alt` bermakna (nama produk), dan ukuran eksplisit/rasio agar tidak layout shift.
- Fallback bila `image_url` null **atau gagal dimuat** (`@error`): blok warna netral hangat dengan inisial/nama produk atau ikon ringan yang konsisten dengan tema POS; jangan kotak kosong.
- Overlay status yang sudah ada (`Sold out`, `Modifier unavailable`) tetap terbaca di atas foto, mis. badge dengan background solid/scrim yang cukup kontras.
- Kartu tetap menampilkan nama produk, varian/SKU, harga, dan status; jangan hilangkan informasi teks yang sudah ada.
- Grid tetap responsif: 2 kolom mobile/tablet kecil, 3 kolom md, 4 kolom xl; tinggi kartu konsisten.
- Thumbnail BO: tetap `44×44` (`w-11 h-11`) rounded; bila perlu tambah preview lebih besar saat hover/klik (opsional).

### UI Self Order (dependensi §1)

- Halaman `/order/:token` memakai `image_url` yang sama.
- Kartu menu lebih besar (foto 4:3 atau 1:1) agar pelanggan mudah memilih; tetap punya fallback yang sama.
- Placeholder tidak boleh menampilkan ikon generik yang terlihat rusak; gunakan blok hangat + nama produk.

## 2.5 Acceptance criteria gambar katalog

- [ ] `php artisan storage:link` tersedia di setup/deploy; URL `/storage/products/<file>` dapat diakses (200).
- [ ] 5 produk demo memiliki `image_path` dan gambar tampil di BO.
- [ ] POS `/home` merender gambar produk untuk produk yang punya `image_url`.
- [ ] Produk tanpa gambar / gambar gagal dimuat menampilkan fallback rapi tanpa broken image.
- [ ] Kartu POS tetap rapi di 390px, 768px, 1280px, 1440px; tidak ada layout shift.
- [ ] Upload/replace/delete gambar produk dari BO berfungsi dan menghapus file lama.
- [ ] Validasi format/ukuran/dimensi ditolak dengan pesan yang jelas.
- [ ] File orphan 68 byte dibersihkan atau tidak lagi tercampur dengan data produk.
- [ ] Test backend (resource `image_url`, upload/delete) dan frontend (render gambar + fallback) lulus; lint lulus.
- [ ] Screenshot ulang katalog POS & BO dengan gambar.

## 2.6 Pertanyaan review gambar katalog

1. Gambar demo untuk 5 produk: dibuat/di-generate, difoto, atau disediakan file oleh Anda?
2. Rasio kartu POS: 1:1 (rekomendasi) atau 4:3?
3. Apakah perlu resize/konversi WebP otomatis di server, atau cukup validasi + `object-cover` dulu?
4. Apakah gambar nanti juga dipakai halaman self-order (ya, rekomendasi)?
5. Apakah gambar per varian dibutuhkan dalam waktu dekat? (belum di MVP)

---

# 3. Redesign KDS

> **Status implementasi: SELESAI (`PRD-SR-KDS-002 v1.1`, PR #82).** Seluruh isi §3.1–§3.11 di bawah adalah arsip review awal dan **superseded** oleh keputusan final: default tema **Gelap Graphite** + **Terang** opsional dengan token WCAG AA terisolasi `.kds-root`; header `≤ 64px` + control bar `≤ 52px` (total overhead `≤ 116px` di `1280×720`) dengan popover **Pengaturan**; **2 sumbu navigasi** `Papan/Expo` × `Aktif/Riwayat` (Expo + Riwayat tetap tersedia); papan **3 lane `Baru → Diproses → Siap`** (1 kartu = 1 tiket stasiun); sidebar collapsible **`Total Item Aktif · seluruh outlet`** (default collapsed `< 1440px`, terbuka `240px` `≥ 1440px`); **`Terima Void` per item** dengan `Selesaikan` disabled + alasan `"Konfirmasi void dulu"`; SLA tetap memakai `warning_minutes`/`overdue_minutes` existing (`Batas {overdue_minutes} mnt`); durasi Riwayat dihitung client dari `created_at → bumped_at/cancelled_at`; copy Indonesia penuh; audio chime baru vs void, Wake Lock toggle, toast `Urungkan` via `recall`, dan shortcut keyboard. `0` perubahan pada kontrak API backend.

## 3.1 Kondisi saat ini

File terkait:

- `frontend-pos/src/layouts/KdsLayout.vue`
- `frontend-pos/src/pages/kds/KdsPage.vue`
- `frontend-pos/src/features/kds/components/KdsTicketCard.vue`
- `frontend-pos/src/features/kds/stores/kdsStore.ts`
- `frontend-pos/src/features/kds/utils/kdsFormat.ts`

Screenshot referensi: `screenshots/pos/kitchen/01-kds-board.png`, `02-kds-expo.png`, `03-kds-history.png`.

Yang sudah berfungsi dan **wajib dipertahankan**:

- Polling 3 detik, sync status/manual refresh, station filter, board/expo view, active/history scope.
- All-day count, chime sound + unlock gesture, screen wake lock.
- Per-item `Mulai`/`Siap`, `Mulai Semua`, `Siap Semua`, `Bump`, `Recall`, void acknowledgment.
- Mode read-only untuk role yang tidak boleh mutasi (cashier) dan kiosk kitchen.
- Fallback/error/loading/empty states.

## 3.2 Masalah desain (hasil audit)

| # | Masalah | Bukti |
|---|---|---|
| 1 | Palet dark dashboard generik | `slate-950`, `slate-900`, `amber-400`, `sky-500`, `emerald-500`, `red-500` tersebar langsung di template |
| 2 | Card soup & nesting | Toolbar `rounded-3xl`, all-day count `rounded-2xl`, tiket `rounded-2xl border-2 shadow-lg`, item `rounded-xl`, badge `rounded-full` |
| 3 | Prioritas informasi salah | Kode `BILL-OUTLET-...` besar dan kuning mencolok; `Meja A01` lebih kecil; status ganda di header dan item |
| 4 | Teks terlalu kecil | Banyak `text-[10px]`/`text-[11px]` uppercase tracking lebar; sulit dibaca dari jarak dapur |
| 5 | Warna urgensi kehilangan sinyal | Semua tiket overdue memakai border merah; layar jadi didominasi merah |
| 6 | Toolbar memakan layar | Header + filter + all-day count ≈ 190–220px; di 1500×950 hanya ~1,5 baris tiket terlihat |
| 7 | Aksi tidak hierarkis | `Mulai`, `Siap`, `Mulai Semua`, `Siap Semua`, `Bump` berbentuk mirip; `Siap` vs `Bump` ambigu; ada dua jalur aksi untuk hal sama |
| 8 | Campur bahasa & jargon | `Bump`, `All-Day Count`, `Round`, `SLA 10/15 m`, `Wake Lock Off` bercampur dengan istilah Indonesia |
| 9 | Layout bukan alur kerja dapur | Board hanya grid kartu; Expo berupa card list bertingkat; tidak ada lane status yang jelas |
| 10 | Tidak ramah layar sentuh dapur | Tombol kecil (~30–36px), target sentuh di bawah standar untuk tangan sibuk/sarung tangan |
| 11 | Artefak dev di screenshot | Overlay bulat putih Vue DevTools (`vite-plugin-vue-devtools`) ikut tertangkap; bukan UI produksi |

## 3.3 Tujuan, metrik sukses, non-goals

**Tujuan:**

- Koki bisa memahami satu tiket dalam < 1–2 detik dari jarak pandang layar dapur.
- Aksi utama berikutnya selalu jelas dan mudah disentuh.
- Warna hanya dipakai untuk arti (status/waktu), bukan dekorasi.
- Semua fitur KDS yang ada tetap berjalan.

**Metrik sukses (review visual & E2E):**

- Header ≤ 72px; area kontrol + all-day count ≤ 120px; mayoritas tinggi layar untuk tiket.
- Teks minimum 14px; nama meja ≥ 28px; nama menu ≥ 22px; timer ≥ 28px.
- Target sentuh minimum 56px; aksi utama per tiket minimal 56px tinggi.
- Tidak ada `text-[10px]`/`text-[11px]` di layar KDS.
- Hanya satu tombol filled primary per tiket.
- Warna status/urgensi memakai token semantik, bukan kelas warna acak.

**Non-goals:**

- Mengubah kontrak API KDS atau menambah fitur baru (kecuali field sumber `self_order` sebagai dependensi §1).
- Mengubah logika bisnis, polling, atau aturan bump/recall/void.
- Redesign POS kasir/BO di luar layar KDS.

## 3.4 Arah visual

### Tema

Rekomendasi default: **graphite gelap netral** (bukan navy + neon) untuk mengurangi silau dan menjaga kontras tinggi. Alternatif tema terang bisa diputuskan saat review; token tetap sama.

Usulan token (final disesuaikan dengan token POS yang ada):

| Token | Nilai usulan | Pemakaian |
|---|---|---|
| `--kds-bg` | `#0B0F12` | Latar aplikasi |
| `--kds-surface` | `#141A1E` | Latar tiket/panel |
| `--kds-surface-raised` | `#1B2429` | Item di dalam tiket |
| `--kds-border` | `#2A363D` | Border tipis 1px |
| `--kds-text` | `#F7F4EC` | Teks utama |
| `--kds-text-muted` | `#A7B4BC` | Metadata |
| `--kds-accent` | `#FFC24B` | Aksi utama terpilih / penanda penting |
| `--kds-success` | `#3DDC97` | Siap / berhasil |
| `--kds-warning` | `#FFB020` | Mendekati SLA |
| `--kds-danger` | `#FF5A52` | Lewat SLA / void / error |

Aturan warna:

- Warna tidak dipakai untuk border seluruh tiket pada kondisi normal. Tiket normal memakai `surface` + border tipis netral.
- Urgensi hanya menandai timer, progress bar SLA, dan aksen tipis (mis. garis kiri 4px), bukan seluruh latar/border kartu merah.
- Status `Baru/Diproses/Siap` menggunakan label teks + satu warna semantik; tidak perlu pill berwarna di semua tempat.

### Tipografi

- Satu keluarga sans yang sudah ada di POS; bobot 600/700/800; angka memakai `tabular-nums`.
- Skala minimum:
  - Nama meja/tamu: 28–32px, bold.
  - Nama menu + qty: 22–24px, bold; qty lebih tebal.
  - Varian/modifier: 16–18px.
  - Catatan item: 18–20px, blok kontras.
  - Timer: 30–34px, mono/tabular.
  - Metadata (channel, nomor bill, station): 14px, muted.
- Tidak ada teks di bawah 14px di layar KDS.

### Bentuk & kepadatan

- Radius kecil-konsisten: 10px untuk kartu, 8px untuk item/tombol kecil, 999px hanya untuk badge status.
- Tanpa `shadow-lg`/`shadow-xl`; kedalaman memakai perbedaan `surface` + border 1px.
- Hapus nested card: panel toolbar tidak perlu dibungkus kartu besar; tiket berisi item dengan pemisah garis, bukan kartu di dalam kartu dengan border+background berbeda.
- Padding lebih lega di tipografi, lebih rapat di chrome.

## 3.5 Layout & information architecture

### Header (≤ 72px)

Kiri: wordmark kecil + outlet (satu baris).
Tengah: tab stasiun (horizontal scroll) atau dropdown hanya untuk layar sempit.
Kanan: jam besar, status sync ringkas (titik + teks kecil), tombol **Menu** (berisi Suara, Wake Lock, Muat Ulang, Pengguna, Keluar) agar toolbar tidak penuh pill.

### Secondary bar (≤ 64px, hanya board/expo)

- Kiri: segmented `Papan | Expo` (satu kontrol, netral) dan `Aktif | Riwayat`.
- Kanan: toggle/ringkasan **Item Aktif** (All-Day Count) — bisa satu baris scroll horizontal; di layar < 1100px jadi panel collapsible.
- Hapus pembungkus card tebal; cukup satu garis pemisah bawah.

### Board — 3 lane status

Ganti grid kartu bebas dengan 3 kolom lane vertikal yang scroll sendiri-sendiri:

```text
┌──────────────────────────────────────────────────────────────────────────┐
│ SelaRasa · Outlet Utama       [Dapur Utama] [Bar] [Expo]   14:32  ● Sync │
├──────────────────────────────────────────────────────────────────────────┤
│ [Papan] Expo   [Aktif] Riwayat          Item aktif: 4 Nasi · 1 Kopi ...  │
├───────────────────┬──────────────────────┬───────────────────────────────┤
│ BARU (3)          │ DIPROSES (1)         │ SIAP (2)                      │
│ ┌───────────────┐ │ ┌──────────────────┐ │ ┌───────────────────────────┐ │
│ │ Meja A01      │ │ │ Meja A02         │ │ │ Meja A05                  │ │
│ │ 03:12   ▓▓▓░  │ │ │ 07:45  ▓▓▓▓░     │ │ │ 02:10             ✓ siap  │ │
│ │ 2× Nasi Goreng│ │ │ 1× Kopi Susu     │ │ │ 1× Es Teh Manis           │ │
│ │ Catatan: ...  │ │ │ [Mulai] [Siap]   │ │ │ [Selesaikan]              │ │
│ │ [Mulai] [Siap]│ │ │                  │ │ │                           │ │
│ └───────────────┘ │ └──────────────────┘ │ └───────────────────────────┘ │
└───────────────────┴──────────────────────┴───────────────────────────────┘
```

- Lane diurutkan berdasarkan waktu tertua di atas.
- Di layar ≥ 1280px tampil 3 lane sejajar; di layar lebih kecil lane bisa di-scroll horizontal atau berubah jadi tab status (perlu keputusan).
- Tiket dengan status campuran masuk lane berdasarkan status agregat; item yang belum siap tetap terlihat dan bisa diubah per item.
- Jika stasiun dipilih, lane tetap 3 status untuk stasiun tersebut.

### Expo

- Grid 2 kolom di layar lebar (bukan 2–3 kolom penuh nested card).
- Kartu grup: nama meja besar, status keseluruhan, daftar progres per stasiun dalam baris ringkas (`Dapur Utama 1/1 siap`), item ringkas, satu tombol primary `Selesaikan Semua` (Bump Semua) di footer.
- Hapus label ganda; waktu tampil jelas; tidak ada border merah untuk semua tiket baru.

### Riwayat

- Daftar/table compact per baris (bukan grid kartu besar): meja, waktu selesai, durasi, item ringkas, status, tombol `Recall` bila masih dalam window.
- Empty state teks polos tanpa kotak dashed raksasa.

## 3.6 Anatomi tiket (Board)

1. **Header tiket**
   - Nama meja/tamu: 28–32px, bold, prioritas pertama.
   - Penanda sumber opsional: `Self Order` / `Open Bill` (badge netral).
   - Timer besar di kanan + progress bar SLA tipis; warna hanya berubah sesuai SLA.
   - Nomor bill/tiket: 14px muted, boleh `truncate`/secondary; tidak dominan.
2. **Item**
   - Qty + nama menu 22–24px bold.
   - Varian/modifier sebagai baris teks/`chip` netral 16–18px, tidak bertumpuk warna-warni.
   - Catatan item: blok full-width dengan border kiri/kuning lembut, label `CATATAN`, teks ≥18px.
   - Status item: teks kecil (14px) + aksen; hanya tampil bila item berbeda status.
   - Aksi item: tombol `Mulai`/`Siap` tinggi minimal 56px; jangan dua tombol kecil berdampingan untuk aksi yang sama jika bisa disederhanakan.
   - Void pending: blok merah terkontrol + tombol `Terima Void` 56px.
3. **Footer tiket**
   - Aksi utama: satu tombol filled besar (`Selesaikan Tiket`/`Bump` yang sudah diganti istilah Indonesia).
   - Aksi sekunder: `Mulai Semua` / `Tandai Semua Siap` sebagai ghost button, hanya tampil jika relevan.
   - Read-only: teks jelas `Hanya lihat`.

## 3.7 Copy yang diusulkan

| Sekarang | Usulan |
|---|---|
| `Bump` / `Bump Semua` | `Selesaikan` / `Selesaikan Semua` |
| `Siap Semua` | `Tandai Semua Siap` |
| `All-Day Count` | `Total Item Aktif` |
| `Round 1` | `Ronde 1` |
| `SLA 10/15 m` | `Target 10 mnt · Lewat 15 mnt` (atau ringkas `SLA 10/15 mnt`) |
| `Wake Lock Off` | `Layar tetap nyala: mati` (di menu) |
| `Sync` / `Sinkron` | `Sinkron 14:32` (ringkas) |
| `Mode baca saja — ...` | `Hanya lihat — hanya Admin, Manager, dan Kitchen yang dapat mengubah tiket.` |

Label tombol aksi harus berupa kata kerja + objek bila perlu (`Selesaikan Tiket`), konsisten Indonesia.

## 3.8 Aksesibilitas, layar sentuh, dan responsif

- Kontras teks utama ≥ 4.5:1 terhadap `surface`.
- Tombol/focus ring terlihat jelas; urutan fokus logis; semua kontrol punya nama aksesibel.
- Target sentuh ≥ 56×56px untuk aksi utama, ≥ 44px minimum untuk aksi sekunder.
- Jangan mengandalkan warna saja: timer overdue punya teks/ikon/`LAMA`.
- `prefers-reduced-motion`: matikan animasi non-esensial.
- Fokus utama: layar dapur 1366×768 dan 1920×1080, orientasi landscape.
- Fallback 1024px dan tablet: lane bisa horizontal scroll atau tab; tombol tetap besar.

## 3.9 Implementasi teknis & testing

- Refactor `KdsLayout.vue`, `KdsPage.vue`, `KdsTicketCard.vue`; tambah komponen kecil bila perlu (mis. `KdsTicketHeader`, `KdsItemRow`, `KdsLane`).
- Ganti kelas warna arbitrer dengan token CSS/Tailwind yang didefinisikan di stylesheet POS; hindari daftar `bg-slate-*`/`text-amber-*` tersebar.
- Pertahankan `data-testid` yang dipakai E2E atau perbarui test terkait; jangan menghapus fitur.
- Pastikan overlay Vue DevTools tidak ikut di build produksi/screenshot (`vite-plugin-vue-devtools` hanya dev).
- Visual test/screenshot ulang di 1366×768 dan 1920×1080 untuk board, expo, history, read-only, void pending, overdue, empty.
- E2E yang ada di `frontend-pos/e2e/` dan unit test `KdsPage.spec.ts`/`kdsStore.spec.ts` tetap lulus; tambah assertion untuk elemen baru.
- Jalankan `npm run lint`, `npx vitest run`, `npm run build`, dan E2E terkait.

## 3.10 Acceptance criteria redesign KDS

- [ ] Header ≤ 72px; area filter + all-day count ≤ 120px di 1366×768.
- [ ] Board memakai lane status; minimal 2–3 tiket terlihat tanpa scroll di layar 1366×768 dengan data uji.
- [ ] Nama meja ≥ 28px; nama menu ≥ 22px; timer ≥ 28px; tidak ada teks < 14px.
- [ ] Hanya satu tombol filled primary per tiket.
- [ ] Warna urgensi hanya pada timer/progress/aksen, bukan seluruh border/latar kartu.
- [ ] Tidak ada nested card/shadow besar; border 1px dan radius konsisten.
- [ ] Semua aksi lama tetap berfungsi: mulai/siap per item, mulai/siap semua, selesaikan/bump, recall, ack void, station filter, board/expo, active/history, audio, wake lock, refresh, read-only.
- [ ] Tampilan rapi di 1366×768, 1920×1080, 1024×768; target sentuh ≥ 56px untuk aksi utama.
- [ ] Copy konsisten Indonesia; tidak ada `Bump`/`All-Day Count`/`Round` di UI utama (boleh di dokumen internal).
- [ ] Screenshot ulang KDS board/expo/history tersedia di `screenshots/pos/kitchen/`.
- [ ] Lint, unit test, build, dan E2E lulus.

## 3.11 Pertanyaan review KDS

1. Tema: tetap gelap graphite (rekomendasi) atau tema terang?
2. Board: lane status `Baru → Diproses → Siap` (rekomendasi), lane per stasiun, atau tetap satu grid?
3. Istilah `Bump` diganti `Selesaikan` atau dipertahankan dengan label Indonesia?
4. All-Day Count selalu tampil sebagai strip tipis atau bisa disembunyikan?
5. Perlu tampilan khusus layar kecil/tablet (tab status) atau fokus ke 1366×768 & 1920×1080 dulu?
6. Apakah Expo tetap terpisah seperti sekarang atau digabung ke board sebagai mode?

---

# Lampiran — urutan pengerjaan yang disarankan

1. **Gambar katalog** (paling kecil & cepat memberi dampak visual):
   storage link → seed gambar demo → render gambar + fallback di POS → test/screenshot.
2. **Redesign KDS** (tidak menggantung modul lain):
   token & layout → board lane + tiket + expo/history → test/E2E/screenshot.
3. **Self Order** (paling besar, perlu keputusan bisnis):
   finalisasi aturan → migrasi token QR & pengaturan → API publik + test → halaman publik → integrasi Open Bill/KDS → BO QR management → E2E.
4. Setelah self-order tersedia, sambungkan `image_url` yang sama ke kartu menu publik.

## File terkait utama

- Self order: `backend/routes/api.php`, `backend/routes/api_testing.php`, `backend/app/Services/OpenBillService.php`, `backend/app/Http/Controllers/Api/V1/Pos/DiningController.php`, `frontend-pos/src/router/index.ts`, `frontend-pos/src/pages/public/`
- Gambar katalog: `backend/app/Services/ProductService.php`, `backend/app/Http/Requests/Catalog/StoreProductImageRequest.php`, `backend/app/Services/PosCatalogService.php`, `backend/app/Http/Resources/ProductResource.php`, `frontend-pos/src/pages/cashier/Home.vue`, `frontend-back-office/src/features/catalog/products/`
- KDS: `frontend-pos/src/layouts/KdsLayout.vue`, `frontend-pos/src/pages/kds/KdsPage.vue`, `frontend-pos/src/features/kds/`
