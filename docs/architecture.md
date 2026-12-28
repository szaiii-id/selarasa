# Arsitektur SelaRasa

Dokumen ini merangkum alur utama yang perlu dipahami sebelum mengubah kode atau mengoperasikan aplikasi.

## 1. Komponen & Batas Aplikasi

```text
Browser POS (5173) ─┐
                    ├─ HTTPS + cookie sesi Sanctum ──> app (Laravel API :8000) ──> PostgreSQL (via PgBouncer)
Browser BO  (5174) ─┘                                      │
                    │                                      ├─ worker (queue:work redis, Plan B) ─┐
                    │                                      ├─ scheduler (schedule:work + heartbeat) ├─> Redis
                    │                                      │   DB0 default | DB1 cache/lock       │
                    │                                      │   DB2 queue (selarasa_horizon:) | DB3 session
                    └─ HTTP lokal + X-Bridge-Token ──> print-bridge (127.0.0.1:9199) ──> printer TCP 9100 / USB
                                                                                  └─ Midtrans Core API / Sandbox (HTTP keluar)
```

- Backend berada di `backend/app` dengan layering **Controller → Service → Repository**; binding repository ada di `RepositoryServiceProvider`.
- Frontend memakai `frontend-shared` untuk tipe/util/komponen lintas aplikasi; tidak ada build step terpisah untuk `frontend-shared`.
- Semua endpoint API di bawah `/api/v1`; `routes/api_testing.php` adalah mirror tanpa throttle untuk k6 di `/api-test/v1` (hanya non-production).

## 2. Autentikasi & Otorisasi

- Autentikasi memakai **Sanctum SPA cookie** (`statefulApi()`), bukan bearer token. Frontend memanggil `/sanctum/csrf-cookie` lalu mengirim `X-XSRF-TOKEN` untuk mutasi.
- Endpoint login dipisah: `/api/v1/pos/auth/login` (role `admin,manager,cashier,kitchen`) dan `/api/v1/backoffice/auth/login` (role `admin,manager,inventory`).
- Middleware utama: `auth:sanctum` → `active` → `role:...` → `outlet.context` (BO) atau `pos.shift` (POS).
- `admin` bersifat global; non-admin wajib punya assignment `user_outlets` ke outlet aktif.
- Rate limiter di `AppServiceProvider`: `auth-strict`, `api`, `pos-catalog`, `catalog-preview`, `report-export`, `pin-verification`, `payment-webhook`, `public-pay-read`/`public-pay-initiate`, `public-self-order-read`/`public-self-order-submit`/`public-self-order-tracking`.
- Permukaan publik Self Order (`/api/v1/public/self-order/*` dan mirror `api-test`) tanpa Sanctum/CSRF, memakai `PublicPaySecurityHeaders` (`no-store`, `noindex`, `no-referrer`), `RejectCardDataFields`, dan rate limit per IP+token; path `/order/:token` di POS dikecualikan dari Workbox fallback/cache.

## 3. Multi-Outlet

- BO mengirim header `X-Outlet-Id`; `ResolveOutletContext` memvalidasi akses dan mengisi `OutletContext`.
  - Invalid header → `422 invalid_outlet_header`
  - Outlet tidak ada → `404 outlet_not_found`
  - Tanpa akses → `403 outlet_access_denied`
  - Outlet nonaktif → `409 outlet_inactive` untuk mutasi; admin masih boleh GET audit.
- Fallback outlet: admin → default outlet aktif; non-admin → primary `user_outlets` aktif lalu assignment aktif lain.
- POS tidak memakai header konteks untuk staf: outlet otoritatif berasal dari `cashier_shifts.outlet_id` saat shift dibuka; `resolve` memakai shift aktif user.
- Data per outlet: setting pembayaran/dining/katalog/self-order (`outlet_self_order_settings`), master shift, MDR, shift kasir, Open Bill, order, payment intent, laporan, assignment user, sesi `stock_opnames` (+ `stock_opname_active_locks`, `outlet_opname_sequences`), transfer stok (`stock_transfers`, `stock_transfer_items`, `stock_transfer_events`, `outlet_transfer_sequences`), serta QR & request Self Order (`table_qr_tokens`, `self_order_requests`, `self_order_request_items`, `self_order_events`).

### Multi-Outlet v2: Transfer Stok & Laporan Konsolidasi

- Transfer stok memakai nomor `TRF-{OUTLET_CODE}-{YYYYMMDD}-{SEQ}` (sequence per outlet + tanggal lokal) dan status `draft → in_transit → received | cancelled`. `draft` hanya boleh diubah/dibatalkan dari outlet sumber; `in_transit` diterima dari outlet tujuan (atau dibatalkan admin/manager).
- Endpoint `/api/v1/backoffice/inventory/transfers*` memakai `outlet.context` dan header `X-Outlet-Id`: wajib cocok dengan outlet sumber saat create/dispatch, dan outlet tujuan saat receive. Policy: `cashier` 403; `inventory` boleh draft/create/update/dispatch/receive/cancel draft tetapi tidak boleh cancel `in_transit`; `admin`/`manager` penuh. Respons inventory menyembunyikan seluruh field biaya/nilai dan meng-allowlist payload event.
- Endpoint laporan konsolidasi (`/api/v1/backoffice/reports/consolidated/{sales,inventory}` + `/export`) sengaja berada **di luar** middleware `outlet.context`: header `X-Outlet-Id` yang hilang/nonaktif tidak boleh memblokir laporan lintas outlet. `sales` hanya `admin`/`manager`; `inventory` untuk ketiga role gudang. `include_inactive` hanya admin; non-admin mendapat 403.
- Mode zona waktu: `outlet_local` (default) me-resolve kalender lokal tiap outlet menjadi jendela UTC half-open, dikelompokkan per IANA timezone; `reference_tz` memakai satu `reference_timezone` untuk semua outlet. Metadata respons selalu memuat `meta.outlets[]` dengan `timezone`, `date_from`, `date_to`, `window_start_utc`, dan `window_end_utc`.

## 4. Siklus Pembayaran Gateway ("Pay First, Settle Later")

Sumber: `PaymentIntentService`, `PaymentIntentSettlementService`, `PaymentWebhookService`.

```text
POST /pos/payment-intents
  → TX A: validasi & lock → simpan payment_intents(row 'pending', qr NULL, pricing/cart snapshot)
  → HTTP charge ke provider di luar transaksi DB
  → TX B: simpan qr_string, external_payment_id, provider_expires_at (UTC)

Webhook payment.captured (verifikasi signature raw body)
  → TX 1: simpan payment_events + dispatch + transisi status + captured_amount + external_payment_id
  → TX 2: buat order + order_payments + SALE_OUT + MDR snapshot (lock order ketat)
       - sukses → status 'settled', order completed
       - konflik bisnis deterministik / nominal mismatch / shortfall stok → 'captured_unsettled'
```

- `pending` bisa kedaluwarsa via lazy expiry lokal (effective expiry + grace 60 detik) atau command `payment:intents:expire`.
- Blocker:
  - Open Bill: blokir mutasi & manual settle selama ada intent `pending`, `captured`, atau `captured_unsettled` belum di-resolve.
  - Direct checkout: manual checkout & intent baru diblokir hanya oleh `pending`/`captured`; `captured_unsettled` tidak membekukan kasir.
  - Penutupan shift (`closeShift`) hanya diblokir oleh intent `pending` setelah lazy expiry; `forceClose` BO tetap boleh.
