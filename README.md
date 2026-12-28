<p align="center">
  <img src="docs/assets/portfolio/hero-banner.png" alt="SelaRasa — Restaurant Operating System" width="100%" />
</p>

<h1 align="center">SelaRasa</h1>

<p align="center">
  <strong>Restaurant Operating System Multi-Outlet</strong><br />
  POS · Back Office · KDS · Self Order QR · Midtrans · Offline-first · Inventory · Purchasing
</p>

<p align="center">
  <img src="https://img.shields.io/badge/Laravel-13-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel 13" />
  <img src="https://img.shields.io/badge/Vue-3-42B883?style=for-the-badge&logo=vue.js&logoColor=white" alt="Vue 3" />
  <img src="https://img.shields.io/badge/TypeScript-3178C6?style=for-the-badge&logo=typescript&logoColor=white" alt="TypeScript" />
  <img src="https://img.shields.io/badge/PostgreSQL-16-4169E1?style=for-the-badge&logo=postgresql&logoColor=white" alt="PostgreSQL 16" />
  <img src="https://img.shields.io/badge/Redis-DC382D?style=for-the-badge&logo=redis&logoColor=white" alt="Redis" />
  <img src="https://img.shields.io/badge/Docker-2496ED?style=for-the-badge&logo=docker&logoColor=white" alt="Docker" />
</p>

<p align="center">
  <a href="#demo"><strong>🎬 Demo Self Order</strong></a> &nbsp;·&nbsp;
  <a href="#galeri"><strong>🖼️ Galeri Screenshot</strong></a> &nbsp;·&nbsp;
  <a href="#arsitektur"><strong>🧱 Arsitektur</strong></a> &nbsp;·&nbsp;
  <a href="#quick-start"><strong>🚀 Quick Start</strong></a> &nbsp;·&nbsp;
  <a href="docs/architecture.md"><strong>📚 Dokumentasi Teknis</strong></a>
</p>

---

## ✨ Sorotan Produk

SelaRasa adalah **sistem operasional restoran end-to-end** — bukan sekadar aplikasi kasir. Satu backend melayani POS kasir, Back Office multi-outlet, layar dapur KDS, halaman Self Order QR untuk tamu, payment gateway Midtrans, hingga operasional gudang dan pengadaan.

| | |
|---|---|
| 🧾 **POS Multi-Outlet** | Katalog per sales channel, split payment, cash rounding, Open Bill, split/merge bill, QRIS dinamis/manual, cetak thermal, X/Z-Report, handover shift, dan mode offline-first. |
| 🍽️ **Self Order QR Meja** | Tamu scan QR → pilih menu & modifier → review quote server → kirim request → kasir konfirmasi → Open Bill + KDS. Tanpa login, token aman, rate limit per token hash. |
| 👨‍🍳 **KDS & Dapur** | Papan produksi 3 lane (`Baru → Diproses → Siap`), Expo per grup, riwayat & recall, auto-print KOT, routing stasiun, suara notifikasi, dan tema gelap/terang. |
| 💳 **Payment Gateway** | Midtrans Core/Snap: QRIS dinamis, VA, e-wallet, kartu 3DS, payment link publik, webhook signature rotation, settlement, refund, MDR, dan rekonsiliasi. |
| 📦 **Inventory & Purchasing** | Ledger stok immutable, WAC, resep/BOM, Stock Opname, transfer antar-outlet, waste, purchasing PO → GR → invoice → payment → AP aging, dan laporan Qty-only untuk role gudang. |
| 📊 **Laporan & Observability** | Laporan penjualan, produk, shift, inventory, konsolidasi multi-outlet, export CSV, `ops:health` zero-secret, heartbeat scheduler, dan audit trail append-only. |
| 🔐 **Keamanan & RBAC** | Sanctum SPA cookie, 5 role (`admin`, `manager`, `inventory`, `cashier`, `kitchen`), multi-outlet assignment, PIN supervisor, lock order PostgreSQL, dan PCI SAQ-A boundary. |

<a id="demo"></a>
## 🎬 Demo Self Order QR

Alur nyata **scan QR meja sampai tiket masuk dapur** — direkam dari aplikasi yang berjalan dengan Cloudflare Tunnel, validasi server, antrean kasir, Open Bill, dan KDS.

<p align="center">
  <img src="docs/assets/portfolio/self-order-demo.gif" alt="Demo animasi alur Self Order QR Meja SelaRasa" width="100%" />
</p>

<p align="center">
  <a href="docs/assets/portfolio/self-order-demo.mp4"><strong>▶️ Putar video demo MP4</strong></a>
</p>

**Yang ditunjukkan demo:**

1. Back Office membuat QR meja — token plaintext hanya tampil sekali.
2. Tamu scan QR dan membuka menu mobile-first tanpa login.
3. Pilih varian & modifier; harga dihitung ulang di server.
4. Review keranjang dan kirim request dengan `Idempotency-Key`.
5. Kasir melihat antrean Self Order di topbar POS, lalu konfirmasi/tolak.
6. Status tamu ter-update real-time; polling berhenti di status terminal/tab hidden.
7. Item masuk Open Bill sebagai ronde Self Order dan tiket KDS berbadge **Self Order**.

<a id="galeri"></a>
## 🖼️ Galeri Screenshot

### POS Kasir

| Katalog & Keranjang | Checkout QRIS Dinamis |
|---|---|
| <img src="docs/assets/portfolio/pos-catalog.png" alt="POS Katalog dan Keranjang" width="100%" /> | <img src="docs/assets/portfolio/pos-checkout-qris.png" alt="POS Checkout QRIS Dinamis" width="100%" /> |

