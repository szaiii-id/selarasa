import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import AffectedVariantsAlert from '../AffectedVariantsAlert.vue';
import type { AffectedVariant } from '@/shared/utils/affectedVariants';

const variant = (overrides: Partial<AffectedVariant> = {}): AffectedVariant => ({
  product_id: 1,
  product_name: 'Nasi Goreng',
  variant_id: 10,
  variant_sku: 'NASI-01-REG',
  variant_name: 'Regular',
  ...overrides,
});

const mountAlert = (variants: AffectedVariant[], props: Record<string, unknown> = {}) =>
  mount(AffectedVariantsAlert, { props: { variants, ...props } });

describe('AffectedVariantsAlert.vue', () => {
  it('renders one table row per affected variant', () => {
    const wrapper = mountAlert([
      variant(),
      variant({ variant_id: 11, variant_name: 'Large', variant_sku: 'NASI-01-LRG' }),
    ]);

    const rows = wrapper.findAll('tbody tr');
    expect(rows).toHaveLength(2);
    expect(rows[0]!.text()).toContain('Nasi Goreng');
    expect(rows[0]!.text()).toContain('Regular');
    expect(rows[0]!.text()).toContain('NASI-01-REG');
    expect(rows[1]!.text()).toContain('Large');
  });

  it('labels the table columns and the conflict as an alert', () => {
    const wrapper = mountAlert([variant()]);

    expect(wrapper.find('[role="alert"]').exists()).toBe(true);
    expect(wrapper.findAll('th').map((th) => th.text())).toEqual(['Produk', 'Varian', 'SKU']);
    expect(wrapper.find('caption').text()).toContain('Produk dan varian');
    expect(wrapper.text()).toContain('Varian terdampak');
  });

  it('shows the count as text, not colour alone', () => {
    const wrapper = mountAlert([variant(), variant({ variant_id: 11 })]);

    expect(wrapper.text()).toContain('2');
  });

  it('falls back to a readable message when the payload has no rows', () => {
    const wrapper = mountAlert([]);

    expect(wrapper.find('table').exists()).toBe(false);
    expect(wrapper.text()).toContain('Tidak ada detail varian');
  });

  it('accepts a custom title and description', () => {
    const wrapper = mountAlert([variant()], {
      title: 'Mode stok tidak dapat diubah',
      description: 'Varian berikut masih memakai resep aktif.',
    });

    expect(wrapper.text()).toContain('Mode stok tidak dapat diubah');
    expect(wrapper.text()).toContain('Varian berikut masih memakai resep aktif.');
  });
});
