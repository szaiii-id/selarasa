# Multi-outlet scope: single-outlet behaviour today, multi-outlet-ready schema

**Status:** Accepted (2026-12-20)
**Scope:** seluruh backend SelaRasa dan modul frontend yang akan datang
**Related:** `0000-api-response-envelope.md`, `0001-id-strategy.md`, `0002-entity-lifecycle.md`

## Context

SelaRasa hari ini beroperasi dengan satu outlet fisik: `OUTLET-01`
(timezone `Asia/Makassar`). Modul inventory sudah menyimpan saldo dan ledger
per outlet sejak awal:

| Tabel | `outlet_id` |
|---|---|
| `outlets` | - (master) |
| `outlet_ingredients` | ✅ wajib, unique `(outlet_id, raw_material_id)` |
| `stock_movements` | ✅ wajib (backfill ke `OUTLET-01`, lalu `NOT NULL`) |
| `stock_movement_requests` | ✅ wajib |
| `inventory_settings` | ✅ wajib, unique |

Dua celah skema yang tercatat saat ADR ini dibuat (nama tabel aktual repo):

- `cashier_shifts` (sesi shift kasir) **belum** punya `outlet_id`. Ini **utang
  skema wajib** yang harus dilunasi sebelum modul Order POS: transaksi tidak
  boleh mengikat sesi shift dari outlet lain. Riwayat handover
  (`cashier_shift_handovers`) mewarisi outlet dari `cashier_shifts`; saat
  `user_outlets` aktif, kasir penerima handover wajib divalidasi berada di
  outlet yang sama.
- `shifts` (master jadwal kerja) masih global, belum per outlet. Keputusan:
  **`shifts` akan menjadi per-outlet** karena jam operasional tiap cabang
  berbeda. Migrasi `shifts.outlet_id` dikerjakan bersama
  `cashier_shifts.outlet_id` sebelum Order POS; sampai itu selesai `shifts`
  tetap template global.

Modul produk, harga, order, dan pembayaran belum dibangun. Karena harga menu,
status sold out, dan jam operasional bisa berbeda antar cabang, keputusan
outlet harus dikunci sebelum tabel produk dibuat agar tidak ada migrasi
destruktif nanti.

## Decision

Enam keputusan yang mengikat:

### 1. Status saat ini

Single-outlet secara perilaku (`OUTLET-01`, `Asia/Makassar`), tetapi
multi-outlet-ready secara skema dan isolasi data. Belum ada UI pemilih cabang
dan belum ada `user_outlets`.

### 2. Akses outlet di kode

Semua query baru, dan perbaikan bertahap query lama, wajib melewati **satu**
titik resolusi: `OutletContext` / `CurrentOutletResolver`. Dilarang:

- memanggil `Outlet::first()` langsung di Controller/Service,
- menulis hardcode `outlet_id = 1` di kode **maupun test** (test memakai
  resolver, kode `OUTLET-01`, atau factory).

Resolver hari ini mengembalikan outlet default aktif dari konfigurasi; nanti
cukup disambungkan ke `user_outlets` tanpa menyisir ulang seluruh query.

Checklist eksekusi: `OutletContext` / `CurrentOutletResolver` **wajib dibuat
pada awal slice Produk** (Master Kategori Menu, Produk & Varian), bahkan
selama hanya ada `OUTLET-01`, sehingga query modul baru lewat resolver tunggal
sejak hari pertama dan tidak ada pemakaian `Outlet::first()` baru.

### 3. Klasifikasi Global vs Per-Outlet

| Cakupan | Entitas | Alasan |
|---|---|---|
| **Global (HQ)** | `units`, `unit_conversions` global, `raw_materials` (SKU, `base_unit_id`, `yield_percent`), `product_categories`, `products`, `product_variants`, `variant_recipes`, `modifier_groups`, `modifier_options` | Konsistensi identitas brand, SKU, dan standar resep/gramasi |
| **Per-outlet** (`outlet_id` wajib) | `outlet_ingredients`, `stock_movements`, `stock_movement_requests`, `inventory_settings`, `outlet_product_variants` (harga + `is_available`), `cashier_shifts`, `shifts` (disarankan), `kitchen_stations`, dan seluruh transaksi nanti (`orders`, `payments`, `cash_movements`, `stock_opnames`) | Stok fisik, WAC, jam shift, sold out, harga cabang, dan arus kas terisolasi per lokasi |
| **Relasi masa depan** | `user_outlets`, `stock_transfers`, `outlet_variant_channel_prices` | Dicatat sebagai arah; migrasi dibuat saat fiturnya dimulai |

