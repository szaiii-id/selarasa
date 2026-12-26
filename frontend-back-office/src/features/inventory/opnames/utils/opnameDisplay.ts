import type { StockOpname, StockOpnameItem, StockOpnameItemPayload } from '../types/stockOpname';
import type { UserRole } from '@shared/types/auth';

export interface EditableOpnameItem {
  id: number;
  counted_qty: string;
  input_unit_id: number | '';
  input_qty: string;
  reason_code: string;
  notes: string;
}

/**
 * A converted input (input_unit_id + input_qty) wins over counted_qty; if
 * both are cleared the count is cleared (null). Variance is never sent —
 * the server computes it.
 */
export function buildOpnameItemPayloads(rows: EditableOpnameItem[]): StockOpnameItemPayload[] {
  return rows.map((row) => {
    const hasInput = row.input_qty.trim() !== '' && row.input_unit_id !== '';

    return {
      id: row.id,
      ...(hasInput
        ? {
            input_unit_id: Number(row.input_unit_id),
            input_qty: row.input_qty.trim(),
            counted_qty: null,
          }
        : {
            counted_qty: row.counted_qty.trim() === '' ? null : row.counted_qty.trim(),
            input_unit_id: null,
            input_qty: null,
          }),
      reason_code: row.reason_code === '' ? null : row.reason_code,
      notes: row.notes.trim() === '' ? null : row.notes.trim(),
    };
  });
}

export type OpnameQuickFilter = 'all' | 'uncounted' | 'counted' | 'recount' | 'variance';

/**
 * Blind count: while an inventory user is counting an in-progress blind
 * session, system quantity/variance figures must never be rendered.
 */
export function isBlindHidden(opname: StockOpname, role: UserRole | null | undefined): boolean {
  return Boolean(
    role === 'inventory' && opname.is_blind_count && opname.status === 'in_progress',
  );
}

export function filterOpnameItems(
  items: StockOpnameItem[],
  filter: OpnameQuickFilter,
  blindHidden: boolean,
): StockOpnameItem[] {
  if (filter === 'all') return items;
  if (filter === 'uncounted') return items.filter((item) => item.counted_qty === null);
  if (filter === 'counted') return items.filter((item) => item.counted_qty !== null);
  if (filter === 'recount') return items.filter((item) => item.is_recount_flagged);
  if (blindHidden) return items;

  return items.filter((item) => item.variance_qty !== null && item.variance_qty !== '' && Number(item.variance_qty) !== 0);
}

export function materialLabel(item: StockOpnameItem): string {
  const material = item.raw_material;
  const unitCode = item.base_unit?.code ?? material?.base_unit?.code ?? '';
  const base = material ? `${material.sku} — ${material.name}` : `Material #${item.raw_material_id}`;
  return unitCode ? `${base} (${unitCode})` : base;
}
