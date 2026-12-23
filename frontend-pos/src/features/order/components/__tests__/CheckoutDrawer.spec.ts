import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import CheckoutDrawer from '../CheckoutDrawer.vue';
import { orderApi } from '../../api/orderApi';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { OrderQuote, PosOrder } from '@shared/types/order';

vi.mock('../../api/orderApi', () => ({
  orderApi: {
    quote: vi.fn(),
    checkout: vi.fn(),
    history: vi.fn(),
    show: vi.fn(),
  },
}));

const line = (): CartLine => ({
  lineKey: '10:5',
  variantId: 10,
  productId: 1,
  productName: 'Latte',
  variantName: 'Large',
  unitPrice: '29000.00',
  optionIds: [5],
  optionNames: ['Oat'],
  qty: 2,
});

const quote = (overrides: Partial<OrderQuote> = {}): OrderQuote => ({
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  channel_config_hash: 'sha256:abc',
  tax_inclusive: false,
  subtotal_amount: '58000.00',
  service_charge_amount: '0.00',
  item_tax_amount: '0.00',
  service_charge_tax_amount: '0.00',
  tax_amount: '0.00',
  rounding_amount: '0.00',
  grand_total: '58000.00',
  items: [
    {
      variant_id: 10,
      product_name: 'Latte',
      variant_name: 'Large',
      quantity: 2,
      unit_base_price: '25000.00',
      unit_modifiers_total: '4000.00',
      unit_price: '29000.00',
      line_subtotal: '58000.00',
      modifiers: [
        { modifier_option_id: 5, group_name: 'Milk', option_name: 'Oat', price_delta: '4000.00' },
      ],
    },
  ],
  ...overrides,
});

const order = (): PosOrder => ({
  id: 101,
  order_number: 'ORD-OUTLET-01-20261223-0001',
  status: 'completed',
  version: 0,
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  subtotal_amount: '58000.00',
  service_charge_amount: '0.00',
  item_tax_amount: '0.00',
  service_charge_tax_amount: '0.00',
  tax_amount: '0.00',
  tax_inclusive: false,
  rounding_amount: '0.00',
  grand_total: '58000.00',
  payments: [
    {
      id: 1,
      payment_method: 'cash',
      provider: 'manual',
      payment_status: 'captured',
      amount: '58000.00',
      cash_received: '100000.00',
      change_amount: '42000.00',
      external_reference: null,
      reference_number: null,
      issuer_label: null,
      card_last4: null,
    },
  ],
  total_paid: '58000.00',
  items: [],
  customer_note: null,
  completed_at: '2026-12-23T10:00:00+00:00',
});

const mountDrawer = () => {
  const pinia = createPinia();
  setActivePinia(pinia);

  return mount(CheckoutDrawer, {
    props: { isOpen: true, channelId: 1, lines: [line()] },
    global: {
      plugins: [pinia],
      stubs: { Teleport: true },
    },
  });
};

const payButton = (wrapper: ReturnType<typeof mountDrawer>) =>
  wrapper.findAll('button').find((button) => button.text().includes('Selesaikan Pembayaran'))!;

beforeEach(() => {
  vi.clearAllMocks();
});

