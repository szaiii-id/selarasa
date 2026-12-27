import type { MovementCategory, MovementType } from '@/features/inventory/types/inventory';

/**
 * ==========================================
 * METADATA TIPE MOVEMENT
 * ==========================================
 * Satu sumber label/warna untuk tabel, detail, dan form. Tipe lama
 * (IN/OUT/ADJUSTMENT) tetap memakai label lamanya agar kontrak tampilan
 * yang sudah ada tidak berubah.
 */

export interface MovementTypeMeta {
  type: MovementType;
  /** Label pendek untuk badge. */
  label: string;
  /** Judul di modal detail / jenis pada form. */
  title: string;
  description: string;
  category: MovementCategory;
  bg: string;
  text: string;
  border: string;
  arrow: string;
}

const ARROW_IN = 'M19 14l-7 7m0 0l-7-7m7 7V3';
const ARROW_OUT = 'M5 10l7-7m0 0l7 7m-7-7v18';
const ARROW_SWAP = 'M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4';

export const MOVEMENT_TYPE_META: Record<MovementType, MovementTypeMeta> = {
  IN: {
    type: 'IN',
    label: 'IN',
    title: 'Stock In',
    description: 'Material received into warehouse',
    category: 'in',
    bg: 'bg-success/10',
    text: 'text-success',
    border: 'border-success/20',
    arrow: ARROW_IN,
  },
  PURCHASE_IN: {
    type: 'PURCHASE_IN',
    label: 'BELI',
    title: 'Pembelian',
    description: 'Pembelian dari supplier dengan harga nota',
    category: 'in',
    bg: 'bg-success/10',
    text: 'text-success',
    border: 'border-success/20',
    arrow: ARROW_IN,
  },
  BONUS_IN: {
    type: 'BONUS_IN',
    label: 'BONUS',
    title: 'Bonus Masuk',
    description: 'Barang bonus dari supplier tanpa biaya',
    category: 'in',
    bg: 'bg-success/10',
    text: 'text-success',
    border: 'border-success/20',
    arrow: ARROW_IN,
  },
  OUT: {
    type: 'OUT',
    label: 'OUT',
    title: 'Stock Out',
    description: 'Material issued from warehouse',
    category: 'out',
    bg: 'bg-error/10',
    text: 'text-error',
    border: 'border-error/20',
    arrow: ARROW_OUT,
  },
  MANUAL_OUT: {
    type: 'MANUAL_OUT',
    label: 'KELUAR',
    title: 'Keluar Manual',
    description: 'Pengeluaran stok manual; biaya mengikuti WAC',
    category: 'out',
    bg: 'bg-error/10',
    text: 'text-error',
    border: 'border-error/20',
    arrow: ARROW_OUT,
  },
  WASTE_OUT: {
    type: 'WASTE_OUT',
    label: 'RUSAK',
    title: 'Barang Rusak',
    description: 'Stok rusak, kedaluwarsa, atau terbuang',
    category: 'out',
    bg: 'bg-error/10',
    text: 'text-error',
    border: 'border-error/20',
    arrow: ARROW_OUT,
  },
  ADJUSTMENT: {
    type: 'ADJUSTMENT',
    label: 'ADJ',
    title: 'Adjustment',
    description: 'Manual correction after stock opname',
    category: 'adjust',
    bg: 'bg-warning/10',
    text: 'text-warning',
    border: 'border-warning/20',
    arrow: ARROW_SWAP,
  },
  MANUAL_ADJUST: {
    type: 'MANUAL_ADJUST',
    label: 'ADJ-M',
    title: 'Penyesuaian Manual',
    description: 'Koreksi stok manual; delta boleh negatif',
    category: 'adjust',
    bg: 'bg-warning/10',
    text: 'text-warning',
    border: 'border-warning/20',
    arrow: ARROW_SWAP,
  },
  REVERSAL: {
    type: 'REVERSAL',
    label: 'REV',
    title: 'Reversal',
    description: 'Pembalikan movement sebelumnya; baris asli tidak diubah',
    category: 'adjust',
    bg: 'bg-info/10',
    text: 'text-info',
    border: 'border-info/20',
    arrow: ARROW_SWAP,
  },
  SALE_OUT: {
    type: 'SALE_OUT',
    label: 'JUAL',
    title: 'Penjualan',
    description: 'Pemotongan stok dari order POS; dibalik saat void',
    category: 'out',
    bg: 'bg-error/10',
    text: 'text-error',
    border: 'border-error/20',
    arrow: ARROW_OUT,
  },
  SALE_REVERSAL: {
    type: 'SALE_REVERSAL',
    label: 'JUAL-REV',
    title: 'Pembatalan Penjualan',
    description: 'Pengembalian stok dari void order',
    category: 'in',
    bg: 'bg-success/10',
    text: 'text-success',
    border: 'border-success/20',
    arrow: ARROW_IN,
  },
  REFUND_RESTOCK: {
    type: 'REFUND_RESTOCK',
    label: 'REFUND+',
    title: 'Restock Refund',
    description: 'Pengembalian stok dari refund dengan biaya historis SALE_OUT',
    category: 'in',
    bg: 'bg-success/10',
    text: 'text-success',
    border: 'border-success/20',
    arrow: ARROW_IN,
  },
  TRANSFER_OUT: {
    type: 'TRANSFER_OUT',
    label: 'TRF-KELUAR',
    title: 'Transfer Keluar',
    description: 'Stok keluar dari outlet sumber menuju outlet tujuan (in-transit)',
    category: 'out',
    bg: 'bg-warning/10',
    text: 'text-warning',
    border: 'border-warning/20',
    arrow: ARROW_OUT,
  },
  TRANSFER_IN: {
    type: 'TRANSFER_IN',
    label: 'TRF-MASUK',
    title: 'Transfer Masuk',
    description: 'Stok diterima di outlet tujuan dari transfer antar outlet',
    category: 'in',
    bg: 'bg-success/10',
    text: 'text-success',
    border: 'border-success/20',
    arrow: ARROW_IN,
  },
  TRANSFER_RETURN: {
    type: 'TRANSFER_RETURN',
    label: 'TRF-KEMBALI',
    title: 'Transfer Dikembalikan',
    description: 'Stok dikembalikan ke outlet sumber (selisih atau pembatalan transfer)',
    category: 'in',
    bg: 'bg-info/10',
    text: 'text-info',
    border: 'border-info/20',
    arrow: ARROW_IN,
  },
};

