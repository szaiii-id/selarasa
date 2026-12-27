import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import OrderRefundModal from '../OrderRefundModal.vue';
import { orderApi } from '../../api/orderApi';
import type { PosOrder } from '@shared/types/order';

const authState = vi.hoisted(() => ({ role: 'admin' }));

vi.mock('@/shared/stores/authStore', () => ({
  useAuthStore: () => ({ user: { role: authState.role } }),
}));

vi.mock('../../api/orderApi', () => ({
  orderApi: {
    quote: vi.fn(),
    checkout: vi.fn(),
    history: vi.fn(),
    show: vi.fn(),
    partiallyPaid: vi.fn(),
    addPayment: vi.fn(),
    cancelPaymentSession: vi.fn(),
    refundOrder: vi.fn(),
  },
}));

const order = (overrides: Partial<PosOrder> = {}): PosOrder => ({
  id: 88,
  order_number: 'ORD-REFUND-88',
  status: 'completed',
  version: 2,
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  subtotal_amount: '25000.00',
  service_charge_amount: '0.00',
  item_tax_amount: '0.00',
  service_charge_tax_amount: '0.00',
  tax_amount: '0.00',
  tax_inclusive: false,
  rounding_amount: '0.00',
  grand_total: '25000.00',
  paid_amount: '25000.00',
  remaining_amount: '0.00',
  payments: [
    {
      id: 1,
      payment_method: 'cash',
      provider: 'manual',
      payment_status: 'captured',
      status: 'posted',
      amount: '15000.00',
      applied_amount: '15000.00',
      cash_received: '15000.00',
      change_amount: '0.00',
      external_reference: null,
      reference_number: null,
      issuer_label: null,
      card_last4: null,
    },
    {
      id: 2,
      payment_method: 'qris',
      provider: 'sandbox',
      payment_status: 'captured',
      status: 'posted',
      amount: '10000.00',
      applied_amount: '10000.00',
      cash_received: null,
      change_amount: '0.00',
      external_reference: null,
      reference_number: null,
      issuer_label: null,
      card_last4: null,
    },
  ],
  total_paid: '25000.00',
  items: [
    {
      id: 9,
      product_name: 'Air Mineral',
      variant_name: 'Botol',
      sku: 'AIR-1',
      quantity: 1,
      unit_price: '25000.00',
      line_subtotal: '25000.00',
      notes: null,
      modifiers: [],
      allow_restock_on_refund: true,
    },
  ],
  customer_note: null,
  completed_at: '2026-12-27T10:00:00+00:00',
  ...overrides,
});

beforeEach(() => {
  vi.clearAllMocks();
  authState.role = 'admin';
});

describe('OrderRefundModal', () => {
  it('allocates cash first and sends restock_items for an opt-in admin refund', async () => {
    vi.mocked(orderApi.refundOrder).mockResolvedValue({ data: { data: { provider: 'manual' } } } as never);
    const pinia = createPinia();
    setActivePinia(pinia);
    const wrapper = mount(OrderRefundModal, {
      props: { isOpen: true, order: order() },
      global: { plugins: [pinia], stubs: { Teleport: true } },
    });
    await flushPromises();

    await wrapper.find('[data-testid="refund-auto-cash-first"]').trigger('click');
    await wrapper.find('[data-testid="refund-reason"]').setValue('Barang dikembalikan utuh');
    await wrapper.find('[data-testid="refund-restock-9"]').setValue(true);
    await wrapper.find('[data-testid="refund-submit"]').trigger('click');
    await flushPromises();

    expect(orderApi.refundOrder).toHaveBeenCalledWith(
      88,
      expect.objectContaining({
        refund_type: 'full',
        amount: '25000.00',
        allocations: [
          { payment_id: 1, amount: '15000.00' },
          { payment_id: 2, amount: '10000.00' },
        ],
        items: [expect.objectContaining({ order_item_id: 9, quantity: 1, amount: '25000.00' })],
        restock_items: [{ order_item_id: 9, quantity: 1 }],
      }),
      expect.any(String),
    );
  });

  it('hides restock checkboxes for cashier and locks restock for offline deferred orders', async () => {
    authState.role = 'cashier';
    const pinia = createPinia();
    setActivePinia(pinia);
    const cashierWrapper = mount(OrderRefundModal, {
      props: { isOpen: true, order: order() },
      global: { plugins: [pinia], stubs: { Teleport: true } },
    });
    await flushPromises();
    expect(cashierWrapper.find('[data-testid="refund-restock-9"]').exists()).toBe(false);

    authState.role = 'admin';
    const deferredWrapper = mount(OrderRefundModal, {
      props: { isOpen: true, order: order({ inventory_deduction_status: 'deferred' }) },
      global: { plugins: [pinia], stubs: { Teleport: true } },
    });
    await flushPromises();
    expect(deferredWrapper.find('[data-testid="refund-restock-9"]').attributes('disabled')).toBeDefined();
    expect(deferredWrapper.find('[data-testid="refund-restock-offline-warning"]').exists()).toBe(true);
  });
});
