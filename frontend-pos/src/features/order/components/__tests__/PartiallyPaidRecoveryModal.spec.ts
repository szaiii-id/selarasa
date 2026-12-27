import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import PartiallyPaidRecoveryModal from '../PartiallyPaidRecoveryModal.vue';
import { orderApi } from '../../api/orderApi';
import type { PosOrder } from '@shared/types/order';

vi.mock('../../api/orderApi', () => ({
  orderApi: {
    quote: vi.fn(),
    checkout: vi.fn(),
    history: vi.fn(),
    show: vi.fn(),
    partiallyPaid: vi.fn(),
    addPayment: vi.fn(),
    cancelPaymentSession: vi.fn(),
  },
}));

vi.mock('@/features/payment/api/paymentIntentApi', () => ({
  paymentIntentApi: {
    refresh: vi.fn(),
    cancel: vi.fn(),
  },
}));

const partial = (overrides: Partial<PosOrder> = {}): PosOrder => ({
  id: 70,
  order_number: 'ORD-MIX-70',
  status: 'partially_paid',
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
  paid_amount: '15000.00',
  remaining_amount: '10000.00',
  payments: [
    {
      id: 1,
      payment_method: 'cash',
      provider: 'manual',
      payment_status: 'captured',
      status: 'posted',
      amount: '15000.00',
      applied_amount: '15000.00',
      cash_received: '20000.00',
      change_amount: '5000.00',
      external_reference: null,
      reference_number: null,
      issuer_label: null,
      card_last4: null,
    },
  ],
  total_paid: '15000.00',
  items: [],
  customer_note: null,
  completed_at: '2026-12-27T10:00:00+00:00',
  ...overrides,
});

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(orderApi.partiallyPaid).mockResolvedValue({ data: { data: [partial()] } } as never);
});

describe('PartiallyPaidRecoveryModal', () => {
  it('pays the remaining balance with cash, emits open-drawer and completion', async () => {
    vi.mocked(orderApi.addPayment).mockResolvedValue({
      data: {
        data: {
          order: partial({ status: 'completed', paid_amount: '25000.00', remaining_amount: '0.00' }),
          payments: [],
          active_payment_intent: null,
          open_drawer: true,
        },
      },
    } as never);

    const pinia = createPinia();
    setActivePinia(pinia);
    const wrapper = mount(PartiallyPaidRecoveryModal, {
      props: { isOpen: true },
      global: { plugins: [pinia], stubs: { Teleport: true } },
    });
    await flushPromises();

    await wrapper.find('[data-testid="partial-pay-cash-received"]').setValue('10000');
    await wrapper.find('[data-testid="partial-pay-submit"]').trigger('click');
    await flushPromises();

    expect(orderApi.addPayment).toHaveBeenCalledWith(
      70,
      { payment_method: 'cash', amount: '10000.00', cash_received: '10000.00' },
      expect.any(String),
    );
    expect(wrapper.emitted('open-drawer')).toHaveLength(1);
    expect(wrapper.emitted('completed')?.[0]?.[0]).toMatchObject({ id: 70, status: 'completed' });
  });

  it('requires reason and EDC void reference before cancelling a session with EDC leg', async () => {
    const withEdc = partial({
      payments: [
        partial().payments[0]!,
        {
          id: 2,
          payment_method: 'edc_debit',
          provider: 'manual',
          payment_status: 'captured',
          status: 'posted',
          amount: '5000.00',
          applied_amount: '5000.00',
          cash_received: null,
          change_amount: '0.00',
          external_reference: null,
          reference_number: 'EDC-1',
          issuer_label: null,
          card_last4: null,
        },
      ],
      paid_amount: '20000.00',
      remaining_amount: '5000.00',
    });
    vi.mocked(orderApi.partiallyPaid).mockResolvedValue({ data: { data: [withEdc] } } as never);
    vi.mocked(orderApi.cancelPaymentSession).mockResolvedValue({
      data: { data: partial({ status: 'cancelled' }), voided_payment_ids: [1, 2] },
    } as never);

    const pinia = createPinia();
    setActivePinia(pinia);
    const wrapper = mount(PartiallyPaidRecoveryModal, {
      props: { isOpen: true },
      global: { plugins: [pinia], stubs: { Teleport: true } },
    });
    await flushPromises();

    expect(wrapper.find('[data-testid="partial-edc-warning"]').exists()).toBe(true);

    await wrapper.find('[data-testid="partial-cancel-reason"]').setValue('Pembeli batal');
    await wrapper.find('[data-testid="partial-cancel-session"]').trigger('click');
    await flushPromises();
    expect(orderApi.cancelPaymentSession).not.toHaveBeenCalled();

    await wrapper.find('[data-testid="partial-edc-warning"]');
    await wrapper.find('[data-testid="partial-void-reference"]').setValue('VOID-EDC-9');
    await wrapper.find('[data-testid="partial-cancel-session"]').trigger('click');
    await flushPromises();

    expect(orderApi.cancelPaymentSession).toHaveBeenCalledWith(70, {
      reason: 'Pembeli batal',
      void_reference: 'VOID-EDC-9',
    });
  });
});