/**
 * Defensive entry for a movement type the UI does not know yet (for example
 * a future backend type): the audit table must still render instead of
 * crashing on an undefined meta lookup.
 */
const FALLBACK_META: MovementTypeMeta = {
  type: 'MANUAL_ADJUST',
  label: 'MUT',
  title: 'Mutasi Stok',
  description: 'Tipe mutasi tidak dikenal',
  category: 'adjust',
  bg: 'bg-black/5',
  text: 'text-text-secondary',
  border: 'border-custom-border',
  arrow: ARROW_SWAP,
};

/**
 * Grup opsi filter tipe movement. Berbeda dari `MOVEMENT_CATEGORY_OPTIONS`
 * (yang hanya berisi tipe yang bisa dicatat): filter juga menampilkan
 * REVERSAL karena baris koreksi perlu bisa dicari di audit trail.
 */
export const MOVEMENT_TYPE_FILTER_GROUPS: ReadonlyArray<{
  label: string;
  types: MovementType[];
}> = [
  { label: 'Masuk', types: ['IN', 'PURCHASE_IN', 'BONUS_IN', 'REFUND_RESTOCK'] },
  { label: 'Keluar', types: ['OUT', 'MANUAL_OUT', 'WASTE_OUT', 'SALE_OUT'] },
  { label: 'Penyesuaian', types: ['ADJUSTMENT', 'MANUAL_ADJUST'] },
  { label: 'Koreksi', types: ['REVERSAL', 'SALE_REVERSAL'] },
  { label: 'Transfer', types: ['TRANSFER_OUT', 'TRANSFER_IN', 'TRANSFER_RETURN'] },
];

export interface MovementCategoryOption {
  key: MovementCategory;
  label: string;
  types: MovementType[];
  bg: string;
  text: string;
  arrow: string;
}

export const MOVEMENT_CATEGORY_OPTIONS: MovementCategoryOption[] = [
  {
    key: 'in',
    label: 'Masuk',
    types: ['PURCHASE_IN', 'BONUS_IN', 'IN'],
    bg: 'bg-success',
    text: 'text-success',
    arrow: ARROW_IN,
  },
  {
    key: 'out',
    label: 'Keluar',
    types: ['OUT', 'MANUAL_OUT', 'WASTE_OUT'],
    bg: 'bg-error',
    text: 'text-error',
    arrow: ARROW_OUT,
  },
  {
    key: 'adjust',
    label: 'Penyesuaian',
    types: ['ADJUSTMENT', 'MANUAL_ADJUST'],
    bg: 'bg-warning',
    text: 'text-warning',
    arrow: ARROW_SWAP,
  },
];

export const getMovementTypeMeta = (type: MovementType): MovementTypeMeta =>
  MOVEMENT_TYPE_META[type] ?? FALLBACK_META;

export const movementCategory = (type: MovementType): MovementCategory =>
  getMovementTypeMeta(type).category;

export const isInboundType = (type: MovementType): boolean =>
  movementCategory(type) === 'in';

export const isOutboundType = (type: MovementType): boolean =>
  movementCategory(type) === 'out';

export const isAdjustmentType = (type: MovementType): boolean =>
  movementCategory(type) === 'adjust';

/** Kategori pemilik sebuah tipe, dipakai untuk tombol segmen. */
export const categoryOfType = (type: MovementType): MovementCategoryOption =>
  MOVEMENT_CATEGORY_OPTIONS.find((category) => category.types.includes(type)) ??
  MOVEMENT_CATEGORY_OPTIONS[0]!;
