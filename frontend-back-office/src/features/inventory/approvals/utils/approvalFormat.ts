import type { StockMovementRequest } from '../types/approval';

/**
 * Format tanggal ISO dari API menjadi tanggal-waktu Indonesia yang ringkas.
 * Mengembalikan "—" untuk nilai kosong atau tidak valid.
 */
export function formatDateTimeID(iso: string | null | undefined): string {
  if (!iso) return '—';

  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '—';

  return date.toLocaleString('id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

/** Nama bahan dari relasi bila ada, selain itu fallback id. */
export function materialNameOf(request: StockMovementRequest): string {
  return request.raw_material?.name ?? `Bahan #${request.raw_material_id}`;
}

/** Kode satuan dari peta id → kode; fallback yang jujur saat peta kosong. */
export function unitCodeOf(
  unitLabels: Record<number, string>,
  unitId: number | null | undefined,
): string {
  if (!unitId) return '';
  return unitLabels[unitId] ?? `Satuan #${unitId}`;
}