- Webhook diverifikasi terpusat oleh `WebhookSignatureVerifier` (`WebhookSignatureResult`): slot `current` → `previous` (hanya sebelum `signature_secret_key_previous_expires_at`, format ISO-8601 UTC eksplisit; gagal-parse/kedaluwarsa fail-closed) → `server_key` hanya bila flag fallback aktif atau secret belum diisi (legacy). Semua perbandingan `hash_equals`; penggunaan slot `previous` dicatat `Log::warning` terstruktur tanpa secret/signature/payload. `provider_event_id` deterministik membuat retry webhook idempoten.
- Refund: `payment_refunds` append-only; status `requested` → `processing` → `succeeded`/`failed`/`manual_refund_required`. `payment:refunds:sync` selalu `fetchRefundStatus()` sebelum retry; saat ini kedua flag kapabilitas Midtrans (`supportsIdempotentRefundRetry`, `supportsPartialRefundApi`) `false`.
- Scheduler (`routes/console.php`): tiga command pemulihan berjalan tiap menit dengan `withoutOverlapping(5)`, `onOneServer()`, dan logging kegagalan; task `ops:scheduler-heartbeat` (`withoutOverlapping(2)`, `onOneServer()`) menulis `ops:scheduler:last_heartbeat_at` (TTL 1 jam) dan opsional ping `OPS_SCHEDULER_HEARTBEAT_URL` (timeout 5s). Koordinasi `onOneServer` membutuhkan cache bersama (`CACHE_STORE=redis`).
- Midtrans HTTP client memakai connect timeout 5 detik dan total timeout 15 detik untuk semua panggilan keluar; tidak ada HTTP call di dalam transaksi DB.

## 5. Urutan Lock Utama (PostgreSQL)

Semua transaksi mengikuti urutan total baris `FOR UPDATE` untuk menghindari deadlock (aman PgBouncer `pool_mode = transaction`, tanpa advisory lock sesi):

```text
outlets / payment_global_locks
 → user_outlets
 → users
 → shifts
 → cashier_shifts
 → dining_tables (id ASC)
 → open_bill_groups (id ASC)
 → open_bills (id ASC)
 → open_bill_items (id ASC)
 → sales_channels
 → outlet_sales_channels
 → outlet_open_bill_sequences
 → modifier_groups (id ASC)
 → modifier_options (id ASC)
 → products (id ASC)
 → product_variants (id ASC)
 → payment_intents (id ASC)
 → orders (id ASC)
 → outlet_order_sequences
 → raw_materials (id ASC)
 → units / unit_conversions
 → outlet_ingredients (id ASC)
 → open_bill_item_materials (id ASC)
 → payment_refunds (id ASC)
```

`closeShift`/`forceClose` mengunci `outlets` → `cashier_shifts` → `payment_intents (id ASC)`. Penulisan `payment_mdr_rates` global memakai `payment_global_locks` (`scope_key = 'mdr_rates_global'`) atau lock `outlets` untuk tarif per-outlet.

Offline sync (`POST /pos/sync/orders`, retry/resolve BO) mengikuti urutan `outlets → pos_devices → cashier_shifts → orders → offline_sync_issues → raw_materials (id ASC, withTrashed) → outlet_ingredients (outlet_id ASC, raw_material_id ASC)`; retry/resolve BO tidak mengunci `pos_devices`.

Self Order confirmation (`SelfOrderConfirmationService`) mengikuti urutan total `cashier_shifts → dining_tables → table_qr_tokens → open_bill_groups → open_bills → payment_intents → self_order_requests → orders → catalog → raw_materials → outlet_ingredients`; konfirmasi memakai ulang `OpenBillService::open/addItem/fire` (fire hanya item Self Order) dan `PaymentIntentBlockerService::assertOpenBillClear` yang kini juga memblokir intent `pending_review`. Submit publik mengunci `dining_tables` sebelum menghitung ulang kuota pending per meja.

Split Bill v1.1: partial-qty split mempertahankan urutan `cashier_shifts` → `open_bill_groups` → `open_bills` → `open_bill_items` → `open_bill_item_materials` dan membagi reservasi proporsional (4 desimal). Equal split mengunci grup lalu share dalam satu transaksi; settle share terakhir menulis `SALE_OUT` dari reservasi parent kanonik. `move-group` mengikuti `cashier_shifts` → `dining_tables [from, target] (id ASC)` → `open_bill_groups` → seluruh `open_bills` grup (id ASC) → `payment_intents (id ASC)`, sehingga sibling terminal tetap di meja historis.

Inbound stok reguler (`IN`, `PURCHASE_IN`, `BONUS_IN`) memakai guard baseline yang sama dengan transfer: inbound berbiaya ditolak `409 inventory_target_needs_cost_baseline` bila saldo non-kosong masih `needs_cost_baseline` atau WAC ≤ 0; inbound unvalued ditolak `409 inventory_unvalued_into_valued_stock` bila saldo non-kosong sudah bernilai. Saldo kosong boleh membentuk baseline baru (berbiaya membersihkan flag, unvalued menandai flag).

Mutasi Stock Opname (`create/start/refresh/update items/submit/reject/cancel/approve`) mengikuti `outlets` → `stock_opnames` → `raw_materials (id ASC)` → `outlet_ingredients (raw_material_id ASC)`; material soft-deleted tetap dikunci/dibaca dengan `withTrashed()` saat approve.

Mutasi Transfer Stok (`create/update/dispatch/receive/cancel`) selalu mengunci `outlets (id ASC)` terlebih dahulu — termasuk kedua outlet pada aksi satu sisi — lalu `outlet_transfer_sequences` (create) → `stock_transfers` → `stock_transfer_items (raw_material_id ASC)` → `raw_materials (id ASC, withTrashed)` → `outlet_ingredients (outlet_id ASC, raw_material_id ASC)`. Urutan ini membuat dispatch A→B dan B→A bersamaan tidak deadlock.

Dispatch memakai `WacCalculationService` kind `out` dari WAC sumber dan menyimpan `unit_cost_snapshot`/`line_value`; bila sumber `needs_cost_baseline` atau WAC ≤ 0, baris tetap `legacy_unvalued` dengan field biaya/value NULL. Receive menulis `TRANSFER_IN` dengan `WacCalculationService` weighted average di tujuan memakai cost yang sama; kekurangan (`received_qty < sent_qty`) wajib alasan per item (`damaged_in_transit|spoilage|short_shipped|lost|other`) dan `discrepancy_resolution` (`transit_loss|return_to_source`). `return_to_source` menulis `TRANSFER_RETURN` ke outlet sumber; cancel draft tidak menulis movement, sedangkan cancel `in_transit` menulis `TRANSFER_RETURN` penuh `sent_qty`. Guard valuasi: inbound valued ke saldo non-kosong yang masih `needs_cost_baseline` ditolak `409 transfer_target_needs_cost_baseline` (dan inbound valued ke saldo non-kosong ber-WAC ≤ 0); inbound `legacy_unvalued` ke saldo non-kosong yang sudah bernilai (`needs_cost_baseline = false`) ditolak `409 transfer_unvalued_into_valued_stock`. Saldo kosong (`stock_qty = 0`) boleh membentuk baseline baru: valued inbound membersihkan `needs_cost_baseline`, sedangkan unvalued inbound menandai `needs_cost_baseline = true`. Semua guard berjalan sebelum penulisan movement di dalam transaksi sehingga rollback atomik. `reference_id = stock_transfer:{id}`, idempotency key `stock_transfer:{id}:out|in|ret:{itemId}`, dan replay dikembalikan dari event payload/fingerprint. Bahan `withTrashed()` tetap dapat diterima/dikembalikan. Variansi BOM memperlakukan `TRANSFER_IN`/`TRANSFER_RETURN`/`TRANSFER_OUT` sebagai mutasi inbound ledger (bukan usage), sehingga `A = opening + inbound - closing` tetap seimbang. `approve` menulis `stock_movements` `MANUAL_ADJUST` (`reference_id = stock_opname:{id}`, `idempotency_key = stock_opname:{id}:item:{itemId}`) untuk item bervariansi: jalur valued memakai `WacCalculationService` kind `adjust` (`cost_source = 'wac'`), jalur `needs_cost_baseline`/WAC ≤ 0 memakai `legacy_unvalued` dengan `unit_cost_snapshot`/`value_delta`/`variance_value` NULL. Zero-variance session tetap `posted` tanpa baris movement; hasil negatif di-rollback `409 opname_would_cause_negative_stock`.

## 6. Audit, Imutabilitas & Idempotensi

