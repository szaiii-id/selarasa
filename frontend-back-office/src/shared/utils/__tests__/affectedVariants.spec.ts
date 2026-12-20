import { describe, it, expect } from 'vitest';
import { extractAffectedVariants } from '../affectedVariants';

const conflict = (affectedVariants: unknown) => ({
  response: {
    status: 409,
    data: {
      message: 'Bahan baku masih digunakan oleh resep menu aktif.',
      errors: { affected_variants: affectedVariants },
    },
  },
});

describe('extractAffectedVariants', () => {
  it('reads the affected variants of a 409 payload', () => {
    const variants = extractAffectedVariants(
      conflict([
        {
          product_id: 1,
          product_name: 'Nasi Goreng',
          variant_id: 10,
          variant_sku: 'NASI-01-REG',
          variant_name: 'Regular',
        },
      ]),
    );

    expect(variants).toEqual([
      {
        product_id: 1,
        product_name: 'Nasi Goreng',
        variant_id: 10,
        variant_sku: 'NASI-01-REG',
        variant_name: 'Regular',
      },
    ]);
  });

  it('returns an empty list for errors without the payload', () => {
    expect(extractAffectedVariants(new Error('network'))).toEqual([]);
    expect(
      extractAffectedVariants({ response: { status: 409, data: { message: 'Konflik.' } } }),
    ).toEqual([]);
    expect(extractAffectedVariants(conflict(undefined))).toEqual([]);
    expect(extractAffectedVariants(conflict('not-an-array'))).toEqual([]);
  });

  it('skips malformed rows and keeps the valid ones', () => {
    const variants = extractAffectedVariants(
      conflict([
        null,
        { product_id: 'x', variant_id: 1 },
        { product_id: 2, variant_id: 20 },
      ]),
    );

    expect(variants).toHaveLength(1);
    expect(variants[0]).toMatchObject({
      product_id: 2,
      variant_id: 20,
      product_name: 'Produk #2',
      variant_name: 'Varian #20',
      variant_sku: '–',
    });
  });

  it('keeps a partial payload readable with fallback labels', () => {
    const [variant] = extractAffectedVariants(
      conflict([{ product_id: 3, variant_id: 30, variant_name: 'Large' }]),
    );

    expect(variant).toMatchObject({
      product_name: 'Produk #3',
      variant_name: 'Large',
      variant_sku: '–',
    });
  });
});