| Open Bill / Meja | KDS — Badge Self Order |
|---|---|
| <img src="docs/assets/portfolio/pos-open-bill.png" alt="POS Open Bill" width="100%" /> | <img src="docs/assets/portfolio/kds-board.png" alt="KDS dengan badge Self Order" width="100%" /> |

### Back Office

| Dashboard Operasional | Pembayaran & Settlement |
|---|---|
| <img src="docs/assets/portfolio/bo-dashboard.png" alt="Back Office Dashboard" width="100%" /> | <img src="docs/assets/portfolio/bo-payments.png" alt="Back Office Pembayaran dan Settlement" width="100%" /> |

| Laporan Konsolidasi | Payment Link Publik |
|---|---|
| <img src="docs/assets/portfolio/bo-reports.png" alt="Laporan Konsolidasi" width="100%" /> | <img src="docs/assets/portfolio/payment-link.png" alt="Halaman Payment Link Publik" width="100%" /> |

### Self Order QR Meja

| QR Management & Modal Token | Mobile Guest Flow |
|---|---|
| <img src="docs/assets/portfolio/self-order-qr.png" alt="QR Management dan Modal Token" width="100%" /> | <img src="docs/assets/portfolio/self-order-mobile-flow.png" alt="Mobile flow Self Order: menu, review, status diterima" width="100%" /> |

<a id="arsitektur"></a>
## 🧱 Arsitektur & Stack

```mermaid
flowchart LR
    subgraph Client["Frontend"]
        POS["POS Kasir<br/>Vue 3 + TypeScript"]
        BO["Back Office<br/>Vue 3 + TypeScript"]
        GUEST["Self Order / Public Pay<br/>Mobile Web"]
    end

    API["Laravel 13 API<br/>Sanctum SPA Cookie"]
    DB[("PostgreSQL 16<br/>PgBouncer")]
    REDIS[("Redis<br/>Cache · Queue · Session")]
    WORKER["Worker + Scheduler<br/>Queue & Cron"]
    MIDTRANS["Midtrans<br/>QRIS · VA · E-Wallet · Card"]
    PRINT["Print Bridge<br/>Go daemon"]

    POS --> API
    BO --> API
    GUEST --> API
    API --> DB
    API --> REDIS
    WORKER --> DB
    WORKER --> REDIS
    API --> MIDTRANS
    MIDTRANS -->|Webhook + Signature| API
    POS --> PRINT
```

| Komponen | Teknologi | Peran |
|---|---|---|
| `backend/` | Laravel 13 API, PHP 8.3+, PostgreSQL 16, PgBouncer, Redis, Sanctum SPA cookie, FrankenPHP/Octane | API, aturan bisnis, ledger stok, pembayaran QRIS, laporan |
| `frontend-pos/` | Vue 3 + TypeScript + Vite + Tailwind CSS + Pinia | Aplikasi kasir / POS |
| `frontend-back-office/` | Vue 3 + TypeScript + Vite + Tailwind CSS + Pinia | Aplikasi admin, manajer, staf gudang |
| `frontend-shared/` | TypeScript types, utils, composable, komponen identik | Kode bersama dua frontend (tanpa build step) |
| `tools/print-bridge/` | Go stdlib-only daemon + mock TCP printer | Jembatan cetak thermal lokal (HTTP `127.0.0.1:9199` → TCP 9100 / USB ESC/POS) |
| `docker-compose.yml` | Satu image backend untuk peran `backend` (`:8000`), `worker`, dan `scheduler`; POS `:5173`, Back Office `:5174`, PostgreSQL `:5432`, PgBouncer `:6432`, Redis `:6379`, backend test `:8001` | Stack pengembangan & CI lokal |

**Dokumen pendalaman:**

- [`docs/architecture.md`](docs/architecture.md) — autentikasi, multi-outlet, siklus pembayaran, urutan lock, dan detail teknis.
- [`docs/deployment.md`](docs/deployment.md) — build image produksi, scheduler, backup/restore, observability, SOP, rotasi secret, checklist go-live, rollback.
- [`docs/payment-channels-runbook.md`](docs/payment-channels-runbook.md) — runbook channel remote VA/E-Wallet/Kartu 3DS, alert, kill-switch, PCI DSS SAQ-A.
- [`docs/self-order-runbook.md`](docs/self-order-runbook.md) — runbook aktivasi, operasi QR meja, dan keamanan Self Order.
- [`AGENTS.md`](AGENTS.md) — catatan operasional/arsitektur untuk kontributor dan agen otomasi.
- [`backend/docs/adr/`](backend/docs/adr/) — keputusan arsitektur (ADR).

---

## Peran & Hak Akses

Lima role aplikasi (`App\Enums\Role`):