- Trigger PostgreSQL menolak UPDATE/DELETE pada tabel audit kritis: `orders`, `order_payments`, `table_qr_tokens` (tanpa DELETE; identitas/token hash immutable; hanya `active → revoked` dan update `last_scanned_at` saat aktif), `self_order_events` (append-only), `stock_movements`, `stock_opname_events` (append-only), `stock_opnames` (tanpa delete; terminal `posted`/`cancelled` immutable), `stock_opname_items` (terkunci saat parent terminal), `stock_transfer_events` (append-only), `stock_transfers` (tanpa delete; terminal `received`/`cancelled` immutable), `stock_transfer_items` (terkunci saat parent terminal), `purchasing_events` (append-only), `purchase_orders` (terminal `received`/`short_closed`/`cancelled` immutable), `purchase_order_items` (terminal immutable kecuali progres `invoiced_input_qty`), `goods_receipts`/`goods_receipt_items` (`posted`/`cancelled` immutable), `supplier_invoices` (voided immutable, tanpa delete) beserta itemnya, `supplier_payments` (tanpa delete; hanya `posted → voided` dengan jumlah/metode/identitas tidak berubah), `offline_sync_events` (append-only), `open_bill_events`, item Open Bill setelah fire, `cashier_shift_*` audit, `payment_events`, dan baris revisi. `orders` tetap immutable kecuali void serta kolom review offline (`inventory_deduction_status` hanya `deferred → posted`, `sync_review_status`).
- Operasi mutasi memakai `Idempotency-Key` + `request_fingerprint`, versi optimistik, serta transaksi yang ketat.
- `payment_events`, `payment_refunds`, dan `stock_movements` menyimpan payload/ref sanitized; `qr_string` asli tidak pernah masuk event/log/response BO.

## 7. Laporan

- `/reports` finansial (admin/manager): Order/Revenue View (berbasis `order_payments`) dipisahkan dari Gateway Cashflow/Intent View (berbasis `payment_intents`), sehingga refund `captured_unsettled` tidak membuat omzet negatif.
- `/reports/inventory` operasional (admin/manager/inventory): proyeksi RBAC server-side; role `inventory` hanya menerima kuantitas, tanpa field biaya/WAC/nilai (JSON & CSV), termasuk `stock_opname_events.payload` yang diserialisasi dengan allowlist non-finansial dan penyembunyian angka blind count saat `in_progress`.
- `Opname & Penyesuaian` adalah laporan mutasi penyesuaian stok (`ADJUSTMENT`/`MANUAL_ADJUST`), termasuk hasil posting sesi `stock_opnames`; sesi dikelola di `/inventory/opnames` (lock dilepas hanya saat `posted`/`cancelled`, tetap dipegang saat `reject`).
- Tab **Variansi BOM** (`/reports/inventory?tab=variance`) memakai `bom_source = 'current_recipe'` (eksplisit di API/UI), `anchored` vs `book_only` berdasarkan opname `posted` di periode, REVERSAL ditelusuri ke `reference_movement_id`, dan nilai `unvalued` ditampilkan “Belum bernilai” (bukan Rp 0). Mutasi `TRANSFER_OUT`/`TRANSFER_IN`/`TRANSFER_RETURN` masuk komponen inbound ledger dan dikecualikan dari usage, sehingga transfer tidak menimbulkan variansi semu.
- **Laporan Konsolidasi** (`/reports/consolidated`, filter `preset|date_from|date_to` maks. 92 hari, `outlet_ids[]`, `include_inactive`, `tz_mode`, `reference_timezone`):
  - Penjualan (admin/manager): agregasi `orders` completed per jendela outlet, tanpa merata-ratakan rasio; `aov_total = Σgrand_total / Σcompleted_order_count`, `gross_margin_pct = (Σcosted_net_proceeds − Σcosted_total_hpp) / Σcosted_net_proceeds`, sementara `uncosted_order_count`/`unvalued_order_count` dipisah dari margin. Tren harian dibucket ulang ke zona masing-masing outlet (atau zona referensi).
  - Stok & In-Transit (admin/manager/inventory): qty saldo `outlet_ingredients` saat ini + mutasi periode (termasuk `transfer_*_qty`) + daftar transfer `in_transit` aktif. Untuk admin/manager, `total_company_inventory_value = Σoutlet_inventory_value + in_transit_value`; item in-transit tanpa nilai ditandai `unvalued` dan tidak dianggap Rp 0 (nilai agregat NULL bila semua tidak bernilai). Proyeksi inventory Qty-only menghapus semua key nilai/biaya/unvalued dari JSON maupun CSV.
  - Export CSV memakai `CsvExportService` (batas 10.000 baris, throttle `report-export`, formula guard pada kolom teks `outlet_code`/`outlet_name`/`timezone`).

## 8. Thermal Printing & Local Print Bridge (`PRD-SR-PRT-001`)

### Data & layering

- Tabel: `outlet_printers` (koneksi `network` host/port atau `usb` device path, `chars_per_line` 32/42/48, `supports_cash_drawer`, versi optimistik per outlet), `print_station_routes` (jenis dokumen `receipt|kot|proforma|void|shift_report`, `station_key`, printer tujuan, `product_category_id` hanya untuk KOT; KOT per kategori unik dan route kategori-null unik per `(document_type, station_key)`), `print_jobs` (snapshot printer/stasiun/referensi, `batch_id`, `copy_number`, `is_reprint`, `source_job_id`, `content_base64` + `sha256` + `byte_length`, status `pending|printed|failed`, attempts/error), serta `print_job_events` append-only (trigger menolak UPDATE/DELETE).
- `App\Services\Printing\`: `EscPosEncoder` (init `ESC @`, sanitasi ASCII ketat, wrap ≤ `chars_per_line`, kolom kanan prioritas pada baris panjang, `ESC p` hanya untuk salinan pertama struk/buka laci, banner reprint atas-bawah), `PrintDocumentBuilder` (struk, KOT hanya ronde fired baru tanpa harga, proforma, void, Z-Report blind-close aman kasir, equal-split `BAGIAN i/N`), `PrintJobService` (routing, idempotensi, reprint, buka laci, PIN supervisor untuk aksi kasir).
- API BO (`/api/v1/backoffice`, `outlet.context`): `printers` GET/POST/PUT/DELETE + `POST /printers/{id}/test-print` (mutasi admin-only), `print-station-routes` GET/POST/PUT/DELETE, `print-jobs` GET list/show + `POST /{id}/reprint` + `POST /{id}/open-drawer`. Respons daftar/detail BO tidak menyertakan `content_base64`; aksi reprint/open-drawer mengembalikan job baru berisi `content_base64` + `preview`.
- API POS (`/api/v1/pos`, `pos.shift`): `GET /printing/config` (`pos-catalog`), `POST /printing/open-drawer` (`pin-verification`), `POST /print-jobs` (idempoten per `Idempotency-Key`, membuat satu job per printer tujuan; replay `Idempotent-Replay: true`), `POST /print-jobs/{id}/result`, `POST /print-jobs/{id}/reprint`, `POST /print-jobs/{id}/open-drawer`. Tipe `receipt` wajib `order_id`; `kot`/`proforma` wajib `open_bill_id` (KOT opsional `round_no`); `void` wajib `order_id` atau `open_bill_item_id`; `shift_report` wajib `shift_id` (authorize `viewZReport`). Reprint/buka laci wajib `reason` 5–255; kasir wajib PIN supervisor untuk buka laci dan untuk reprint bila `require_pin_for_reprint` aktif.
- Semua route dicerminkan di `routes/api_testing.php`; `backend/openapi.json` di-generate ulang via Scramble.

### Local bridge contract

- `tools/print-bridge/` adalah daemon Go stdlib-only, bind default `127.0.0.1:9199`; token wajib (`--token` / `PRINT_BRIDGE_TOKEN`). `POST /print` menerima body mentah ESC/POS (maks. 256 KB) dengan header `X-Bridge-Token` (atau `Authorization: Bearer`), `X-Job-Id` (dedupe LRU 5 menit), `X-Printer-Connection` (`network` default / `usb`), `X-Printer-Host`, `X-Printer-Port` (default 9100), `X-Printer-Usb-Path`.
- Keamanan: target jaringan hanya RFC1918/ULA (loopback butuh `--allow-loopback`), path USB dibatasi `/dev/` (override testing `--allow-any-usb-path`), CORS origin eksplisit (bukan wildcard) + preflight Private Network Access. `GET /health` publik untuk indikator POS; `GET /mock/printers` dan `POST /mock/printers/{port}/fault` (token) untuk mock printer `--mock-printer` di `9101/9102/9103` yang men-decode ESC/POS dan mensimulasikan `offline`/`paper_out`.
- POS `PrintService` membuat job backend lalu mengirim byte ke bridge tanpa memblokir alur kasir. Kegagalan bridge menghasilkan toast dengan Coba Lagi / fallback (WebUSB untuk printer USB bila tersedia, lalu cetak preview via browser). Status/report `printed|failed` dikirim balik ke `POST /print-jobs/{id}/result`. Pengaturan lokal (URL default `http://127.0.0.1:9199`, token, aktif/nonaktif, fallback browser) disimpan di localStorage; Print Center menampilkan riwayat sesi dan `PrintReceiptPreview` bersama di `frontend-shared`.
- Auto-print hooks POS: settle (receipt), fire KOT per ronde, proforma, void item, dan penutupan shift (Z-Report). UI BO `/settings/printers?tab=printer|routing|riwayat` memakai pola tab kanonik + remount per outlet + read-only manager/outlet nonaktif.