Resep standar (`variant_recipes`) bersifat global untuk saat ini, tanpa
override resep per cabang. Penamaan FK konsisten memakai `raw_material_id`
(tabel `raw_materials`), bukan "ingredients".

Catatan penamaan historis: tabel `outlet_ingredients` memakai FK
`raw_material_id` yang mengacu ke `raw_materials` (bukan `ingredient_id`).
Itu konvensi baku repo; jangan memperkenalkan `ingredient_id` baru di modul
berikutnya.

### 4. Anchor produk & harga

Seluruh harga, ketersediaan (sold out), dan resep menempel ke
**`product_variant_id`**, bukan `product_id`. Produk tanpa varian tetap punya
satu varian default.

- Harga aktif per outlet disimpan eksplisit: `outlet_product_variants.price`
  (`NOT NULL`).
- `product_variants.default_price` hanya nilai awal saat menyalin/mengaktifkan
  menu ke outlet baru, **bukan fallback** saat transaksi berjalan.
- Dilarang `COALESCE(outlet_price, default_price)` tanpa aturan tertulis.
- Nama tabel kanal (Dine-in, Takeaway, GoFood/GrabFood) direservasi sebagai
  `outlet_variant_channel_prices` agar tidak bentrok dengan tabel harga outlet.

### 5. Cross-outlet integrity invariant

- Setiap transaksi POS dan movement turunannya menyimpan `outlet_id` yang
  **immutable** setelah dibuat.
- `order.outlet_id` wajib sama dengan `cashier_shift.outlet_id`,
  `payment.outlet_id`, dan `stock_movement.outlet_id` turunan penjualannya.
- Service wajib menolak (`422`/`409`) referensi lintas outlet, misalnya order
  di outlet A memakai sesi shift outlet B.

### 6. Hierarki nonaktif menu

- Menonaktifkan `products` / `product_variants` (global) menutup menu di
  **semua** outlet.
- Menonaktifkan `outlet_product_variants` hanya menandai item itu
  tidak tersedia/sold out di outlet tersebut.

## Non-goals saat ini

UI pemilih cabang, manajemen `user_outlets`, transfer stok antar cabang, dan
pelaporan konsolidasi lintas outlet tetap di luar cakupan sampai minimal modul
transaksi single-outlet selesai.

## Consequences

- Setiap query baru wajib outlet-scoped melalui resolver; test isolasi bisa
  membuat outlet kedua untuk membuktikan tidak ada kebocoran lintas cabang.
- Harga tidak pernah di-fallback diam-diam: perubahan harga pusat tidak
  mengubah cabang yang belum di-assign, dan setiap perubahan harga outlet
  tercatat per baris.
- `cashier_shifts.outlet_id` (dan keputusan `shifts` per outlet) adalah utang
  skema yang harus dilunasi sebelum order POS dibuat.
- Nanti, admin bersifat lintas outlet; `manager`, `inventory`, dan `cashier`
  terikat outlet melalui `user_outlets`.

## Alternatives considered

- **Harga global + override COALESCE per outlet.** Rejected: perubahan harga
  pusat bisa tidak sengaja mengubah cabang yang belum di-override, dan seluruh
  query harga bergantung pada aturan fallback implisit.
- **Harga/ketersediaan di `product_id`.** Rejected: begitu varian ada
  (Regular/Large, Hot/Ice), kedua tabel outlet harus dirombak.
- **`Outlet::first()` sebagai jalan pintas** selama hanya ada satu outlet.
  Rejected: dengan dua outlet (bahkan hanya di test), query itu menjadi
  kebocoran data lintas cabang.