| Role | Area | Ringkasan akses |
|---|---|---|
| `admin` | POS + Back Office | Akses penuh. Hanya admin yang dapat membuat/mengubah master outlet, assignment outlet user, mengubah setting pembayaran/gateway, mengelola tarif MDR, import settlement, resolve intent `captured_unsettled`, dan resolve refund manual. |
| `manager` | POS + Back Office | Operasional dan laporan: monitoring user/shift/order, void, dining/Open Bill, katalog, refund request, laporan finansial, mengelola stasiun/routing KDS, serta membaca setting outlet/pembayaran (read-only pada area yang digerakkan policy). |
| `inventory` | Back Office | Operasional gudang: kategori bahan, bahan baku, satuan/konversi, mutasi stok, **Stock Opname** (hitungan fisik + submit), **Transfer Stok** in-transit (Qty-only), pengajuan biaya, serta laporan inventory & konsolidasi stok **Qty-only** (termasuk Variansi BOM tanpa nilai/HPP). Akses baca katalog/resep. Tidak dapat mengakses order, shift, dining, pembayaran, laporan finansial, setting outlet, atau POS. |
| `cashier` | POS saja | Buka/tutup/handover shift, katalog, checkout, Open Bill, split bill, QRIS dinamis/manual. Operasi sensitif membutuhkan PIN supervisor. Dapat membuka `/kds` read-only. Ditolak dari Back Office. |
| `kitchen` | POS kiosk KDS | Login POS langsung diarahkan ke `/kds` (tanpa shift kasir): memantau tiket per stasiun/Expo, mengubah status item, bump/recall, dan menerima void. Tidak dapat mengakses order/checkout POS maupun Back Office. |

RBAC ditegakkan di backend (middleware `role:` + policy); frontend hanya menyembunyikan menu/route. User non-admin wajib memiliki assignment outlet aktif di `user_outlets`.

## Modul Utama

### POS (`frontend-pos`)

- Login, session Sanctum, idle lock, verifikasi PIN.
- Shift kasir: buka shift, handover, cash movement (dengan PIN & reversal), X-Report/Z-Report, blind close & rekonsiliasi, closing note.
- Guard shift: penutupan kasir diblokir bila masih ada intent `pending`; `captured_unsettled` tidak mengunci penutupan (kasir tetap bisa pulang, ditindaklanjuti Back Office).
- Katalog per sales channel: kategori, pencarian, varian, modifier, harga/availability channel.
- **Gambar katalog produk** (`PRD-SR-CAT-001`): 5 aset demo lokal `800×600` (4:3) di `backend/database/seeders/assets/products/` disemai idempoten ke disk `public` tanpa menimpa upload admin; kartu katalog POS memakai bingkai `aspect-[4/3]` dengan lazy loading dan fallback saat gambar kosong/404; Workbox mengecualikan `/storage` dari `navigateFallback` dan meng-cache `/storage/products/*` (`CacheFirst`, maks. 100, TTL 7 hari); symlink `public/storage` relatif dijamin di `backend/docker/entrypoint.sh`, proxy `/storage` tersedia di Vite dev, dan `php artisan catalog:prune-orphan-images [--dry-run]` membersihkan file produk yatim.
- Checkout: quote, split payment, cash rounding, catatan order, riwayat/detail order.
- Meja & Open Bill: area/meja, draft item, fire per round, void, pindah meja/pindah grup, merge, split bill flat-group (split bersarang, partial-qty dengan stepper `Qty Split`, bagi rata 2–20 bagian dengan preview & PIN untuk bill tercetak), print proforma, cancel, settle per bagian ke order + `SALE_OUT`; laporan produk/BOM menghitung split rata sekali dari item induk.
- QRIS: mode `manual_static`, `dynamic_gateway`, `both`; menampilkan QR, countdown, polling status 3 detik, status eksplisit termasuk `captured_unsettled`.
- **Halaman pembayaran publik `/pay/:token`**: route tanpa login/shift (guard publik early-bypass), HTTP client publik terpisah tanpa cookie staf; memilih VA bank, e-wallet deeplink/QR, atau redirect kartu 3DS; menampilkan instruksi + copy VA/biller, countdown, polling 3 detik, refresh/cancel intent, status `pending_review`, lunas/kedaluwarsa/dibatalkan. Workbox mengecualikan `/pay/` dan `/api/v1/public/pay/` dari cache/fallback.
- **Self Order QR Meja** (`PRD-SR-SO-001 v1.1`): route publik `/order/:token` tanpa login/shift (client publik terpisah tanpa cookie/CSRF, guard offline, Workbox `NetworkOnly` + denylist `/order/`); menu hanya menampilkan item/varian/modifier tersedia di channel dengan UUID publik tanpa ID internal/HPP/stok, review memakai quote server, kirim request staging dengan `Idempotency-Key`, status tracking token deterministik (HMAC) + persist `sessionStorage`, batalkan request pending, dan banner status terakhir. Kasir mengelola antrean dari tombol **Self Order** di topbar (badge pending, modal konfirmasi/tolak beralasan); konfirmasi mengirim item Self Order ke Open Bill meja sebagai ronde baru + tiket KDS berbadge `Self Order`. Workbox mengecualikan `/order/`, `/api/v1/public/self-order/`, `/pay/`, `/api/v1/public/pay/`.
- Cetak thermal: auto-print struk, KOT per ronde, bill sementara (proforma), void item, dan Z-Report (blind-close aman kasir) lewat print bridge lokal (`127.0.0.1:9199`) dengan header `X-Bridge-Token`; fallback WebUSB untuk printer USB dan fallback cetak browser bila bridge gagal. Indikator status bridge di topbar, pengaturan lokal (URL/token/fallback), toast gagal dengan Coba Lagi / Cetak via Browser, serta Print Center berisi riwayat sesi, **Virtual Receipt Preview**, cetak ulang dan buka laci dengan alasan + PIN supervisor untuk kasir.
- KDS kiosk (`/kds`, layout terpisah `KdsLayout`): papan tiket per stasiun/Semua stasiun, tampilan **Expo** per grup bill/order dengan Selesaikan Semua, tab **Aktif/Riwayat** dengan Panggil Ulang dalam recall window, waktu berjalan + warna SLA warning/overdue, **Total Item Aktif** (`new` + `in_progress` aktif saja), Terima Void untuk item yang dibatalkan, suara notifikasi (WebAudio), dan Screen Wake Lock. Payload KDS bebas nominal (tanpa harga/total/pajak/biaya); cashier hanya bisa membaca. Login kitchen diarahkan langsung ke `/kds` tanpa shift.
- **Redesign KDS** (`PRD-SR-KDS-002 v1.1`): default tema **Gelap Graphite** + **Terang** (token WCAG AA terisolasi `.kds-root`), header `≤ 64px` + control bar `≤ 52px`, 2 sumbu navigasi `Papan/Expo` × `Aktif/Riwayat`, papan **3 lane `Baru → Diproses → Siap`** (1 kartu = 1 tiket stasiun), sidebar collapsible **`Total Item Aktif · seluruh outlet`** dengan sorotan tiket, **`Terima Void` per item** dan `Selesaikan` terkunci saat void pending, copy Indonesia, audio chime baru vs void, Wake Lock toggle, toast **Urungkan** via `recall`, serta shortcut keyboard. `0` perubahan kontrak API backend.
- **Offline-First** (`PRD-SR-OFF-001`): PWA service worker app-shell saja (`/api/*`, `/sanctum/*` wajib `NetworkOnly`) + IndexedDB (`device_meta`, `catalog_cache`, `offline_session_meta`, `outbox_orders`) untuk **Direct Checkout Tunai & EDC manual** saat internet putus. Outbox FIFO idempoten (`client_order_uuid` + `OFF-{DEVICE_CODE}-{YYYYMMDD}-{SEQ}`, `Web Locks` single-tab), `clock_offset_ms`, batas sesi offline 24 jam, `navigator.storage.persist()`, `OfflineReceipt.vue` (`STRUK OFFLINE — MENUNGGU SINKRONISASI`), badge topbar + panel antrean + Admin Override, serta blokir Logout/Ganti Outlet/Tutup Shift/Reset saat outbox > 0. QRIS dinamis, Open Bill, Split Bill, KDS, void, dan diskon override tetap wajib online.