## 9. Kitchen Display System (`PRD-SR-KDS-001 v1.1`)

### Data & routing

- Tabel: `kds_stations` (role `kitchen|bar|checker`, SLA `warning/overdue/recall`, suara, default per role unik parsial per outlet, `linked_printer_id` nullable ke `outlet_printers`; checker dilarang terhubung printer; satu printer hanya untuk satu stasiun aktif), `kds_station_routes` (override `category` atau `product` unik per outlet -> stasiun produksi), `kds_tickets` (snapshot bebas nominal: sumber `open_bill_round|direct_order`, `source_group_key`, nomor/meja/tamu/channel, status `new|in_progress|ready|bumped|cancelled`, versi optimistik), `kds_ticket_items` (qty awal tidak pernah dipecah; `voided_qty`/`acked_void_qty` monoton, `last_void_*`), `kds_ticket_item_voids` (append idempoten per `source_key`), dan `kds_ticket_events` append-only (trigger menolak UPDATE/DELETE).
- Hook lifecycle memanggil `KdsTicketService` dari `OpenBillService` (`fire` per ronde baru, `voidItem`, `moveTable`, `moveGroup`, `cancel`, `forceCancel`), `OrderCheckoutService` (direct checkout), `PaymentIntentSettlementService` (direct QRIS settled sekali), dan `OrderVoidService`. Settlement Open Bill dan equal-split share tidak membuat tiket direct order; partial-qty split/void child ditelusuri ke root item via `split_from_item_id`; void per porsi menambah `voided_qty` dan wajib ack sebelum bump; bump/cancel terminal tidak diubah move table.
- Resolusi stasiun (hybrid, berurutan): override `product` -> override `category` -> warisan printer lewat `kds_stations.linked_printer_id` yang cocok dengan `print_station_routes` KOT aktif (`product_category_id` lalu route default) -> stasiun Kitchen default (lalu Kitchen aktif pertama) -> no-op bila tidak ada stasiun aktif. Tiket dikelompokkan per stasiun per ronde; idempotency key `open_bill:{bill}:r:{round}:st:{station}` / `order:{order}:st:{station}`.
- All-Day Count outlet-wide hanya menjumlahkan `active_qty = quantity - voided_qty` untuk item `new|in_progress` pada tiket aktif. `GET /api/v1/pos/kds/tickets` mendukung `scope=active|history`, `station_id`, `updated_after`, `limit` dan mengembalikan `server_time` detik, `full_sync`, `tickets`, `removed_ticket_ids`, `all_day_counts`; `GET /api/v1/pos/kds/expo` mengelompokkan tiket per `source_group_key`.

### API & RBAC

- BO `/api/v1/backoffice/kds/*` (`outlet.context`): `stations` GET/POST/PUT/DELETE (`expected_version`; delete nonaktifkan stasiun, `409 kds_station_in_use` bila masih dipakai routing kecuali `detach_routes=true`), `routes` GET/PUT (replace atomik). Admin/manager saja; inventory/kitchen ditolak. Outlet nonaktif memaksa baca saja (`409 outlet_inactive`).
- POS `/api/v1/pos/kds/*` **tidak memakai `pos.shift`**: middleware `auth:sanctum`, `active`, `role:admin,manager,kitchen,cashier`, `outlet.context`. Semua GET boleh untuk cashier (read-only); mutasi (`items/{item}/status`, `tickets/{ticket}/status`, `items/{item}/ack-void`, `expo/bump-group`) hanya `admin,manager,kitchen`; `inventory` 403. Respons seluruh endpoint KDS zero-money (tanpa harga/subtotal/pajak/diskon/total/pembayaran/biaya); UI merender teks catatan/nama tanpa `v-html`.
- Frontend: BO `/settings/kds` (pengelolaan stasiun & routing), POS `/kds` memakai `KdsLayout` terpisah dari `PosLayout`/`PosTopbar`; router mengarahkan role `kitchen` langsung ke `/kds` tanpa shift, sedangkan cashier tetap `/home` dan dapat membuka `/kds` read-only. Kiosk melakukan polling 3 detik (inkremental + `removed_ticket_ids`), menampilkan All-Day Count, Expo, riwayat/recall, ack void, suara WebAudio, dan Screen Wake Lock.

### Lock order & concurrency

- Mutasi tiket KDS selalu mengunci `kds_tickets (id ASC)` -> `kds_ticket_items (id ASC)` (dan tidak pernah menulis/mengunci `raw_materials`, `outlet_ingredients`, `open_bills`, atau `orders`). Hook void/bump bersamaan diserialisasi oleh baris tiket: pemenang bump membuat tiket `bumped` tanpa void tertunda, sedangkan pemenang void menandai item pending ack dan bump berikutnya ditolak `409 void_ack_required`. Dua bump/status bersamaan: satu sukses, satu `409 version_conflict`, tanpa deadlock (diuji multi-proses PostgreSQL di `KdsConcurrencyTest`).
- Kode konflik stabil: `version_conflict`, `kds_station_in_use`, `void_ack_required`, `kds_items_not_ready`, `kds_invalid_state`, `kds_recall_window_expired`.

## 10. Purchasing (`PRD-SR-PUR-001 v1`)

### Data & alur

