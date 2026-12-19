// @vitest-environment jsdom
import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementStockPreview from '../MovementStockPreview.vue';
import type { StockPreview } from '@/features/inventory/movements/composables/useStockPreview';

describe('MovementStockPreview.vue', () => {
  const createWrapper = (preview: StockPreview | null) =>
    mount(MovementStockPreview, { props: { preview } });

  it('hides when preview is null', () => {
    const wrapper = createWrapper(null);
    expect(wrapper.find('div').exists()).toBe(false);
  });

  it('shows negative state with error styling and message', () => {
    const wrapper = createWrapper({
      before: 10,
      after: -2,
      delta: -12,
      unit: 'kg',
      isNegative: true,
      isBelowMinimum: false,
      isSameAsBefore: false,
      isValid: false,
    });

    expect(wrapper.text()).toContain('10.00');
    expect(wrapper.text()).toContain('-2.00 kg');
    expect(wrapper.text()).toContain('Stock would become negative — operation rejected by server');
    expect(wrapper.find('.bg-error\\/5').exists()).toBe(true);
  });

  it('shows below-minimum warning state', () => {
    const wrapper = createWrapper({
      before: 10,
      after: 2,
      delta: -8,
      unit: 'kg',
      isNegative: false,
      isBelowMinimum: true,
      isSameAsBefore: false,
      isValid: true,
    });

    expect(wrapper.text()).toContain('Result will be below minimum stock level');
    expect(wrapper.find('.bg-warning\\/5').exists()).toBe(true);
  });

  it('shows healthy/same-as-before messages', async () => {
    const wrapper = createWrapper({
      before: 10,
      after: 10,
      delta: 0,
      unit: 'kg',
      isNegative: false,
      isBelowMinimum: false,
      isSameAsBefore: true,
      isValid: false,
    });

    expect(wrapper.text()).toContain('No change from current stock');
    expect(wrapper.find('.bg-success\\/5').exists()).toBe(true);

    await wrapper.setProps({
      preview: {
        before: 10,
        after: 12,
        delta: 2,
        unit: 'kg',
        isNegative: false,
        isBelowMinimum: false,
        isSameAsBefore: false,
        isValid: true,
      },
    });
    expect(wrapper.text()).toContain('Stock level will remain healthy');
  });
});