### Back Office (`frontend-back-office`)

- Dashboard: tren penjualan, performa channel, produk terlaris, bahan stok menipis, mutasi hari ini, ringkasan kas shift.
- Manajemen outlet (admin), user & multi-outlet assignment, master shift per outlet.
- Monitoring cashier shift: detail audit trail, force close, reconcile, X/Z report, cash movement, closing note, setting rekonsiliasi kas.
- Monitoring order & void; audit trail order immutable.
- Dining & Open Bill monitoring, area/meja, force cancel, event audit split/merge, setting dining.
- **Self Order QR** (`/self-order?tab=meja|pengaturan|riwayat`, admin/manager; inventory tidak punya akses): tab Meja & QR (generate/regenerate, QR client-side via `qrcode`, modal token sekali tampil dengan salin/unduh/cetak, nonaktifkan QR), Pengaturan (aktif/nonaktif, channel direct, batas pending/item/TTL; konfirmasi kasir wajib aktif), dan Riwayat Request (filter status/meja/cari, detail item snapshot, aktor peninjau). Outlet nonaktif memaksa read-only; halaman di-remount per outlet dan tab disinkronkan ke query kanonik.
- Pembayaran Gateway (`/payments`): tab **Antrean & Transaksi**, **Refund**, **Rekonsiliasi Settlement**, **Tarif MDR**; mendukung intent remote `pending_review`, `fraud_status`, `dispute_status`, dan routing refund VA manual/e-wallet-kartu gateway.
- **Link Pembayaran Remote** (`/finance/payment-links`, admin/manager): status feature flag channel (VA/E-Wallet/Kartu 3DS), daftar & detail link beserta item, transaksi, dan audit event; buat link off-shift (sales channel + item + channel + fulfillment + TTL), salin URL publik sekali tampil, cancel, reissue link kedaluwarsa, retry stok deferred, dan lepas tiket KDS.
- Laporan finansial (`/reports`, admin/manager): Penjualan & Kanal, Produk & Margin, Rekap Kas Shift, export CSV.
- Laporan Inventory (`/reports/inventory`, admin/manager/inventory): Ringkasan, **Opname & Penyesuaian**, **Variansi BOM** (`bom_source=current_recipe`), Waste, Kartu Stok, export CSV (Qty-only untuk inventory).
- Laporan Konsolidasi (`/reports/consolidated`, admin/manager/inventory): filter rentang tanggal (maks. 92 hari), multi-outlet, `tz_mode` lokal per outlet atau satu zona referensi, dan `include_inactive` (admin). Tab **Penjualan** (admin/manager) menampilkan KPI, tren harian, perbandingan outlet + zona/jendela UTC, dan ekspor CSV; tab **Stok & In-Transit** (ketiga role; Qty-only untuk inventory) menampilkan KPI stok, tabel per outlet, transfer aktif in-transit, dan `total_company_inventory_value` khusus admin/manager.
- Pengaturan Outlet (`/settings/outlet?tab=katalog|rekonsiliasi|pembayaran|dining`): admin editable, manager read-only, inventory tidak punya akses; outlet nonaktif memaksa read-only.
- Pengaturan Printer (`/settings/printers?tab=printer|routing|riwayat`): admin editable, manager read-only, inventory tidak punya akses; outlet nonaktif memaksa read-only. Tab **Printer** (jaringan TCP 9100 atau USB path, chars/line 32/42/48, dukungan laci kas, test print), **Routing Stasiun** (dokumen struk/KOT/proforma/void/Z-Report ke printer, KOT opsional per kategori produk), dan **Riwayat Cetak** (filter dokumen/status/referensi, event audit job, **Virtual Receipt Preview**, cetak ulang dan buka laci dengan alasan).
- Pengaturan KDS (`/settings/kds`, admin/manager, inventory tidak punya akses): stasiun Kitchen/Bar/Checker dengan SLA warning/overdue/recall, suara, default per role, printer thermal terhubung (aktif & satu per outlet; checker tidak boleh terhubung), nonaktifkan stasiun dengan konfirmasi lepas routing bila masih dipakai, serta editor **Routing Override** per kategori/produk (disimpan atomik via `PUT /backoffice/kds/routes`). Outlet nonaktif memaksa read-only.
- Inventory: kategori, bahan baku (WAC/yield/min stock), satuan & konversi, mutasi stok immutable, **Stock Opname** (`/inventory/opnames`: draft → in_progress → submitted → posted/cancelled, blind count, refresh snapshot, approve atomik `MANUAL_ADJUST`), **Transfer Stok** (`/inventory/transfers`, `/inventory/transfers/:id`: draft → in_transit → received/cancelled, kirim/terima sebagian, selisih + alasan/penyelesaian, pembatalan, riwayat event; nilai Rp disembunyikan untuk inventory), pengajuan biaya + approval.
- **Purchasing** (`PRD-SR-PUR-001 v1`, `/purchasing/...`): **Supplier** (master + item supplier/purchase unit/conversion; inventory hanya ringkas baca saja), **Purchase Order** editor (draft/edit, issue, cancel, short close, export CSV, kalkulasi PPN bcmath non-PKP/PKP & include/exclude), **Penerimaan Barang** (draft/post/cancel, Qty-only untuk inventory; posting menulis ledger `PURCHASE_IN` dengan biaya sisa tepat pada penerimaan terakhir), **Invoice Supplier** (3-way match kuantitas diterima, `variance_reason` wajib bila harga beda sebelum PPN, void hanya bila belum ada pembayaran, export CSV), **Pembayaran Supplier** (header `Idempotency-Key`, guard overpayment, void dengan alasan), dan **AP Aging** (bucket `not_due|overdue_1_7|overdue_8_30|overdue_31_60|overdue_61_plus` berdasarkan tanggal lokal outlet + export CSV).
- **Offline Sync Review** (`PRD-SR-OFF-001`, `/operations/offline-sync`, admin/manager): grup sidebar **Operasional** dengan badge `open_needs_review`, tab **Antrean Review Sync** (filter status/severity/tipe/tanggal, modal detail berisi perbandingan snapshot vs katalog aktif, tautan order, **Coba Potong Stok Ulang** untuk `*_deferred`, dan **Tandai Selesai** dengan catatan wajib) serta tab **Perangkat Kasir** (kode/label, status, versi katalog terakhir, waktu sync terakhir, **Nonaktifkan Perangkat**).
- Katalog: kategori produk, produk/varian/gambar, modifier group/option/rule/simulasi, resep/BOM + revisi append-only, sales channel & matriks harga per channel, bulk pricing.

