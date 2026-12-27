import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import RefundRestockIndex from '../RefundRestockIndex.vue';
import { refundRestockApi } from '@/features/inventory/refund-restocks/api/refundRestockApi';
import type { RefundRestockItem } from '@/features/inventory/refund-restocks/types/refundRestock';

vi.mock('@/shared/stores/authStore', () => ({
  useAuthStore: () => ({ user: { role: 'admin' } }),
}));

vi.mock('@/features/inventory/refund-restocks/api/refundRestockApi', () => ({
  refundRestockApi: {
    list: vi.fn(),
    retry: vi.fn(),
    dismiss: vi.fn(),
  },
}));

const item = (overrides: Partial<RefundRestockItem> = {}): RefundRestockItem => ({
  id: 11,
  outlet_id: 1,
  order_id: 20,
  order_item_id: 30,
  refund_id: 40,
  restock_qty: '1.0000',
  status: 'deferred',
  deferred_reason: 'baseline_blocked',
  material_snapshots: [
    { raw_material_id: 5, qty_base: '10.0000', unit_cost_snapshot: '2000.0000', total_cost: '20000.00', stock_movement_id: null },
  ],
  requested_by: 'user-1',
  posted_at: null,
  resolved_by: null,
  resolved_at: null,
  resolution_note: null,
  created_at: '2026-12-27T10:00:00+00:00',
  updated_at: '2026-12-27T10:00:00+00:00',
  order: { id: 20, order_number: 'ORD-20', status: 'completed' },
  order_item: { id: 30, product_name: 'Air Mineral', variant_name: 'Botol', quantity: 1 },
  refund: { id: 40, uuid: 'abcd1234-0000-0000-0000-000000000000', status: 'succeeded', provider: 'manual', payment_method: 'manual' },
  ...overrides,
});

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(refundRestockApi.list).mockResolvedValue({
    data: { data: [item()], meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 } },
  } as never);
  vi.mocked(refundRestockApi.retry).mockResolvedValue({ data: { data: item({ status: 'posted' }) } } as never);
  vi.mocked(refundRestockApi.dismiss).mockResolvedValue({ data: { data: item({ status: 'cancelled' }) } } as never);
});

describe('RefundRestockIndex', () => {
  it('loads deferred queue, retries it, and requires a note before dismissing', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const wrapper = mount(RefundRestockIndex, {
      global: { plugins: [pinia], stubs: { Teleport: true } },
    });
    await flushPromises();

    expect(wrapper.find('[data-testid="refund-restock-deferred-badge"]').text()).toContain('1 deferred');
    expect(wrapper.text()).toContain('ORD-20');
    expect(wrapper.text()).toContain('baseline_blocked');

    await wrapper.find('[data-testid="refund-restock-retry-11"]').trigger('click');
    await flushPromises();
    expect(refundRestockApi.retry).toHaveBeenCalledWith(11);

    await wrapper.find('[data-testid="refund-restock-dismiss-11"]').trigger('click');
    const submit = wrapper.find('[data-testid="refund-restock-dismiss-submit"]');
    expect(submit.attributes('disabled')).toBeDefined();

    await wrapper.find('[data-testid="refund-restock-dismiss-note"]').setValue('Barang rusak, tidak direstock');
    expect(wrapper.find('[data-testid="refund-restock-dismiss-submit"]').attributes('disabled')).toBeUndefined();
    await wrapper.find('[data-testid="refund-restock-dismiss-submit"]').trigger('click');
    await flushPromises();

    expect(refundRestockApi.dismiss).toHaveBeenCalledWith(11, 'Barang rusak, tidak direstock');
  });
});
