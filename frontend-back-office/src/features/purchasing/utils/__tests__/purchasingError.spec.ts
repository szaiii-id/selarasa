import { describe, expect, it } from 'vitest';
import { parsePurchasingError } from '../purchasingError';
import { AP_BUCKET_LABELS, formatDateID } from '../purchasingDisplay';

describe('purchasingError', () => {
  it('maps known conflict codes to Indonesian messages and keeps validation errors', () => {
    const info = parsePurchasingError(
      {
        response: {
          status: 409,
          data: {
            code: 'invoice_exceeds_goods_receipt',
            message: 'Supplier invoice exceeds received goods quantity',
            errors: { items: ['Jumlah melebihi penerimaan'], items_count: ['Invalid'] },
          },
        },
      },
      'fallback',
    );

    expect(info.code).toBe('invoice_exceeds_goods_receipt');
    expect(info.message).toContain('melebihi barang yang sudah diterima');
    expect(info.errors.items).toEqual(['Jumlah melebihi penerimaan']);
    expect(info.errors.items_count).toEqual(['Invalid']);
  });

  it('uses server message for unknown codes and fallback for non-api errors', () => {
    expect(
      parsePurchasingError(
        { response: { status: 422, data: { code: 'custom', message: 'Pesan server' } } },
        'fallback',
      ).message,
    ).toBe('Pesan server');
    expect(parsePurchasingError(new Error('network'), 'fallback').message).toBe('network');
    expect(parsePurchasingError(null, 'fallback').message).toBe('fallback');
  });

  it('provides AP bucket labels and date formatting', () => {
    expect(AP_BUCKET_LABELS.overdue_61_plus).toContain('61+');
    expect(AP_BUCKET_LABELS.not_due).toBe('Belum Jatuh Tempo');
    expect(formatDateID(null)).toBe('—');
    expect(formatDateID('2026-12-20')).toContain('2026');
  });
});