### Operasional Backend (`PRD-SR-OPS-001`)

- **Dual-secret rotasi webhook Midtrans:** `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY` (current) + `..._PREVIOUS` (previous) + `..._PREVIOUS_EXPIRES_AT` (ISO-8601 UTC). Verifikasi `hash_equals` berurutan `current → previous`, previous gagal-closed saat kedaluwarsa/format salah, `allow_server_key_signature_fallback=false` di produksi, dan log `webhook_signature_previous_key_used` selalu bebas secret/signature.
- **Tiga peran runtime dari satu image backend:** `backend` (HTTP app), `worker` (`php artisan queue:work redis`; Plan B karena `laravel/horizon` v5 belum mendukung Laravel 13), dan `scheduler` (`php artisan schedule:work`). Semua memakai `exec` agar `SIGTERM` menjadi PID 1, worker memakai `stop_grace_period: 105s` > timeout job 60s.
- **Isolasi Redis & antrean:** DB `0` default, `1` cache/lock, `2` queue (prefix `HORIZON_PREFIX=selarasa_horizon:`), `3` session; `REDIS_QUEUE_RETRY_AFTER=90` > timeout 60; job Redis `after_commit=true`; dokumentasi produksi mewajibkan `maxmemory-policy noeviction`.
- **Observability zero-secret:** heartbeat scheduler tiap menit di `ops:scheduler:last_heartbeat_at` (TTL 1 jam, opsional ping `OPS_SCHEDULER_HEARTBEAT_URL`), command `php artisan ops:health [--json]`, dan endpoint internal `GET /api/v1/backoffice/ops/health` (`admin` aktif saja, tanpa `X-Outlet-Id`, balas `200` sehat / `503` degraded/fail).
- **Dashboard Horizon:** tidak diaktifkan pada Plan B (`HORIZON_DASHBOARD_ENABLED=false`); bila nanti Plan A diadopsi setelah dukungan Laravel 13 tersedia, gate wajib `admin` aktif tanpa bypass `APP_ENV` (lihat `docs/deployment.md`).

### Mixed Split Payment & Selective Refund Restock (`PRD-SR-PAY-002 v1.0`)