- Tabel: `suppliers` + `supplier_items` (SKU supplier, satuan beli, faktor konversi, harga terakhir, min order), `purchase_orders` + `purchase_order_items`, `goods_receipts` + `goods_receipt_items`, `supplier_invoices` + `supplier_invoice_items`, `supplier_payments`, serta `purchasing_events` append-only. Nomor PO/GR memakai sequence atomik per outlet+tanggal lokal (`outlet_po_sequences`, `outlet_gr_sequences`). Prefix `PO-`/`GR-` `{OUTLET_CODE}-{YYYYMMDD}-{0001}`.
- PO disusun dengan bcmath: `ordered_base_qty = ordered_input_qty × conversion_factor_snapshot`, diskon hanya level baris, `tax_treatment` `non_pkp_capitalize|pkp_exclude_from_cost`, `is_tax_inclusive` true/false; PPN dihitung dari DPP; `unit_price_gross > 0` wajib. PO draft dapat diedit; issue mengubah status; terminal (`received|short_closed|cancelled`) immutable di trigger. `short-close`/`cancel` menolak draft receipt yang belum selesai.
- Posting GR wajib `Idempotency-Key` + `version`. Kuantitas `rejected_input_qty` tidak menambah stok dan tidak mengurangi sisa PO; `received_input_qty` tidak boleh melebihi sisa (`409 gr_exceeds_po_remaining`). Biaya baris: penerimaan parsial `round(line_capitalizable_cost_total × received / ordered, 2)`; penerimaan terakhir (closing) memakai `line_capitalizable_cost_total − posted_inventory_cost_total` sehingga drift Rp0 hilang. GR menulis `stock_movements` `PURCHASE_IN` langsung dalam transaksi yang sama (tanpa jalur approval anomali dan tanpa blok `stock_opname_active_locks`), `reference_id = goods_receipt:{id}`, `idempotency_key = goods_receipt:{id}:item:{itemId}`, `cost_source = 'purchase'`. Guard baseline WAC yang sama berlaku (`409 inventory_target_needs_cost_baseline`) dan seluruh posting rollback atomik. Bahan soft-deleted tetap dibaca/dikunci dengan `withTrashed()`.
- `InventoryService::reverseMovement` menolak reversal generik `PURCHASE_IN` dengan `reference_id` berawalan `goods_receipt:` (`ReversalNotAllowedException`); UI Stock Movements menyembunyikan tombol reversal dan menautkan baris ke detail Penerimaan Barang.
- Invoice supplier: `normalized_invoice_number` (trim, collapse whitespace, uppercase) unik parsial per supplier `(supplier_id, normalized_invoice_number) WHERE status <> 'voided'`; duplikat aktif `409 duplicate_invoice_number`. `billed_input_qty <= received_input_qty − invoiced_input_qty` dicek di bawah lock PO item (`409 invoice_exceeds_goods_receipt`) dan menaikkan `invoiced_input_qty`. `price_variance` dihitung dari selisih DPP/unit sebelum PPN; bila total ≠ 0 wajib `variance_reason` (admin/manager) atau 422. Pembuatan/void invoice tidak pernah menulis `stock_movements`/`outlet_ingredients` (tidak ada revaluasi WAC retroaktif). Due date default `invoice_date + payment_terms_days_snapshot` (tanggal lokal outlet).
- Void invoice hanya bila `paid_amount == 0` (`409 invoice_not_voidable`), mengembalikan `invoiced_input_qty` PO item; setelah void nomor invoice supplier dapat dipakai kembali. Invoice voided immutable.
- Pembayaran supplier: `Idempotency-Key` wajib (unique per payment + `request_fingerprint`, replay mengembalikan pembayaran yang sama, payload berbeda `409 idempotency_conflict`), overpayment `409 invoice_overpayment`, status invoice `unpaid → partially_paid → paid`; void payment wajib alasan dan mengembalikan `paid_amount`/status invoice. Tidak ada delete payment; trigger hanya mengizinkan `posted → voided` tanpa mengubah amount/method/identitas.
- AP Aging: hanya invoice `unpaid|partially_paid`, `remaining = grand_total − paid_amount`, bucket menurut `due_date` vs tanggal bisnis lokal outlet (`outlet.timezone`) atau `as_of_date`: `not_due`, `overdue_1_7`, `overdue_8_30`, `overdue_31_60`, `overdue_61_plus`.
- Export CSV (PO, invoice, AP Aging) memakai `CsvExportService`: batas 10.000 baris (`422 export_limit_exceeded`), throttle `report-export` 10/menit, guard formula injection pada kolom teks.

### API & RBAC

- Semua route di `/api/v1/backoffice/purchasing/*` (dicerminkan di `routes/api_testing.php`) berada di grup BO `role:admin,manager,inventory` + `outlet.context`:
  - `suppliers*` GET boleh admin/manager/inventory (inventory menerima proyeksi ringkas tanpa bank/termin/items); mutasi admin/manager saja.
  - `goods-receipts*` + `receivable-pos` boleh ketiga role; untuk `inventory`, resource & event payload di-whitelist Qty-only (tanpa biaya/nilai/harga).
  - `purchase-orders*`, `invoices*`, `payments*`, `ap-aging*` hanya admin/manager (inventory 403; cashier/kitchen 403 dari middleware BO).
- Nomor PO/GR/export invoice/AP aging dilindungi `version` optimistik; `409 outlet_inactive` berlaku untuk mutasi pada outlet nonaktif.

### Lock order & concurrency

- GR: `outlets → purchase_orders → goods_receipts → purchase_order_items (id ASC) → raw_materials (id ASC, withTrashed) → outlet_ingredients (outlet_id ASC, raw_material_id ASC)`.
- Invoice/payment: `outlets → purchase_orders → purchase_order_items (id ASC) → supplier_invoices → supplier_payments`; tidak pernah mengunci `raw_materials`/`outlet_ingredients`.
- Uji multi-proses PostgreSQL: double-post GR yang sama (satu sukses, satu 409, satu movement), dua GR 6+6 pada PO 10 (satu sukses, satu `409 gr_exceeds_po_remaining`, tanpa deadlock), dan dua pembayaran 600k pada sisa invoice 1M (satu sukses, satu `409 invoice_overpayment`, tanpa deadlock) ada di `backend/tests/Feature/Api/V1/BackOffice/Purchasing/PurchasingConcurrencyTest.php` dan `PurchasingPaymentConcurrencyTest.php`.

### UI

- BO `/purchasing/suppliers`, `/purchasing/purchase-orders`, `/purchasing/goods-receipts`, `/purchasing/goods-receipts/:id`, `/purchasing/invoices`, `/purchasing/invoices/:id`, `/purchasing/payments`, `/purchasing/ap-aging`; sidebar grup **Pembelian** (inventory hanya Supplier + Penerimaan Barang). Halaman detail GR menyembunyikan kolom biaya untuk inventory dan menampilkan riwayat event; Invoice detail memuat form pembayaran, daftar pembayaran + void, dan void invoice.

## 11. Offline-First Bounded Outbox (`PRD-SR-OFF-001`)

### Data & alur

- Tabel: `pos_devices` (kode `POS{n}` unik per outlet, `is_active`, `last_catalog_version`/`last_seen_at`/`last_synced_at`), kolom offline non-breaking pada `orders` (`client_order_uuid` unique parsial, `pos_device_id`, `offline_ref_number` unik parsial per outlet, `is_offline_order`, `device_occurred_at`, `offline_occurred_at`, `synced_at`, `catalog_version_snapshot`, `inventory_deduction_status`, `sync_review_status`), `offline_sync_issues` (severity `info|needs_review`, status `open|resolved|ignored_info`, `details` JSONB, resolver + catatan), dan `offline_sync_events` append-only (trigger menolak UPDATE/DELETE). Trigger `orders_prevent_mutation` tetap mengunci field finansial dan hanya mengizinkan perubahan void atau `inventory_deduction_status` (`deferred → posted`) / `sync_review_status`.
- Bootstrap `GET /pos/offline-bootstrap` (di belakang `pos.shift`) deterministik SHA-256 `catalog_version` dan **zero-cost** (harga jual, varian, modifier, pajak/service charge, kanal direct, metode `cash|edc_debit|edc_credit`; tanpa HPP/WAC/biaya/supplier). `POST /pos/offline/devices/register` idempoten per `device_uuid`.
- `POST /pos/sync/orders` berjalan **tanpa `pos.shift`** agar outbox shift lama/tertutup tetap bisa diunggah, namun memverifikasi kepemilikan shift dan outlet/perangkat; maks. 25 order per batch dan **transaksi DB independen per order** (`partial success`). Payload order memakai harga snapshot + pajak snapshot; server menghitung ulang seluruh aritmetika dengan `BcMath` dan menolak `rejected_validation` bila `line_subtotal`/`grand_total` tidak cocok. `clock_offset_ms` dikoreksi dan timestamp > 5 menit di masa depan di-clamp + issue `clock_skew_detected` (info); order > 15 menit melewati hook KDS + `kds_suppressed` (info); shift tertutup + `late_after_shift_close` (needs_review); perubahan harga/item hilang + `price_mismatch`/`catalog_item_missing` (order tetap diterima dengan harga snapshot). Replay `client_order_uuid` mengembalikan `already_synced`, termasuk bila checkout online sempat tersimpan dengan UUID yang sama sebelum timeout.
- **SAVEPOINT `SALE_OUT`:** pemotongan stok seluruh item dibungkus nested transaction; bila stok kurang atau saldo `stock_qty > 0` masih `needs_cost_baseline`/WAC ≤ 0, hanya blok stok yang rollback, order + pembayaran tetap tersimpan dengan `inventory_deduction_status = 'deferred'` dan issue `stock_shortage_deferred`/`baseline_blocked_deferred` (`needs_review`). `POST /backoffice/offline-sync/issues/{id}/retry-stock-deduction` idempoten (`offline-sale-out`/`order-{id}-sale-{material}`), menutup seluruh issue `*_deferred` order, dan set `sync_review_status = 'resolved'` bila tidak ada `needs_review` terbuka lain. `POST /issues/{id}/resolve` wajib `resolution_note`.
- Outlet/perangkat nonaktif menolak sync normal (`409 outlet_inactive` / `403 device_deactivated`) tanpa menghapus outbox; hanya `admin` dengan `admin_override=true` + `override_reason` (5–255) yang dapat mengunggahnya, dicatat issue override + event `admin_override_synced`.

