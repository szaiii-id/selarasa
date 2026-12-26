import { describe, expect, it } from 'vitest';
import { toOrderError } from '../orderError';

const apiError = (status: number, data: unknown) => ({ response: { status, data } });

describe('toOrderError', () => {
  it('keeps a known domain code and its catalog changes', () => {
    const error = toOrderError(
      apiError(409, {
        code: 'catalog_changed',
        message: 'Harga berubah.',
        changes: [{ variant_id: 10, type: 'price_changed' }],
      }),
    );

    expect(error.code).toBe('catalog_changed');
    expect(error.status).toBe(409);
    expect(error.changes).toEqual([{ variant_id: 10, type: 'price_changed' }]);
  });

  it('splits a shortage list from validation errors', () => {
    const shortage = toOrderError(
      apiError(409, {
        code: 'insufficient_stock',
        message: 'Stok kurang.',
        errors: [{ raw_material_name: 'Susu Oat', sku: 'RM-0012' }],
      }),
    );

    expect(shortage.stockShortages).toEqual([{ raw_material_name: 'Susu Oat', sku: 'RM-0012' }]);
    expect(shortage.validationErrors).toBeUndefined();

    const validation = toOrderError(
      apiError(422, { message: 'Data tidak valid.', errors: { reason: ['Too short.'] } }),
    );

    expect(validation.code).toBe('validation');
    expect(validation.validationErrors).toEqual({ reason: ['Too short.'] });
    expect(validation.stockShortages).toBeUndefined();
  });

  it('falls back to unknown for a non-response error', () => {
    const error = toOrderError(new Error('Network down'));

    expect(error.code).toBe('unknown');
    expect(error.status).toBeNull();
    expect(error.message).toBe('Network down');
  });

  it('recognises split bill and supervisor conflict codes', () => {
    const cases = [
      [409, 'item_not_fired'],
      [409, 'split_leaves_no_fired_item'],
      [409, 'cannot_move_split_bill'],
      [409, 'cannot_modify_equal_split_share'],
      [409, 'equal_split_partially_settled'],
      [403, 'supervisor_approval_required'],
      [403, 'invalid_supervisor_credentials'],
    ] as const;

    for (const [status, code] of cases) {
      expect(toOrderError(apiError(status, { code, message: code })).code).toBe(code);
    }
  });
});
