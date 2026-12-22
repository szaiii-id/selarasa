import { beforeEach, describe, expect, it } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useCartStore } from '../cartStore';
import type { PosCatalogProduct, PosCatalogVariant } from '@shared/types/posCatalog';

const product: PosCatalogProduct = {
  id: 1,
  name: 'Latte',
  category: null,
  image_url: null,
  variants: [],
};

const variant = (overrides: Partial<PosCatalogVariant> = {}): PosCatalogVariant => ({
  id: 10,
  name: 'Large',
  sku: 'LAT-L',
  price: '35000.00',
  status: 'available',
  is_orderable: true,
  blocking_reason: null,
  blocking_group_ids: [],
  modifier_groups: [],
  ...overrides,
});

beforeEach(() => {
  setActivePinia(createPinia());
});

describe('useCartStore', () => {
  it('adds a line and merges the same variant and options', () => {
    const store = useCartStore();
    const oat = { id: 5, name: 'Oat', price_delta: '4000.00', status: 'available' as const };

    store.add(product, variant(), [oat]);
    store.add(product, variant(), [oat]);

    expect(store.lines).toHaveLength(1);
    expect(store.lines[0]!.qty).toBe(2);
    expect(store.lines[0]!.unitPrice).toBe('39000.00');
  });

  it('refuses a variant that is not orderable or sold out', () => {
    const store = useCartStore();

    expect(store.add(product, variant({ is_orderable: false }))).toBe(false);
    expect(store.add(product, variant({ status: 'outlet_sold_out' }))).toBe(false);
    expect(store.lines).toHaveLength(0);
  });

  it('sums the subtotal exactly as minor units', () => {
    const store = useCartStore();

    store.add(product, variant({ price: '0.10' }));
    store.add(product, variant({ id: 11, price: '0.20' }));

    expect(store.subtotal).toBe('0.30');
    expect(store.itemCount).toBe(2);
  });

  it('increments, decrements and drops an emptied line', () => {
    const store = useCartStore();
    store.add(product, variant());
    const key = store.lines[0]!.lineKey;

    store.increment(key);
    expect(store.lines[0]!.qty).toBe(2);

    store.decrement(key);
    expect(store.lines[0]!.qty).toBe(1);

    store.decrement(key);
    expect(store.lines).toHaveLength(0);
  });

  it('clears every line', () => {
    const store = useCartStore();
    store.add(product, variant());
    store.clear();

    expect(store.lines).toHaveLength(0);
    expect(store.subtotal).toBe('0.00');
  });
});