- **POS multi-tender:** toggle **Bayar Campuran (Multi-Tender)** (online-only) mendukung leg Tunai/EDC dan QRIS Dinamis untuk sisa tagihan, status order `partially_paid`, tampilan `Sisa Tagihan`/kembalian live, `open_drawer` saat leg Tunai, pemulihan sesi dari `GET /pos/orders/partially-paid` (Cek/Batalkan QR, Buat Ulang QRIS, Bayar Sisa Tunai/EDC, Batalkan Sesi dengan warning/referensi void EDC), struk rinci seluruh leg, dan daftar penghalang sesi di modal Tutup Shift. Offline tetap single-tender Tunai/EDC; share Split Bill tetap single-tender.
- **Refund lintas metode:** modal Refund di POS (admin/manager) punya alokasi per metode asal (tombol **Alokasi Otomatis — Tunai Dulu**) dan opt-in **Kembalikan ke stok (Restock)** per item; checkbox disembunyikan untuk cashier, hanya aktif bila `products.allow_restock_on_refund=true`, dan terkunci untuk order offline `deferred`. Backend menegakkan cap refund per leg (hanya leg QRIS yang memanggil Midtrans).
- **Auto-restock selektif:** produk retail tersegel dapat menyalakan **Boleh Restock Saat Refund** di Master Produk. Restock ledger bertipe `REFUND_RESTOCK` memakai biaya historis `SALE_OUT` asli (exact closing remainder, Rp0 drift), diblokir untuk order offline deferred, dan dieksekusi dalam `SAVEPOINT` untuk refund QRIS asinkron (refund tetap sukses; bila baseline WAC terblokir item menjadi `deferred`). Back Office `/inventory/refund-restocks` menyediakan antrean, **Coba Restock Ulang**, dan **Batalkan Restock** wajib catatan; Stock Movements mengenali `REFUND_RESTOCK` tanpa reversal generik.
- **Guard & lock:** `close-shift` ditolak `409 shift_has_partially_paid_orders`; maks. 1 QRIS aktif per order; webhook QRIS yang kalah balapan pelunasan manual menjadi `captured_unsettled`; lock order dan detail teknis ada di `docs/architecture.md §13`. Uji multi-proses PostgreSQL: `MixedPaymentConcurrencyTest` (3 skenario).

### Multi-Channel Payment Gateway Remote (`PRD-SR-PAY-003 v1.1`)

- **Link publik off-shift:** BO `/finance/payment-links` membuat `payment_links` + order `awaiting_remote_payment` tanpa shift kasir (`cashier_shift_id NULL`). Hanya `token_hash` SHA-256 yang disimpan; token plaintext/URL publik dikembalikan sekali saat create/reissue. Link `active → paid|expired|cancelled`; reissue hanya untuk `expired`; cancel membatalkan order yang belum dibayar. Endpoint publik `/api/v1/public/pay/{token}` (GET, POST `/intents`, GET `/intents/{uuid}`, POST `refresh|cancel`) memakai rate limit `public-pay-read`/`public-pay-initiate`, tanpa Sanctum/CSRF.
- **Channel:** Virtual Account (bank dari `PAYMENT_VA_BANKS`), E-Wallet deeplink/QR (GoPay/ShopeePay), Kartu online via Snap redirect + 3DS/FDS. Feature flag `PAYMENT_VA_ENABLED`, `PAYMENT_EWALLET_ENABLED`, `PAYMENT_CARD_3DS_ENABLED` **default false**; channel memakai gateway provider/profile outlet (`outlet_payment_settings`). `MidtransRemoteChannelClient` + `SandboxRemoteChannelClient` terpisah dari client QRIS (`GatewayClientInterface` tidak berubah); base Snap `PAYMENT_MIDTRANS_SNAP_BASE_URL`.
- **Webhook & status:** `capture`+`fraud_status=challenge` → `pending_review` (captured amount/at tetap NULL; metadata kartu masked/type/bank/approval write-once); accept/settlement → `captured` → `settled`; deny → `failed`; chargeback → `dispute_status=open` + audit `chargeback_received`. Redirect/deeplink URL wajib lolos allowlist host/skema.
- **Settlement remote:** order awaiting dilengkapi `order_payments` (`va|ewallet|card_3ds`) lalu `SALE_OUT` per item dalam SAVEPOINT; stok kurang/baseline terblokir → `inventory_deduction_status=deferred` + `needs_review` (retry BO `POST /backoffice/orders/{order}/retry-stock`). `suppress_kds` menahan tiket sampai `POST /backoffice/orders/{order}/release-kds`.
- **Refund:** VA → manual bank transfer (`manual_refund_required`, event `manual_refund_routed`, resolve manual BO); E-Wallet/Kartu → API remote gateway; `PaymentRefundResource` memuat `payment_method`, `channel_provider`, `refund_routing`. Chargeback/dispute dan `pending_review` tampil di `/payments`.
- **Scheduler/report/health:** `payment:reconcile-remote` tiap menit (expire link/intent remote + polling); `payment:intents:expire` hanya QRIS in-shift; laporan memakai `leftJoin` + `provider_group='remote'` + group `remote`; `ops:health` melaporkan `payment_channels` (flag & counter). Uji Pest: `RemotePaymentLinkApiTest`, `RemoteChannelMidtransTest`, `RemotePaymentConcurrencyTest` (3 skenario multi-proses). Runbook aktivasi & PCI SAQ-A: [`docs/payment-channels-runbook.md`](docs/payment-channels-runbook.md).

<a id="quick-start"></a>
## Quick Start (Local Development)

