# BOM cost semantics: HPP is current cost, historical cost is frozen at sale

**Status:** Accepted (2026-12-20)
**Scope:** modul Resep/BOM (`variant_recipes`, `variant_recipe_revisions`, `RecipeResolverService`, `RecipeCostService`) dan modul transaksi POS yang akan datang
**Related:** `0003-multi-outlet-scope.md`

## Context

PRD-SR-BOM-001 meminta HPP (Harga Pokok Penjualan) per varian dihitung
otomatis dari komposisi resep dan harga bahan di outlet aktif. Harga bahan
sendiri bergerak setiap kali ada pembelian (WAC / *weighted average cost*
diperbarui oleh `stock_movements`), dan `yield_percent` maupun konversi satuan
bisa berubah kapan saja.

Ada dua pertanyaan berbeda yang mudah tertukar:

1. **"Berapa HPP menu ini sekarang?"** - pertanyaan operasional untuk
   penentuan harga, target food cost, dan margin.
2. **"Berapa HPP menu ini saat terjual bulan lalu?"** - pertanyaan akuntansi
   yang jawabannya tidak boleh berubah ketika harga bahan naik.

Modul `variant_recipe_revisions` menyimpan snapshot komposisi setiap
perubahan resep, sehingga muncul godaan untuk memakai snapshot itu sebagai
"resep historis" lalu menghitung ulang HPP lampau. Namun snapshot tersebut
sengaja tidak menyimpan rupiah, dan WAC historis per tanggal tidak tersedia
dari tabel revisi.

## Decision

Tiga keputusan yang mengikat:

### 1. HPP dan `gross_qty` yang ditampilkan API selalu memakai nilai terkini

Semua endpoint live (detail resep, preview, overview `GET /recipes`, dan
kalkulasi `RecipeCostService` / `RecipeResolverService`) menghitung ulang
dengan data **saat ini** untuk outlet aktif:

- `wac_unit_cost` terkini dari `outlet_ingredients` outlet tersebut,
- `yield_percent` dan `base_unit_id` terkini dari `raw_materials`,
- jalur konversi terkini dari `units` dan `unit_conversions`,
- `outlet_product_variants.price` terkini milik outlet tersebut (tanpa
  fallback ke `product_variants.default_price`, lihat ADR 0003).

Tidak ada kolom atau cache yang membekukan harga di `variant_recipes`.
Perubahan WAC, yield, atau konversi otomatis mengubah HPP live varian yang
memakainya - ini perilaku yang diinginkan, bukan bug.

### 2. `variant_recipe_revisions` hanya menyimpan snapshot fisik tanpa rupiah

Snapshot revisi menyimpan komposisi (`raw_material_id`, `unit_id`, `net_qty`,
`yield_percent` saat itu, `net_qty_base`, `gross_qty_base`) dan **tidak pernah**
menyimpan `wac_unit_cost`, `line_hpp`, `total_hpp`, harga, margin, atau status
biaya.

Konsekuensinya:

- Revisi tetap global dan dapat dibaca lintas outlet, termasuk oleh role
  `inventory` yang tidak boleh melihat data biaya.
- Revisi dipakai untuk audit komposisi ("resep berubah apa dan oleh siapa"),
  bukan untuk menghitung ulang HPP historis. Karena WAC historis tidak ikut
  disimpan, HPP lampau memang tidak bisa direkonstruksi dari revisi saja.
- Field `yield_percent` di snapshot bersifat informatif untuk audit komposisi
  (menjelaskan `gross_qty_base` yang tercatat), bukan basis perhitungan live.

### 3. HPP historis transaksi dibekukan nanti di `order_items.hpp_snapshot`

Saat modul Order/POS dibangun, invarian berikut wajib berlaku: setiap baris
order menyimpan `hpp_snapshot` (dan `unit_cost_snapshot` per bahan bila
dibutuhkan untuk laporan) yang dibekukan pada saat transaksi, bersama
`outlet_id` yang immutable (ADR 0003). Laporan penjualan, margin aktual, dan
COGS hanya boleh membaca snapshot itu, bukan menghitung ulang HPP live.

Sampai modul Order ada, repo ini **tidak** menyediakan HPP historis; overview
dan preview adalah laporan *saat ini*.

## Non-goals saat ini

- Tabel harga/WAC historis per tanggal atau basis data temporal.
- Rekonstruksi HPP lampau dari `variant_recipe_revisions`.
- HPP per kanal penjualan atau per outlet selain outlet aktif.

## Consequences

- Perubahan WAC atau yield mengubah HPP live semua menu terdampak secara
  langsung; tidak ada versi HPP yang di-cache antar request (aman untuk
  Octane).
- `inventory` dapat melihat komposisi dan revisi tanpa pernah menerima field
  biaya/margin/harga; filter finansial ditolak 403.
- Revisi bersifat append-only (dijaga trigger PostgreSQL) dan tidak boleh
  di-`DELETE`; test tidak boleh membersihkannya secara manual.
- Modul Order nanti wajib menambah `hpp_snapshot` di `order_items` dan tidak
  boleh mengandalkan `RecipeCostService` saat membaca laporan masa lalu.
- Bila kelak ada kebutuhan "HPP rata-rata periode", fitur itu harus dibangun
  sebagai laporan turunan dari snapshot transaksi, bukan dengan menambah
  rupiah ke revisi resep.

## Alternatives considered

- **Menyimpan `wac_unit_cost`/`total_hpp` di `variant_recipe_revisions`.**
  Rejected: revisi menjadi terikat outlet dan membocorkan data biaya ke role
  `inventory`; angka juga basi begitu WAC berubah tanpa perubahan resep.
- **Membekukan HPP di `variant_recipes` saat resep disimpan.** Rejected:
  HPP menu harus mengikuti harga bahan terkini; membekukannya membuat
  keputusan harga memakai biaya lama.
- **Menyediakan tabel harga historis sejak sekarang.** Rejected: belum ada
  konsumen yang membutuhkannya; kebutuhan akuntansi sesungguhnya muncul di
  baris order penjualan, tempat `hpp_snapshot` sudah cukup.
