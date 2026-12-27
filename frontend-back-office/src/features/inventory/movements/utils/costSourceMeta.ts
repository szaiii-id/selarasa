import type { CostSource } from '@/features/inventory/types/inventory';

/**
 * ==========================================
 * METADATA SUMBER BIAYA (cost_source)
 * ==========================================
 * Nilai mentah berasal dari backend; label di sini hanya untuk tampilan.
 */

export interface CostSourceMeta {
  value: CostSource;
  label: string;
  description: string;
  badgeClass: string;
}

export const COST_SOURCE_META: Record<CostSource, CostSourceMeta> = {
  purchase: {
    value: 'purchase',
    label: 'Pembelian',
    description: 'Biaya dari nota pembelian supplier',
    badgeClass: 'bg-success/10 text-success',
  },
  bonus: {
    value: 'bonus',
    label: 'Bonus',
    description: 'Barang bonus tanpa biaya',
    badgeClass: 'bg-info/10 text-info',
  },
  manual: {
    value: 'manual',
    label: 'Manual',
    description: 'Biaya diisi manual saat movement',
    badgeClass: 'bg-primary/10 text-primary',
  },
  wac: {
    value: 'wac',
    label: 'WAC',
    description: 'Mengikuti biaya rata-rata (WAC) saat movement',
    badgeClass: 'bg-warning/10 text-warning',
  },
  reversal: {
    value: 'reversal',
    label: 'Reversal',
    description: 'Baris koreksi dari endpoint reversal',
    badgeClass: 'bg-info/10 text-info',
  },
  refund_restock: {
    value: 'refund_restock',
    label: 'Refund Restock',
    description: 'Biaya historis dari SALE_OUT asli saat refund',
    badgeClass: 'bg-success/10 text-success',
  },
  legacy_unvalued: {
    value: 'legacy_unvalued',
    label: 'Legacy',
    description: 'Movement lama tanpa basis biaya',
    badgeClass: 'bg-text-disabled/10 text-text-secondary',
  },
};

export const COST_SOURCE_OPTIONS: ReadonlyArray<CostSourceMeta> = Object.values(
  COST_SOURCE_META,
);

/** Label aman untuk nilai tak dikenal dari API. */
export const costSourceLabel = (value: string | null | undefined): string => {
  if (!value) return '—';
  return COST_SOURCE_META[value as CostSource]?.label ?? value;
};

export const costSourceBadgeClass = (value: string | null | undefined): string => {
  if (!value) return 'bg-text-disabled/10 text-text-secondary';
  return (
    COST_SOURCE_META[value as CostSource]?.badgeClass ??
    'bg-text-disabled/10 text-text-secondary'
  );
};