Prasyarat: Docker + Docker Compose. Node.js `^22.18.0 || >=24.12.0` diperlukan untuk menjalankan frontend langsung di host.

```bash
# dari root repository; siapkan root .env berisi PROJECT_NAME, DB_*, REDIS_PASSWORD
docker compose up -d
```

Layanan lokal:

- Backend API: `http://selarasa:8000` (health check `/up`)
- POS: `http://selarasa:5173`
- Back Office: `http://selarasa:5174`
- Backend test container: `http://127.0.0.1:8001`

Perintah backend (dari `backend/`):

```bash
composer test                         # config:clear + full Pest
./vendor/bin/pest tests/Feature/...   # satu file
php artisan test --filter=<name>      # satu test
vendor/bin/pint --test                # cek gaya kode
vendor/bin/phpstan analyse --no-progress
```

Perintah frontend (dari `frontend-pos/` atau `frontend-back-office/`):

```bash
npm install
npm run dev          # Vite dev server
npm run lint         # gate read-only: oxlint + eslint, termasuk frontend-shared
npx vitest run       # unit test sekali jalan
npm run build        # vue-tsc type-check + vite build
PLAYWRIGHT_REUSE_SERVER=1 npx playwright test  # E2E (butuh stack berjalan & ter-seed)
```

### Local Print Bridge (cetak thermal)

Cetak thermal memakai daemon Go di `tools/print-bridge/` pada PC kasir. Backend hanya merender ESC/POS dan mencatat print job/event; bridge meneruskan byte ke printer TCP 9100 atau path USB.

```bash
cd tools/print-bridge
go build -o selarasa-print-bridge .
./selarasa-print-bridge --token "token-panjang-acak" --allow-loopback --mock-printer
```

- Default bind `127.0.0.1:9199`; token wajib sama dengan pengaturan lokal POS (`X-Bridge-Token`).
- `--mock-printer` menyalakan printer TCP palsu di `9101/9102/9103` (decoder ESC/POS + flag fault `offline`/`paper_out`) untuk uji lokal.
- Target jaringan dibatasi ke RFC1918/ULA; `--allow-loopback` hanya untuk mock printer lokal. CORS hanya origin frontend yang diizinkan (default `localhost`/`127.0.0.1`/`selarasa` port `5173`/`5174`).
- Detail flag, header, dan endpoint ada di [`tools/print-bridge/README.md`](tools/print-bridge/README.md). CI bridge: `.github/workflows/ci-print-bridge.yml` (path filter `tools/print-bridge/**`).

---

## ✅ CI & Quality Gate

Setiap perubahan melewati automated quality gate:

| Gate | Cakupan |
|---|---|
| **Backend CI** | Pest feature/unit test, Pint `--test`, PHPStan level 5, audit dependency, diff Scramble OpenAPI |
| **Frontend POS CI** | Oxlint + ESLint, Vitest, `vue-tsc` + Vite build, Playwright E2E |
| **Frontend Back Office CI** | Oxlint + ESLint, Vitest, `vue-tsc` + Vite build, Playwright E2E |
| **Docker Build** | Build image produksi backend, POS, dan Back Office |
| **Print Bridge CI** | Test & build daemon Go cetak thermal |

Workflow tersedia di `.github/workflows/`: `backend-ci.yml`, `ci-frontend-pos.yml`, `ci-frontend-backoffice.yml`, `ci-print-bridge.yml`, `docker-build.yml`. Load test k6 dijalankan manual lewat `workflow_dispatch`.

## Glossary

