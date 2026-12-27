import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import CheckoutDrawer from '../CheckoutDrawer.vue';
import { orderApi } from '../../api/orderApi';
import { useOfflineStore } from '@/features/offline/stores/offlineStore';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { OrderQuote, PosOrder } from '@shared/types/order';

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

const line = (): CartLine => ({
  lineKey: '10:5',
  variantId: 10,
  productId: 1,
  productName: 'Latte',
  variantName: 'Large',
  unitPrice: '25000.00',
  optionIds: [],
  optionNames: [],
  qty: 1,
});

const quote = (overrides: Partial<OrderQuote> = {}): OrderQuote => ({
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  channel_config_hash: 'sha256:abc',
  tax_inclusive: false,
  subtotal_amount: '25000.00',
  service_charge_amount: '0.00',
  item_tax_amount: '0.00',
  service_charge_tax_amount: '0.00',
  tax_amount: '0.00',
  rounding_amount: '0.00',
  grand_total: '25000.00',
  items: [],
  payment_policy: {
    cash_rounding_mode: 'none',
    enabled_payment_methods: ['cash', 'edc_debit', 'edc_credit', 'qris'],
    require_reference_for_edc: false,
    require_reference_for_transfer: false,
    max_split_payments: 4,
  },
  ...overrides,
});

const partialOrder = (overrides: Partial<PosOrder> = {}): PosOrder => ({
  id: 501,
  order_number: 'ORD-MIX-1',
  status: 'partially_paid',
  version: 1,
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
  payments: [],
  total_paid: '15000.00',
  items: [],
  customer_note: null,
  completed_at: '2026-12-27T10:00:00+00:00',
  ...overrides,
});

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(orderApi.partiallyPaid).mockResolvedValue({ data: { data: [] } } as never);
});

describe('CheckoutDrawer multi-tender', () => {
  it('computes remaining and change live, then opens a partial session and creates QRIS for the remainder', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote() } } as never);
    vi.mocked(orderApi.checkout).mockResolvedValue({ data: { data: partialOrder(), open_drawer: true } } as never);
    vi.mocked(orderApi.addPayment).mockResolvedValue({
      data: {
        data: {
          order: partialOrder({
            active_payment_intent: {
              uuid: 'intent-1',
              source_type: 'order_payment',
              status: 'pending',
              provider: 'sandbox',
              payment_method: 'qris',
              amount: '10000.00',
              captured_amount: null,
              merchant_order_id: 'SR-1',
              open_bill_id: null,
              order_id: 501,
              qr_string: 'QR',
              qr_image_url: null,
              expires_at: '2026-12-27T10:05:00+00:00',
              provider_expires_at: null,
              failure_reason: null,
              unsettled_reason: null,
              settled_order_id: null,
              last_polled_at: null,
              created_at: null,
              updated_at: null,
            },
          }),
          payments: [],
          active_payment_intent: null,
          open_drawer: false,
        },
      },
    } as never);

    const pinia = createPinia();
    setActivePinia(pinia);
    const wrapper = mount(CheckoutDrawer, {
      props: { isOpen: true, channelId: 1, lines: [line()] },
      global: { plugins: [pinia], stubs: { Teleport: true } },
    });
    await flushPromises();

    await wrapper.find('[data-testid="multi-tender-toggle"]').setValue(true);
    await wrapper.find('[data-testid="multi-payment-amount-0"]').setValue('15000');
    await wrapper.find('[data-testid="multi-cash-received"]').setValue('20000');

    expect(wrapper.find('[data-testid="multi-tender-remaining"]').text()).toContain('10.000');
    expect(wrapper.find('[data-testid="multi-tender-change"]').text()).toContain('5.000');

    await wrapper.find('[data-testid="pay-qris-remaining"]').trigger('click');
    await flushPromises();

    expect(orderApi.checkout).toHaveBeenCalledWith(
      expect.objectContaining({
        payments: [expect.objectContaining({ payment_method: 'cash', amount: '15000.00', cash_received: '20000.00' })],
      }),
      expect.any(String),
    );
    expect(orderApi.addPayment).toHaveBeenCalledWith(
      501,
      { payment_method: 'qris_dynamic', amount: '10000.00' },
      expect.any(String),
    );
    expect(wrapper.emitted('partial-opened')?.[0]?.[0]).toMatchObject({ id: 501, status: 'partially_paid' });
  });

  it('disables multi-tender while offline with an explanatory hint', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote() } } as never);
    const pinia = createPinia();
    setActivePinia(pinia);
    const wrapper = mount(CheckoutDrawer, {
      props: { isOpen: true, channelId: 1, lines: [line()] },
      global: { plugins: [pinia], stubs: { Teleport: true } },
    });
    await flushPromises();

    const offline = useOfflineStore();
    offline.setOnline(false);
    await flushPromises();

    const toggle = wrapper.find('[data-testid="multi-tender-toggle"]');
    expect(toggle.attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="multi-tender-offline-hint"]').text()).toContain('hanya tersedia saat online');
  });
});