describe('CheckoutDrawer', () => {
  it('quotes on open, computes change and emits the paid order', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote() } } as never);
    vi.mocked(orderApi.checkout).mockResolvedValue({ data: { data: order() } } as never);

    const wrapper = mountDrawer();
    await flushPromises();

    expect(wrapper.text()).toContain('Rp 58.000');
    expect(wrapper.text()).toContain('Latte · Large × 2');

    const cashInput = wrapper.find('input[inputmode="decimal"]');
    await cashInput.setValue('100000');

    expect(wrapper.text()).toContain('Rp 42.000');
    expect(payButton(wrapper).attributes('disabled')).toBeUndefined();

    await payButton(wrapper).trigger('click');
    await flushPromises();

    expect(orderApi.checkout).toHaveBeenCalledWith(
      expect.objectContaining({
        payments: [expect.objectContaining({ payment_method: 'cash', cash_received: '100000.00' })],
      }),
      expect.any(String),
    );
    expect(wrapper.emitted('paid')?.[0]?.[0]).toMatchObject({ id: 101 });
  });

  it('requires an external reference on an aggregator channel', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({
      data: {
        data: quote({
          channel: { id: 2, code: 'gofood', name: 'GoFood', type: 'aggregator' },
        }),
      },
    } as never);
    vi.mocked(orderApi.checkout).mockResolvedValue({ data: { data: order() } } as never);

    const wrapper = mountDrawer();
    await flushPromises();

    expect(wrapper.find('input[inputmode="decimal"]').exists()).toBe(false);
    expect(payButton(wrapper).attributes('disabled')).toBeDefined();

    await wrapper.find('input[placeholder="e.g. GOFOOD-123"]').setValue('GOFOOD-999');

    expect(payButton(wrapper).attributes('disabled')).toBeUndefined();

    await payButton(wrapper).trigger('click');
    await flushPromises();

    expect(orderApi.checkout).toHaveBeenCalledWith(
      expect.objectContaining({
        payments: [expect.objectContaining({ payment_method: 'external_aggregator', external_reference: 'GOFOOD-999' })],
      }),
      expect.any(String),
    );
  });

  it('rounds the cash remainder in a split payment', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({
      data: {
        data: quote({
          grand_total: '25085.00',
          subtotal_amount: '25085.00',
          payment_policy: {
            cash_rounding_mode: 'nearest_100',
            enabled_payment_methods: ['cash', 'qris'],
            require_reference_for_edc: false,
            require_reference_for_transfer: false,
            max_split_payments: 4,
          },
        }),
      },
    } as never);
    vi.mocked(orderApi.checkout).mockResolvedValue({ data: { data: order() } } as never);

    const wrapper = mountDrawer();
    await flushPromises();

    await wrapper.find('[data-testid="split-toggle"]').setValue(true);
    await wrapper.find('[data-testid="add-payment-line"]').trigger('click');

    await wrapper.find('[data-testid="payment-line-1"] [data-testid="payment-amount"]').setValue('10000');
    await wrapper.find('[data-testid="payment-line-0"] [data-testid="cash-received"]').setValue('20000');

    // 25085 - 10000 = 15085 -> nearest 100 = 15100 (+15).
    expect(wrapper.text()).toContain('Rp 15');
    expect(wrapper.text()).toContain('Rp 15.100');

    await wrapper.find('[data-testid="submit-payment"]').trigger('click');
    await flushPromises();

    expect(orderApi.checkout).toHaveBeenCalledWith(
      expect.objectContaining({
        expected_rounding_mode: 'nearest_100',
        payments: [
          expect.objectContaining({ payment_method: 'cash', amount: '15100.00' }),
          expect.objectContaining({ payment_method: 'qris', amount: '10000.00' }),
        ],
      }),
      expect.any(String),
    );
  });

  it('asks the page to refresh the catalog when the quote is stale', async () => {
    vi.mocked(orderApi.quote).mockRejectedValue({
      response: {
        status: 409,
        data: {
          code: 'catalog_changed',
          message: 'Harga berubah.',
          changes: [{ variant_id: 10, type: 'price_changed' }],
        },
      },
    });

    const wrapper = mountDrawer();
    await flushPromises();

    expect(wrapper.emitted('catalog-changed')).toHaveLength(1);
    expect(wrapper.text()).toContain('Harga berubah.');
  });

  it('reports a closed shift to the page', async () => {
    vi.mocked(orderApi.quote).mockRejectedValue({
      response: {
        status: 409,
        data: { code: 'no_open_shift', message: 'No open shift.' },
      },
    });

    const wrapper = mountDrawer();
    await flushPromises();

    expect(wrapper.emitted('shift-ended')?.[0]).toEqual(['no_open_shift']);
  });
});
