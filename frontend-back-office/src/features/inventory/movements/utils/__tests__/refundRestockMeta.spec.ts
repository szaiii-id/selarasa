import { describe, expect, it } from 'vitest';
import { getMovementTypeMeta, MOVEMENT_TYPE_FILTER_GROUPS } from '../movementTypeMeta';
import { COST_SOURCE_META } from '../costSourceMeta';

describe('REFUND_RESTOCK movement metadata', () => {
  it('shows an inbound refund restock label with dedicated cost source', () => {
    const meta = getMovementTypeMeta('REFUND_RESTOCK');
    expect(meta.title).toBe('Restock Refund');
    expect(meta.category).toBe('in');
    expect(COST_SOURCE_META.refund_restock.label).toBe('Refund Restock');
    expect(MOVEMENT_TYPE_FILTER_GROUPS.some((group) => group.types.includes('REFUND_RESTOCK'))).toBe(true);
  });
});