### API, frontend & RBAC

- POS: `POST /pos/offline/devices/register`, `GET /pos/offline-bootstrap`, `POST /pos/sync/orders` untuk `admin|manager|cashier` (`inventory`/`kitchen` 403; cashier hanya shift miliknya). BO: `/backoffice/offline-sync/devices` (GET + `/{id}/deactivate`) dan `/backoffice/offline-sync/issues` (GET filter status/severity/type/tanggal + `open_needs_review`, `/{id}/retry-stock-deduction`, `/{id}/resolve`) untuk `admin|manager` + `outlet.context`; semuanya dicerminkan di `routes/api_testing.php`.
- `frontend-pos`: `vite-plugin-pwa` hanya meng-cache app shell; seluruh `/api/*`, `/sanctum/*`, `/api-test/*` wajib `NetworkOnly`. IndexedDB (`fake-indexeddb` di Vitest) menyimpan device/catalog/session/outbox; `Web Locks` mencegah double-flush (fallback lease); `OfflineReceipt.vue` (`window.print()`) menandai **`STRUK OFFLINE — MENUNGGU SINKRONISASI`** + nomor `OFF-...` tanpa encoder backend/open drawer; topbar menampilkan status koneksi, panel antrean, `storage.persist()`, dan Admin Override. Reload offline memulihkan sesi ≤ 24 jam dari IndexedDB; Logout/Ganti Outlet/Tutup Shift/Reset diblokir saat outbox > 0; QRIS dinamis, Open Bill, Split Bill, KDS, void, diskon override, dan open drawer nonaktif saat offline.
- `frontend-back-office`: `/operations/offline-sync` (grup sidebar **Operasional**, badge `open_needs_review`) dengan tab **Antrean Review Sync** (filter, detail perbandingan snapshot vs katalog aktif, tautan order, Retry untuk `*_deferred`, Tandai Selesai + catatan wajib, catatan dampak Variansi BOM) dan **Perangkat Kasir** (status, versi katalog, waktu sync, nonaktifkan).
- Uji multi-proses PostgreSQL: dua sync paralel `client_order_uuid` sama → 1 order + 1 set `SALE_OUT` (`synced` + `already_synced`, 0 deadlock) dan dua retry paralel issue `deferred` sama → 1 set `SALE_OUT` (0 dobel potong, 0 deadlock) di `backend/tests/Feature/Api/V1/Offline/OfflineSyncConcurrencyTest.php`.

## 12. Hardening Produksi (`PRD-SR-OPS-001`)

### Runtime 3 Peran & Plan B Worker

- Satu image `backend` digunakan untuk tiga service Compose: `backend` (HTTP app), `worker`, dan `scheduler`. Entrypoint memakai `exec docker-php-entrypoint "$@"` agar proses PHP menjadi PID 1 dan menerima `SIGTERM` untuk graceful shutdown; migrasi default hanya dijalankan peran app (worker/scheduler `RUN_MIGRATIONS=false` otomatis).
- **Plan B `queue:work`:** `laravel/horizon` v5 stabil belum mendukung Laravel 13 (`illuminate/* ^12`), jadi worker menjalankan `php artisan queue:work redis --queue=webhooks,payments,default --sleep=1 --tries=3 --timeout=60 --max-time=3600 --memory=128`. Belum ada job aplikasi yang di-dispatch saat ini; fondasi antrean siap untuk job async berikutnya. Worker Compose memakai `stop_grace_period: 105s` (> timeout 60s).
- Tidak ada dashboard `/horizon` pada Plan B (paket tidak terpasang, rute 404). Bila Plan A diadopsi setelah Horizon mendukung Laravel 13, dashboard wajib default nonaktif dan hanya boleh diakses `admin` aktif tanpa bypass `APP_ENV`; sampai saat itu `HORIZON_DASHBOARD_ENABLED=false` dipertahankan.

### Isolasi Redis & Invariant Antrean

- Koneksi Redis terpisah: `default` DB 0, `cache` DB 1 (termasuk `lock_connection` cache), `queue` DB 2 dengan prefix `HORIZON_PREFIX` (default `selarasa_horizon:`), `session` DB 3. `CACHE_STORE=redis` dan `QUEUE_CONNECTION=redis` di produksi; `VPS` Redis wajib `maxmemory-policy noeviction` agar job pembayaran tidak ter-evict.
- `config/queue.php`: `connections.redis.connection = queue`, `retry_after = 90` (> timeout job 60), `after_commit = true` agar job di dalam transaksi DB baru terlihat worker setelah commit.
- `config/ops.php`: default queue prioritas `webhooks,payments,default`, `worker.mode = queue_work`, timeout 60, stop grace 105, ambang heartbeat scheduler 180 detik.

### `ops:health` & Endpoint Internal

- `php artisan ops:health [--json] [--allow-stale-heartbeat]` memeriksa database, ping `redis_cache`/`redis_queue` + isolasi DB, heartbeat scheduler, ukuran antrean + `failed_jobs`, konfigurasi dual-secret (`payments_config`), `payment_channels`, `self_order` (`{ enabled, active_qr_count, pending_confirmation_count }` zero-secret), dan driver runtime. Exit `0` untuk `ok`/`degraded` (warning non-kritis), exit `1` untuk `fail`.
- `GET /api/v1/backoffice/ops/health`: middleware `auth:sanctum`, `active`, `role:admin`, throttle `30,1`, **tanpa `outlet.context`** (tanpa header `X-Outlet-Id`); respons JSON identik dengan `ops:health --json` tanpa secret/PII (`200` healthy, `503` degraded/fail). Dicerminkan di `routes/api_testing.php` tanpa throttle.
- `SchedulerHeartbeat` (dipanggil schedule tiap menit) menulis `ops:scheduler:last_heartbeat_at` ke cache store default (Redis produksi) TTL 1 jam dan opsional memanggil URL monitor eksternal dengan timeout 5 detik; kegagalan ping hanya warning tanpa URL/secret di log.

## 13. Mixed Split Payment & Selective Refund Restock (`PRD-SR-PAY-002 v1.0`)

### Mixed Split (Multi-Tender)

- Order multi-tender memakai status `partially_paid` dengan ringkasan `orders.paid_amount`/`remaining_amount`. Leg pembayaran tersimpan di `order_payments` (`applied_amount`, `tendered_amount`, `status posted|voided`, `voided_by/at/reason/reference`, `idempotency_key`); perubahan hanya mengizinkan transisi `posted → voided`, sedangkan order `partially_paid` hanya boleh menjadi `completed` atau `cancelled` dan item/snapshot finansial tetap immutable. Audit sesi di `order_payment_events` append-only.
- `POST /pos/orders/checkout` menerima `payments[]`/`tenders[]`; total parsial membuka sesi. `POST /pos/orders/{id}/payments` menambah leg Tunai/EDC atau membuat `qris_dynamic` (maks. 1 QRIS pending aktif per order via partial unique index `payment_intents_order_pending_unique`), `POST .../cancel-session` mem-void leg Tunai/EDC (wajib referensi/konfirmasi EDC) setelah tidak ada QRIS pending, dan `GET /pos/orders/partially-paid` memulihkan sesi setelah reload. Open Bill settle penuh mendukung sesi parsial tanpa duplikasi KDS; share Split Bill tetap single-tender.
- Tunai hanya menaikkan `expected_cash` sebesar `applied_amount`; `open_drawer` dikembalikan saat leg Tunai dicatat. `SALE_OUT`, KDS direct order, dan `BILL_SETTLED` Open Bill dieksekusi tepat sekali saat `remaining_amount = 0`. Webhook QRIS yang kalah balapan dari pelunasan manual masuk `captured_unsettled` dengan `paid_amount === grand_total` tetap utuh. `close-shift` menolak `409 shift_has_partially_paid_orders` selama ada sesi parsial/pending QRIS.
- Refund lintas metode memakai `allocations[]` per `order_payment_id` (wajib untuk order multi-leg) dan cap `applied_amount − refunded/processing` per leg; hanya alokasi QRIS yang memanggil gateway Midtrans, sedangkan leg manual dicatat sebagai refund `provider=manual` tersinkron. Endpoint: `POST /backoffice/orders/{order}/refunds` dan perluasan `POST /backoffice/payments/intents/{uuid}/refunds` (keduanya dicerminkan di `routes/api_testing.php`).
- Lock order mixed split: `outlets → cashier_shifts → orders → order_payments → payment_intents → raw_materials (id ASC, withTrashed) → outlet_ingredients`. Uji multi-proses: `backend/tests/Feature/Payment/MixedPaymentConcurrencyTest.php` (Cash vs webhook QRIS, dua QRIS paralel, dan double-retry restock).

