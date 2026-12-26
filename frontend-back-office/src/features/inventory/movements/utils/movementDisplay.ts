import type { StockMovement } from '@/features/inventory/types/inventory';
import {
  formatApiNumber,
  parseApiDecimal,
} from '@/features/inventory/shared/utils/inventoryNumber';

/**
 * ==========================================
 * TAMPILAN QTY MOVEMENT
 * ==========================================
 * Baris baru menyimpan qty input (satuan pilih) dan qty delta (satuan dasar).
 * Baris lama hanya punya `quantity`, jadi format lamanya dipertahankan.
 */

export type QuantityTone = 'positive' | 'negative' | 'neutral';

export interface MovementQuantityDisplay {
  /** Angka utama, mis. "2 KARTON" atau "+50.00". */
  primary: string;
  /** Hasil konversi, mis. "(+24.000 ML)". */
  secondary: string | null;
  /** Satuan untuk kasus sederhana (primary belum memuat satuan). */
  unit: string;
  tone: QuantityTone;
}

export const unitCodeOf = (
  unitLabels: Record<number, string> | undefined,
  unitId: number | null | undefined,
): string => {
  if (unitId === null || unitId === undefined) return '';
  return unitLabels?.[unitId] ?? '';
};

/** Kode satuan dasar bahan, dengan fallback ke kolom legacy `unit`. */
export const baseUnitCodeOf = (
  movement: StockMovement,
  unitLabels?: Record<number, string>,
): string =>
  unitCodeOf(unitLabels, movement.raw_material?.base_unit_id) ||
  movement.raw_material?.base_unit?.code ||
  movement.raw_material?.unit ||
  '';

/** Angka decimal string dengan tanda + untuk nilai positif. */
export const signedApiNumber = (
  value: string | number | null | undefined,
): string => {
  const parsed = parseApiDecimal(value);
  if (parsed === null) return '—';
  const formatted = formatApiNumber(value);
  return parsed > 0 ? `+${formatted}` : formatted;
};

const legacySignedQuantity = (movement: StockMovement): string => {
  const qty = Number(movement.quantity);
  if (movement.movement_type === 'IN') return `+${qty.toFixed(2)}`;
  if (movement.movement_type === 'OUT') {
    return qty < 0 ? qty.toFixed(2) : `-${qty.toFixed(2)}`;
  }
  return qty >= 0 ? `+${qty.toFixed(2)}` : qty.toFixed(2);
};

const toneOf = (movement: StockMovement): QuantityTone => {
  const delta = parseApiDecimal(movement.qty_delta ?? null);

  // Baris costed sudah punya delta bertanda.
  if (delta !== null) {
    if (delta > 0) return 'positive';
    if (delta < 0) return 'negative';
    return 'neutral';
  }

  // Kontrak lama: arah ditentukan tipe movement.
  if (movement.movement_type === 'IN') return 'positive';
  if (movement.movement_type === 'OUT') return 'negative';

  const qty = Number(movement.quantity);
  if (qty > 0) return 'positive';
  if (qty < 0) return 'negative';
  return 'neutral';
};

export const quantityDisplay = (
  movement: StockMovement,
  unitLabels?: Record<number, string>,
): MovementQuantityDisplay => {
  const inputQty = parseApiDecimal(movement.input_qty ?? null);
  const inputUnit = unitCodeOf(unitLabels, movement.input_unit_id);
  const baseUnit = baseUnitCodeOf(movement, unitLabels);
  const delta = parseApiDecimal(movement.qty_delta ?? null);
  const tone = toneOf(movement);

  // Baris berkonversi: tampilkan qty input + hasil dalam satuan dasar.
  if (inputQty !== null && inputUnit && baseUnit && inputUnit !== baseUnit) {
    return {
      primary: `${formatApiNumber(movement.input_qty)} ${inputUnit}`,
      secondary:
        delta !== null
          ? `(${signedApiNumber(movement.qty_delta)} ${baseUnit})`
          : null,
      unit: '',
      tone,
    };
  }

  // Qty sudah dalam satuan dasar: cukup tampilkan delta bertanda.
  if (delta !== null && baseUnit && inputUnit === baseUnit) {
    return {
      primary: `${signedApiNumber(movement.qty_delta)} ${baseUnit}`,
      secondary: null,
      unit: '',
      tone,
    };
  }

  // Fallback kontrak lama (baris legacy tanpa input_qty / unit dasar).
  return {
    primary: legacySignedQuantity(movement),
    secondary: null,
    unit: baseUnit,
    tone,
  };
};

export const toneClass = (tone: QuantityTone): string => {
  if (tone === 'positive') return 'text-success';
  if (tone === 'negative') return 'text-error';
  return 'text-text-secondary';
};

/**
 * Goods receipt linked to a purchase ledger row. Purchasing IN rows are
 * corrected through the goods receipt workflow, never via generic reversal.
 */
export const goodsReceiptIdOf = (movement: StockMovement): number | null => {
  if (movement.movement_type !== 'PURCHASE_IN') return null;
  const reference = movement.reference_id;
  if (!reference || !reference.startsWith('goods_receipt:')) return null;

  const id = Number(reference.slice('goods_receipt:'.length));
  return Number.isInteger(id) && id > 0 ? id : null;
};

