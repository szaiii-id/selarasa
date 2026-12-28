// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import SelfOrderPage from '../SelfOrderPage.vue';
import { publicSelfOrderApi } from '@/features/self-order/api/publicSelfOrderApi';

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { token: 'qr-token' } }),
}));

vi.mock('@/features/self-order/api/publicSelfOrderApi', () => ({
  publicSelfOrderApi: {
    getMenu: vi.fn(),
    quote: vi.fn(),
    submit: vi.fn(),
    getRequest: vi.fn(),
    cancelRequest: vi.fn(),
  },
}));

vi.mock('@/features/self-order/components/ProductDetailModal.vue', () => ({
  default: { template: '<div />' },
}));

const menu = {
  outlet: { display_name: 'Outlet Utama' },
  table_label: 'Meja A01',
  is_accepting_orders: true,
  unavailable_reason: null,
  categories: [],
  products: [],
  pricing: {
    tax_percent: '0.00',
    service_charge_percent: '0.00',
    tax_inclusive: false,
    service_charge_taxable: false,
  },
};

const pendingRequest = {
  request_code: 'SO-20261228-000001',
  status: 'pending_confirmation' as const,
  table_label: 'Meja A01',
  guest_name: 'Budi',
  order_note: null,
  subtotal: '25000.00',
  service_charge_amount: '0.00',
  tax_amount: '0.00',
  estimated_total: '25000.00',
  expires_at: '2026-12-28T12:00:00+00:00',
  open_bill_round_no: null,
  reject_reason: null,
  items: [],
};

describe('SelfOrderPage polling', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
    window.sessionStorage.clear();
    window.sessionStorage.setItem('selarasa.self-order.tracking.qr-token', 'tracking-token');
    vi.mocked(publicSelfOrderApi.getMenu).mockResolvedValue({ data: { data: menu } } as never);
    vi.mocked(publicSelfOrderApi.getRequest).mockResolvedValue({
      data: { data: pendingRequest },
    } as never);
  });

  it('pauses the 5s interval while hidden and refreshes once when visible', async () => {
    vi.useFakeTimers();

    try {
      const wrapper = mount(SelfOrderPage);
      await flushPromises();

      const statusButton = wrapper
        .findAll('button')
        .find((button) => button.text().includes('Lihat Status'));
      expect(statusButton).toBeDefined();
      await statusButton!.trigger('click');
      await flushPromises();

      vi.mocked(publicSelfOrderApi.getRequest).mockClear();
      await vi.advanceTimersByTimeAsync(5000);
      expect(publicSelfOrderApi.getRequest).toHaveBeenCalledTimes(1);

      Object.defineProperty(document, 'hidden', { configurable: true, value: true });
      document.dispatchEvent(new Event('visibilitychange'));
      vi.mocked(publicSelfOrderApi.getRequest).mockClear();
      await vi.advanceTimersByTimeAsync(15000);
      expect(publicSelfOrderApi.getRequest).not.toHaveBeenCalled();

      Object.defineProperty(document, 'hidden', { configurable: true, value: false });
      document.dispatchEvent(new Event('visibilitychange'));
      await flushPromises();
      expect(publicSelfOrderApi.getRequest).toHaveBeenCalledTimes(1);

      await vi.advanceTimersByTimeAsync(5000);
      expect(publicSelfOrderApi.getRequest).toHaveBeenCalledTimes(2);
      wrapper.unmount();
    } finally {
      Object.defineProperty(document, 'hidden', { configurable: true, value: false });
      vi.useRealTimers();
    }
  });
});