### Selective Auto-Restock Pasca-Refund

- Flag master `products.allow_restock_on_refund` default `false`; hanya `admin`/`manager` yang dapat mengirim `restock_items[]` (`cashier`/`inventory` 403). Restock diblokir `409 restock_blocked_offline_deferred` untuk order offline `inventory_deduction_status=deferred`, dan wajib menemukan snapshot `SALE_OUT` per `order_item` (`order_item_id`) atau menolak `409 restock_missing_sale_out_snapshot`.
- Tipe ledger khusus `REFUND_RESTOCK` (inbound) dengan biaya historis dari `SALE_OUT` asli. Restock penutup memakai exact closing remainder (`orig_qty − already`, `orig_cost − already`) sehingga pengembalian 100% menghasilkan drift Rp0; parsial memakai proporsi `BcMath` terhadap qty/recipe. Idempotency key `refund-restock:{refund_id}:{order_item_id}:{raw_material_id}`, referensi `refund_restock:{refund_restock_item_id}`, dan `withTrashed()` untuk bahan terarsip. Keterbatasan saat ini: order offline multi-item yang sudah `posted` masih menulis `SALE_OUT` agregat tanpa `order_item_id` (fallback hanya untuk order satu item), sehingga restock item-nya ditolak `409 restock_missing_sale_out_snapshot`; order offline `deferred` tetap diblokir `409 restock_blocked_offline_deferred`.
- Refund Tunai/EDC mengeksekusi `REFUND_RESTOCK` atomik dalam transaksi refund (guard baseline WAC menolak `409 inventory_target_needs_cost_baseline` dan me-rollback seluruh refund). Refund QRIS menyimpan `refund_restock_items.status = pending_gateway` tanpa menyentuh stok; saat refund `succeeded` posting berjalan dalam `SAVEPOINT` per item, bila baseline WAC memblokir maka refund tetap `succeeded` dan item menjadi `deferred` (`deferred_reason=baseline_blocked`). `failed` membatalkan item `pending_gateway`.
- Tabel `refund_restock_items` (unique `refund_id, order_item_id`) + `refund_restock_events` append-only dengan trigger immutability. `InventoryService::reverseMovement` menolak reversal generik `REFUND_RESTOCK`. BOM Variance, ringkasan inventory, dan laporan konsolidasi memperlakukan `REFUND_RESTOCK` sebagai inbound sah/netral variansi. Endpoint BO: `GET /backoffice/inventory/refund-restocks`, `POST .../{id}/retry`, `POST .../{id}/dismiss` (catatan wajib; admin/manager untuk mutasi), dicerminkan di `routes/api_testing.php`. UI: toggle produk di `/catalog/products`, halaman `/inventory/refund-restocks`, label `REFUND_RESTOCK` tanpa tombol reversal di Stock Movements, modal refund POS dengan alokasi per leg dan opt-in restock.


## 14. Multi-Channel Payment Gateway Remote (`PRD-SR-PAY-003 v1.1`)

### Data, status & trigger

- `payment_links` menyimpan `token_hash` SHA-256 (unik), status `active|paid|expired|cancelled`, `amount`, `allowed_channels`, `fulfillment_mode` (`immediate|preorder`), `expires_at`, `paid_at/cancelled_at`, `created_by`, dan partial unique index `(order_id) WHERE status='active'`. Trigger hanya mengizinkan `active → paid|expired|cancelled`; baris terminal dan DELETE ditolak; token plaintext tidak pernah disimpan.
- `orders`: status baru `awaiting_remote_payment` (kolom status diperlebar), flag `is_remote_order`, `suppress_kds`, `kds_released_at`, nullable `cashier_shift_id`/`completed_at`; constraint mengikat order remote ke shift NULL (`orders_remote_shift_check`) dan `awaiting_remote_payment` harus `completed_at IS NULL`. Trigger `orders_prevent_mutation` hanya mengizinkan `awaiting_remote_payment → completed` (field pembayaran/stok/KDS) atau `awaiting_remote_payment → cancelled` (alasan batal), dan mempertahankan immutability order selesai/void.
- `payment_intents`: `payment_link_id`, `is_shift_bound` default `true` (remote `false` + `cashier_shift_id NULL`), `channel_provider` (bank/e-wallet), `fraud_status` (`accept|challenge|deny`), `dispute_status` (`none|open|won|lost`), `instruction_payload` (write-once), card metadata (`masked_card`, `card_type`, `card_bank`, `approval_code`, write-once). `source_type='payment_link'`, method `qris|va|ewallet|card_3ds`, status termasuk `pending_review`. Partial unique index menjaga satu intent `pending`/`pending_review` per order/link. Trigger menegakkan whitelist kolom, write-once (`captured_amount/at`, `external_payment_id`, `settled_order_id`, `instruction_payload`, metadata kartu), transisi status, transisi fraud/dispute, dan `pending_review` wajib `captured_amount/captured_at` NULL.
- `payment_channel_events` append-only (trigger menolak UPDATE/DELETE) mencatat `link_created/reissued/cancelled/expired/paid`, `channel_selected`, `fds_challenge/accepted/denied`, `chargeback_received`, `manual_refund_routed`, `late_settlement_captured`, `stock_deferred`, `stock_deduction_posted`, `kds_released`, dll.

### Gateway, webhook & settlement

- Kontrak baru `RemoteChannelGatewayInterface` + DTO `RemoteChargeRequest/Result` + `MidtransRemoteChannelClient` (Core VA/e-wallet, Snap card) + `SandboxRemoteChannelClient` + `RemoteChannelGatewayRouter`; **tidak mengubah** `GatewayClientInterface`/`MidtransCoreApiClient`/`SandboxGatewayClient` untuk QRIS. Semua HTTP call provider di luar transaksi DB (TX A intent → call → TX B simpan instruction).
- Payload instruction divalidasi allowlist (`PAYMENT_ALLOWED_REDIRECT_HOSTS`, `PAYMENT_ALLOWED_DEEPLINK_SCHEMES`); URL di luar allowlist menolak `422 invalid_gateway_url` dan menandai intent `failed`. Payload/webhook disanitasi (`PaymentPayloadSanitizer`) — tidak ada PAN/CVV/secret/token di event/log/response BO; Qr string/QR image QRIS tetap tidak pernah keluar BO.
- Webhook provider yang sama (`/webhooks/payments/{provider}/{profile}`) memproses VA/e-wallet/kartu: `capture`+`challenge` → `pending_review` tanpa captured amount/at, `accept`/`settlement` → `captured` → settlement, `deny` → `failed`; chargeback → `dispute_status=open` + event + dispatch `needs_attention`. Metadata kartu diambil dari payload tersanitasi (bukan PAN).
- Settlement remote (`PaymentIntentSettlementService::settleRemoteInTransaction`): kunci `outlets → payment_links → orders → payment_intents`; order awaiting dilengkapi `order_payments` method remote, lalu `OrderCompletionService::complete` menjalankan `SALE_OUT` per item dalam nested transaction/SAVEPOINT. Bila stok/baseline gagal: order tetap `completed`, `inventory_deduction_status='deferred'`, `sync_review_status='needs_review'`, event `stock_deferred`; retry lewat `POST /backoffice/orders/{order}/retry-stock-deduction|retry-stock`. `suppress_kds` menahan tiket sampai `POST /backoffice/orders/{order}/release-kds`. Link active menjadi `paid`; bila link sudah `expired` saat capture → event `late_settlement_captured`; bila order sudah cancelled → `captured_unsettled`.
- Webhook capture ganda/balapan settle atau cancel link diserialisasi oleh lock baris; uji multi-proses PostgreSQL ada di `backend/tests/Feature/Payment/RemotePaymentConcurrencyTest.php` (capture ganda, initiate ganda, webhook vs cancel link).

