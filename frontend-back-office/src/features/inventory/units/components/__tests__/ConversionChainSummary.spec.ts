import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import ConversionChainSummary from '../ConversionChainSummary.vue';
import type { ConversionSummary } from '../../types/unit';

describe('ConversionChainSummary.vue', () => {
  const createSummary = (overrides: Partial<ConversionSummary> = {}): ConversionSummary => ({
    direct: '1 KARTON = 12 KOTAK',
    equivalent: null,
    alternate: null,
    warning: null,
    warningText: null,
    ...overrides,
  });

  const createWrapper = (summary: ConversionSummary | null) =>
    mount(ConversionChainSummary, { props: { summary } });

  it('menampilkan bentuk langsung', () => {
    const wrapper = createWrapper(createSummary());

    expect(wrapper.text()).toContain('1 KARTON = 12 KOTAK');
  });

  it('menampilkan ekuivalen satuan dasar', () => {
    const wrapper = createWrapper(createSummary({ equivalent: 'setara 12.000 ML' }));

    expect(wrapper.text()).toContain('setara 12.000 ML');
  });

  it('menampilkan peringatan arah terbalik dengan warna error', () => {
    const wrapper = createWrapper(
      createSummary({
        warning: 'reversed',
        warningText: 'Arah tampak terbalik: rantai yang ada menyatakan 1 KARTON = 12 KOTAK.',
      })
    );

    const warning = wrapper.find('[role="status"]');
    expect(warning.exists()).toBe(true);
    expect(warning.classes()).toContain('text-error');
    expect(warning.text()).toContain('Arah tampak terbalik');
  });

  it('menampilkan peringatan tidak konsisten dengan warna warning', () => {
    const wrapper = createWrapper(
      createSummary({ warning: 'inconsistent', warningText: 'Tidak konsisten dengan rantai.' })
    );

    expect(wrapper.find('[role="status"]').classes()).toContain('text-warning');
  });

  it('menampilkan catatan konsisten saat ada jalur alternatif', () => {
    const wrapper = createWrapper(
      createSummary({ alternate: 'Konsisten dengan rantai: 1 KARTON = 12 KOTAK' })
    );

    expect(wrapper.text()).toContain('Konsisten dengan rantai');
    expect(wrapper.find('[role="status"]').exists()).toBe(false);
  });

  it('menampilkan dash saat summary null', () => {
    expect(createWrapper(null).text()).toBe('—');
  });
});
