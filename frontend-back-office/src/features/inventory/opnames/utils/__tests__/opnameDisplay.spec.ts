import { describe, expect, it } from 'vitest';
import {
  buildOpnameItemPayloads,
  filterOpnameItems,
  isBlindHidden,
  materialLabel,
} from '../opnameDisplay';
import type { StockOpname, StockOpnameItem } from '../../types/stockOpname';

const item = (overrides: Partial<StockOpnameItem> = {}): StockOpnameItem => ({
  id: 1,
  stock_opname_id: 9,
  raw_material_id: 10,
  base_unit_id: 2,
  base_unit: { id: 2, code: 'G', name: 'Gram' },
  counted_qty: null,
  input_unit_id: null,
  input_qty: null,
  reason_code: null,
  notes: null,
  stock_movement_id: null,
  counted_by: null,
  counted_at: null,
  is_recount_flagged: false,
  has_concurrent_movements: false,
  raw_material: {
    id: 10,
    sku: 'RM-010',
    name: 'Gula',
    base_unit_id: 2,
    is_active: true,
    is_deleted: false,
    deleted_at: null,
    base_unit: { id: 2, code: 'G', name: 'Gram' },
  },
  system_qty_snapshot: '10.0000',
  variance_qty: '1.0000',
  ...overrides,
});

const opname = (overrides: Partial<StockOpname> = {}): StockOpname =>
  ({
    id: 9,
    outlet_id: 1,
    opname_number: 'OPN-1',
    scope_type: 'full',
    scope_meta: null,
    status: 'in_progress',
    is_blind_count: true,
    cutoff_at: null,
    snapshot_refresh_count: 0,
    notes: null,
    rejection_reason: null,
    cancel_reason: null,
    created_by: 'u1',
    submitted_by: null,
    approved_by: null,
    cancelled_by: null,
    submitted_at: null,
    posted_at: null,
    cancelled_at: null,
    version: 1,
    created_at: null,
    updated_at: null,
    items_count: 1,
    counted_items_count: 0,
    recount_items_count: 0,
    items: [],
    events: [],
    ...overrides,
  });

describe('opnameDisplay', () => {
  it('hides system/variance only for inventory during blind in-progress', () => {
    expect(isBlindHidden(opname(), 'inventory')).toBe(true);
    expect(isBlindHidden(opname({ is_blind_count: false }), 'inventory')).toBe(false);
    expect(isBlindHidden(opname({ status: 'submitted' }), 'inventory')).toBe(false);
    expect(isBlindHidden(opname(), 'manager')).toBe(false);
  });

  it('filters quick views and never exposes variance filter to blind inventory', () => {
    const items = [
      item({ id: 1, counted_qty: null, variance_qty: '0.0000' }),
      item({ id: 2, counted_qty: '10.0000', variance_qty: '0.0000' }),
      item({ id: 3, counted_qty: '9.0000', variance_qty: '-1.0000', is_recount_flagged: true }),
    ];

    expect(filterOpnameItems(items, 'uncounted', false).map((row) => row.id)).toEqual([1]);
    expect(filterOpnameItems(items, 'counted', false).map((row) => row.id)).toEqual([2, 3]);
    expect(filterOpnameItems(items, 'recount', false).map((row) => row.id)).toEqual([3]);
    expect(filterOpnameItems(items, 'variance', false).map((row) => row.id)).toEqual([3]);
    expect(filterOpnameItems(items, 'variance', true).map((row) => row.id)).toEqual([1, 2, 3]);
  });

  it('builds conversion payloads with input priority and never sends variance', () => {
    const payload = buildOpnameItemPayloads([
      {
        id: 1,
        counted_qty: '1.5',
        input_unit_id: 3,
        input_qty: '1500',
        reason_code: 'shrinkage',
        notes: '  susut  ',
      },
      {
        id: 2,
        counted_qty: '8.0000',
        input_unit_id: '',
        input_qty: '',
        reason_code: '',
        notes: '   ',
      },
    ]);

    expect(payload).toEqual([
      {
        id: 1,
        counted_qty: null,
        input_unit_id: 3,
        input_qty: '1500',
        reason_code: 'shrinkage',
        notes: 'susut',
      },
      {
        id: 2,
        counted_qty: '8.0000',
        input_unit_id: null,
        input_qty: null,
        reason_code: null,
        notes: null,
      },
    ]);
    expect(payload[0]).not.toHaveProperty('variance_qty');
  });

  it('renders material labels with unit and deleted/inactive markers', () => {
    expect(materialLabel(item())).toBe('RM-010 — Gula (G)');
    expect(
      materialLabel(
        item({
          raw_material: {
            id: 10,
            sku: 'RM-OLD',
            name: 'Lama',
            base_unit_id: null,
            is_active: false,
            is_deleted: true,
            deleted_at: '2026-12-24T00:00:00Z',
            base_unit: null,
          },
          base_unit: null,
        }),
      ),
    ).toBe('RM-OLD — Lama');
  });
});