### Scheduler, refund, laporan & kesehatan

- `payment:reconcile-remote` (tiap menit, `withoutOverlapping(2)->onOneServer()`) meng-expire link/pending remote yang jatuh tempo dan polling status provider; `payment:intents:expire` + blocker shift dibatasi ke intent QRIS in-shift (`is_shift_bound=true`).
- Refund: `PaymentRefundService` memilih gateway QRIS lama atau `RemoteChannelGatewayInterface` untuk e-wallet/kartu; VA dirutekan manual (`manual_refund_required` + event `manual_refund_routed`). `PaymentRefundResource` menyertakan `payment_method`, `channel_provider`, `refund_routing`.
- Laporan: `ReportQueryService` memakai `leftJoin` ke `cashier_shifts` untuk order remote (`cashier_shift_id NULL`), `by_payment_method` mengelompokkan `va/ewallet/card_3ds` sebagai `provider_group='remote'`, dan laporan shift menyediakan group `remote` (`remote_order_count`, `remote_grand_total`, `net_proceeds`). `ops:health` menambahkan `checks.payment_channels` (flags + counters) tanpa secret.
- Frontend: POS route publik `/pay/:token` (guard melewati auth/shift lebih awal, HTTP client publik terpisah tanpa cookie/CSRF, polling 3 detik, instruksi VA/e-wallet/kartu, countdown/refresh/cancel); Workbox `NetworkOnly` + `navigateFallbackDenylist` untuk `/pay/` dan `/api/v1/public/pay/`. BO `/finance/payment-links` (admin/manager, `outlet.context`) menampilkan status channel, daftar/detail/event link, form pembuatan link (sales channel + item + channel + fulfillment/TTL), cancel/reissue, retry stok dan release KDS. Semua route API dicerminkan di `routes/api_testing.php`; endpoint publik dikecualikan dari CSRF stateful meski origin POS mengirim cookie/Origin.


## 15. Self Order QR Meja (`PRD-SR-SO-001 v1.1`)

### Data & keamanan publik

- `table_qr_tokens` menyimpan `token_hash` SHA-256 (unik, plaintext 32 byte hanya dikembalikan sekali saat generate/regenerate), satu token aktif per meja (partial unique index), `last_scanned_at` di-throttle ≥ 60 detik, trigger menolak DELETE/perubahan identitas dan hanya mengizinkan `active → revoked` (revoked immutable). `outlet_self_order_settings` menyimpan toggle outlet, `self_order_require_confirmation` (MVP wajib true), channel direct aktif, batas pending 1–10, batas item 1–100, dan TTL 5–180 menit.
- Katalog produk/varian/modifier mendapat `public_id` UUID unik (backfill + default DB + auto-UUID Eloquent); API publik hanya memakai UUID tersebut tanpa ID internal, HPP/margin, stok detail, nama staf, atau data outlet sensitif.
- `self_order_requests` menyimpan status staging `pending_confirmation|confirmed|rejected|expired|cancelled`, snapshot harga/channel, `request_code` `SO-YYYYMMDD-XXXXXX`, hash tracking token turunan HMAC-SHA256 (`so-track:v1|{qr_id}|{request_code}|{idempotency_key}`), hash payload idempotensi (unik per token QR), `open_bill_id`/`open_bill_round_no` saat konfirmasi, `reviewed_by`/`reject_reason`, dan snapshot item (`self_order_request_items`). `self_order_events` append-only; `open_bill_items.self_order_request_id` dan `kds_tickets.is_self_order` menandai asal Self Order.
- API publik `/api/v1/public/self-order/{token}`: `GET /` (info), `GET /menu`, `POST /quote`, `POST /requests` (wajib `Idempotency-Key`), `GET /requests/{trackingToken}`, `POST /requests/{trackingToken}/cancel` (alias `/orders` dan `DELETE` cancel). Tanpa Sanctum/CSRF, security headers publik (`no-store`, `noindex`, `no-referrer`), `RejectCardDataFields`, rate limit `public-self-order-read` 60/menit per IP, `public-self-order-submit` 10/menit per `(token_hash + IP)` + 30/menit per IP (key memakai SHA-256 hash token QR, tanpa plaintext token), dan `public-self-order-tracking` 30/menit per IP. Mirror tanpa throttle di `routes/api_testing.php`. Request `pending_confirmation` yang melewati TTL di-expire oleh command `self-order:expire-pending` (scheduler setiap menit, `withoutOverlapping(2)`, `onOneServer()`) selain lazy expire saat read; `ops:health` menyertakan check zero-secret `self_order`. Replay payload sama `200` + token yang sama; payload berbeda `422 idempotency_key_payload_mismatch`; harga berubah `409 price_changed`.

### Konfirmasi kasir & konflik

- POS `GET /api/v1/pos/self-orders` (`pos.shift`; disabled → `{enabled:false,data:[],pending_count:0}`), `POST /{id}/confirm`, `POST /{id}/reject` (alasan 5–255). BO `/api/v1/backoffice/self-order/{tables,tables/{table}/qr,tables/{table}/qr/revoke,settings,requests}` untuk `admin`/`manager` (mutasi QR/settings admin-only; inventory 403; outlet nonaktif read-only; `SELF_ORDER_PUBLIC_BASE_URL` wajib HTTPS di produksi, fallback `FRONTEND_POS_URL`).
- Submit/konfirmasi menolak `409 open_bill_locked_by_split` (split group aktif/lebih dari satu bill satu grup, equal-split parent/share), `409 open_bill_channel_mismatch`, `409 open_bill_has_pending_payment` (intent `pending|pending_review|captured|captured_unsettled` belum resolve atau order `partially_paid`), `409 outlet_not_accepting_orders` (tanpa shift aktif), `409 table_pending_limit_reached`, `409 self_order_invalid_state`/`self_order_request_expired`. Konfirmasi mengecek ulang harga/pajak/service charge terhadap snapshot request (`409 price_changed_since_submit`), ketersediaan varian/modifier/outlet/channel dan soft-check stok (`422 item_unavailable`), lalu rollback seluruh transaksi dan meninggalkan request pending dengan event `request_confirm_failed` di luar transaksi. Item Self Order di-fire sebagai ronde khusus sehingga draft kasir lain di bill yang sama tidak ikut terkirim; KDS ticket ditandai `is_self_order` dan UI KDS menampilkan badge `Self Order`.
- Frontend: POS `/order/:token` (tanpa auth/shift, client publik tanpa cookie, offline guard, cart/review/quote/status/cancel, persist tracking token localStorage; Workbox NetworkOnly + denylist `/order/`), antrean kasir di topbar (`SelfOrderQueueModal`, polling 8–15 detik, guard offline, confirm/reject). BO `/self-order?tab=meja|pengaturan|riwayat` memakai `qrcode` client-side untuk render QR; modal token sekali tampil; halaman di-remount per outlet. Runbook operasional: [`self-order-runbook.md`](self-order-runbook.md).
- Uji: `SelfOrderApiTest`, `SelfOrderConfirmationTest`, dan 4 race multi-proses PostgreSQL (`SelfOrderConcurrencyTest`: submit idempoten, batas pending per meja, confirm-vs-confirm, confirm-vs-reject).
