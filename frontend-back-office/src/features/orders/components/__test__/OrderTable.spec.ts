import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import OrderTable from '../OrderTable.vue';
import type { BackOfficeOrderSummary } from '@shared/types/order';

const order = (overrides: Partial<BackOfficeOrderSummary> = {}): BackOfficeOrderSummary => ({
  id: 101,
  order_number: 'ORD-OUTLET-01-20261223-0001',
  status: 'completed',
  version: 0,
  outlet: { id: 1, code: 'OUTLET-01', name: 'SelaRasa' },
  cashier: { id: 'user-1', name: 'Kasir Satu' },
  shift: { id: 5, name: 'Pagi' },
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  item_count: 2,
  payment_method: 'cash',
  grand_total: '58000.00',
  commission_amount: '5800.00',
  net_proceeds: '52200.00',
  merchant_payout_estimate: '52200.00',
  total_hpp: '20000.00',
  hpp_status: 'complete',
  is_grace_period_order: false,
  has_stock_warning: false,
  completed_at: '2026-12-23T10:00:00+00:00',
  voided_at: null,
  ...overrides,
});

const pagination = { current_page: 1, last_page: 3, per_page: 15, total: 31 };

describe('OrderTable', () => {
  it('renders the summary columns and the stock warning indicator', () => {
    const wrapper = mount(OrderTable, {
      props: {
        orders: [order({ has_stock_warning: true, is_grace_period_order: true })],
        isLoading: false,
        errorMessage: null,
        pagination,
      },
    });

    const text = wrapper.text();

    expect(text).toContain('ORD-OUTLET-01-20261223-0001');
    expect(text).toContain('OUTLET-01');
    expect(text).toContain('Kasir Satu');
    expect(text).toContain('Pagi');
    expect(text).toContain('Dine In');
    expect(text).toContain('Selesai');
    expect(text).toContain('Rp 58.000');
    expect(text).toContain('Rp 5.800');
    expect(text).toContain('Rp 52.200');
    expect(text).toContain('Rp 20.000');
    expect(text).toContain('HPP');
    expect(text).toContain('Grace');
  });

  it('emits view and page changes', async () => {
    const wrapper = mount(OrderTable, {
      props: { orders: [order()], isLoading: false, errorMessage: null, pagination },
    });

    await wrapper.find('tbody tr').trigger('click');
    expect(wrapper.emitted('view')?.[0]).toEqual([101]);

    const next = wrapper
      .findAll('button')
      .find((button) => button.text().includes('Berikutnya'))!;
    await next.trigger('click');

    expect(wrapper.emitted('page-change')?.[0]).toEqual([2]);
  });

  it('shows the empty and error states', async () => {
    const wrapper = mount(OrderTable, {
      props: { orders: [], isLoading: false, errorMessage: null, pagination },
    });

    expect(wrapper.text()).toContain('Tidak ada pesanan');

    await wrapper.setProps({ errorMessage: 'Gagal memuat.' });

    expect(wrapper.text()).toContain('Gagal memuat.');
    expect(wrapper.findAll('button').some((button) => button.text().includes('Coba lagi'))).toBe(true);
  });
});
