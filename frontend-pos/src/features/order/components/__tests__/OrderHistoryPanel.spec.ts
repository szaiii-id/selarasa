import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import OrderHistoryPanel from '../OrderHistoryPanel.vue';
import { orderApi } from '../../api/orderApi';
import type { PosOrderSummary } from '@shared/types/order';

vi.mock('../../api/orderApi', () => ({
  orderApi: {
    quote: vi.fn(),
    checkout: vi.fn(),
    history: vi.fn(),
    show: vi.fn(),
  },
}));

const summary = (overrides: Partial<PosOrderSummary> = {}): PosOrderSummary => ({
  id: 101,
  order_number: 'ORD-OUTLET-01-20261223-0001',
  status: 'completed',
  version: 0,
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  item_count: 2,
  payment_method: 'cash',
  grand_total: '58000.00',
  completed_at: '2026-12-23T10:00:00+00:00',
  ...overrides,
});

const mountPanel = () => {
  const pinia = createPinia();
  setActivePinia(pinia);

  return mount(OrderHistoryPanel, {
    props: { isOpen: true },
    global: { plugins: [pinia], stubs: { Teleport: true } },
  });
};

beforeEach(() => {
  vi.clearAllMocks();
});

describe('OrderHistoryPanel', () => {
  it('loads the shift history and emits the selected order', async () => {
    vi.mocked(orderApi.history).mockResolvedValue({
      data: { data: [summary()], meta: { current_page: 1, last_page: 1, total: 1 } },
    } as never);

    const wrapper = mountPanel();
    await flushPromises();

    expect(orderApi.history).toHaveBeenCalledTimes(1);
    expect(wrapper.text()).toContain('ORD-OUTLET-01-20261223-0001');
    expect(wrapper.text()).toContain('Rp 58.000');

    const orderButton = wrapper
      .findAll('button')
      .find((button) => button.text().includes('ORD-OUTLET-01-20261223-0001'))!;

    await orderButton.trigger('click');

    expect(wrapper.emitted('select')?.[0]).toEqual([101]);
  });

  it('reports a closed shift instead of showing an empty list', async () => {
    vi.mocked(orderApi.history).mockRejectedValue({
      response: { status: 409, data: { code: 'no_open_shift', message: 'No open shift.' } },
    });

    const wrapper = mountPanel();
    await flushPromises();

    expect(wrapper.emitted('shift-ended')?.[0]).toEqual(['no_open_shift']);
  });
});