- **`gross_amount` / nominal kotor transaksi** — total nominal transaksi sebelum komisi, MDR, atau refund. **Bukan laba kotor.** Dipakai pada payload gateway/webhook dan laporan sebagai basis omzet kotor.
- **`gross_margin` / laba kotor** — `penjualan bersih (setelah komisi/HPP terkait) − HPP`; istilah margin produk, berbeda dari `gross_amount`.
- **`net_proceeds`** — omzet setelah komisi sales channel; basis food cost/laba kotor pada laporan finansial.
- **`net_settlement_amount`** — nominal bersih yang disettlekan gateway setelah dikurangi MDR (`amount − mdr_amount`).
- **`Acquirer QRIS`** — lembaga pemroses QRIS di Midtrans. Nilai yang didukung konfigurasi: `gopay` (default) atau `airpay shopee` (`PAYMENT_MIDTRANS_ACQUIRER`). Dukungan partial refund bergantung acquirer; flag `supportsPartialRefundApi()` dan `supportsIdempotentRefundRetry()` saat ini sengaja tetap `false` sampai keputusan terpisah.
- **`captured_unsettled`** — dana sudah masuk di provider tetapi order belum bisa dibuat (nominal mismatch, shortfall stok, varian nonaktif, atau late capture). Ditangani admin melalui antrean Back Office.
- **Stock Opname** — sesi hitung fisik (`stock_opnames`) dengan nomor `OPN-{OUTLET_CODE}-{YYYYMMDD}-{SEQ}`, snapshot saldo, lock bahan aktif (`stock_opname_active_locks`), dan posting `MANUAL_ADJUST` saat approve. Tab laporan **Opname & Penyesuaian** (`/reports/inventory?tab=opname`) merangkum semua mutasi `ADJUSTMENT`/`MANUAL_ADJUST`, termasuk hasil opname `stock_opname:{id}`; sesi dikelola di `/inventory/opnames`.
- **Variansi BOM** (`/reports/inventory?tab=variance`) — `theoretical_qty` (T) dihitung dari resep **saat ini** (`bom_source = current_recipe`, yield sekali, modifier REMOVE→SCALE→REPLACE→ADD via `RecipeResolverService`); actual usage `A = sale_usage + waste_usage + other_usage = opening + inbound - closing`; `variance = A - T`, `unexplained_variance = variance - waste_usage`, status anchor `anchored` bila ada sesi opname `posted` di periode atau `book_only`.
- **Transfer Stok** — pengiriman bahan antar outlet (`stock_transfers`, `stock_transfer_items`, `stock_transfer_events`). Dispatch mengeluarkan stok sumber (`TRANSFER_OUT`), receive menambah stok tujuan (`TRANSFER_IN`) dengan nilai/WAC sumber yang sama, kekurangan dapat diselesaikan `transit_loss` atau `return_to_source` (`TRANSFER_RETURN`), dan cancel in-transit (admin/manager) mengembalikan seluruh `sent_qty` ke sumber. Referensi ledger `stock_transfer:{id}` dengan idempotency `stock_transfer:{id}:out|in|ret:{itemId}`. Bahan tanpa nilai (WAC ≤ 0 / `needs_cost_baseline`) tetap `legacy_unvalued` dengan field biaya NULL.
- **Laporan Konsolidasi** — roll-up lintas outlet dengan jendela UTC half-open per zona outlet (`outlet_local`) atau satu `reference_timezone` (`reference_tz`). Rasio tidak pernah dirata-ratakan: `aov_total` dan `gross_margin_pct` dihitung dari total pembilang/penyebut; order tanpa HPP dipisah (`unvalued_order_count`). `total_company_inventory_value = sum(outlet_inventory_value) + in_transit_value` (hanya admin/manager; inventory Qty-only pada JSON & CSV).
- **Status Gateway saat ini** — fitur Fase 3 sudah tersedia di kode, tetapi `gateway_enabled` default `false` dan flag refund konservatif; aktivasi produksi mengikuti checklist di `docs/deployment.md`.
- **Remote Payment Link** — tagihan publik off-shift (`payment_links`, token plaintext tidak disimpan; hanya hash SHA-256) untuk order `awaiting_remote_payment` tanpa shift; halaman `/pay/:token` memilih VA/E-Wallet/Kartu 3DS. Status link `active|paid|expired|cancelled`; order remote mengikat `cashier_shift_id=NULL`. PCI SAQ-A: tidak ada PAN/CVV di SelaRasa; kartu hanya di halaman hosted Snap.
- **`pending_review` / `fraud_status` / `dispute_status`** — status intent kartu saat FDS challenge (tanpa captured amount/at sampai accept/settle/deny); dispute `none→open→won|lost` mencatat chargeback di `payment_channel_events`.
- **Purchasing** — alur pengadaan supplier: `purchase_orders` → `goods_receipts` (memposting `stock_movements` bertipe `PURCHASE_IN`, `reference_id = goods_receipt:{id}`, idempotency `goods_receipt:{id}:item:{itemId}`) → `supplier_invoices` (3-way match qty; price variance dihitung sebelum PPN dan tidak pernah merevaluasi WAC historis) → `supplier_payments` (idempotent, partial/full) → AP Aging. Reversal generik untuk `PURCHASE_IN` yang mereferensikan `goods_receipt:` ditolak `409` dan diarahkan ke alur penerimaan barang.
- **Offline-First Bounded Outbox** (`PRD-SR-OFF-001`) — kasir dapat menyimpan order **Direct Checkout Tunai/EDC manual** di IndexedDB saat internet putus; sinkronisasi FIFO per order (`POST /pos/sync/orders`, maks. 25/batch, `partial success`) memakai `client_order_uuid` idempoten dan menyimpan harga snapshot tamu sambil menghitung ulang aritmetika `BcMath`. `SALE_OUT` dibungkus savepoint: bila stok kurang atau guard baseline WAC menolak, order tetap `completed` dengan `inventory_deduction_status = 'deferred'` dan issue `*_deferred` untuk di-retry dari Back Office. Order > 15 menit tidak membuat tiket KDS (`kds_suppressed`, info), dan Admin Override beralasan dapat mengunggah outbox saat outlet/perangkat nonaktif.
- **Self Order QR Meja** (`PRD-SR-SO-001 v1.1`) — pemesanan dine-in mandiri lewat QR fisik per meja. Token QR 32 byte acak disimpan sebagai SHA-256 (plaintext hanya sekali saat generate), request staging `pending_confirmation` disimpan di `self_order_requests` + snapshot item; tracking token tamu diturunkan HMAC-SHA256 deterministik dan disimpan hash-nya. Kasir wajib konfirmasi (MVP); konfirmasi mengecek ulang harga/stok/channel/split/payment lalu memakai `OpenBillService` untuk membuat/menambah item dan fire ronde khusus Self Order ke KDS (`is_self_order`). Halaman publik `/order/:token` zero-ID internal; konflik utama `open_bill_locked_by_split`, `open_bill_channel_mismatch`, `open_bill_has_pending_payment`, `price_changed_since_submit`, `item_unavailable`. Runbook: [`docs/self-order-runbook.md`](docs/self-order-runbook.md).
- **Dual-Secret Webhook Rotation** (`PRD-SR-OPS-001`) — verifikasi signature Midtrans menerima slot `current` dan `previous` sampai `signature_secret_key_previous_expires_at` (UTC); transisi dicatat sebagai warning terstruktur tanpa secret. `ops:health` memeriksa konfigurasi, isolasi Redis, heartbeat scheduler, worker antrean, dan driver runtime.
