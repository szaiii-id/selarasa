// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import CheckoutDrawer from '@/features/order/components/CheckoutDrawer.vue';
import { orderApi } from '@/features/order/api/orderApi';
import { paymentIntentApi } from '@/features/payment/api/paymentIntentApi';
import type { OrderQuote, PosOrder } from '@shared/types/order';
import type { PaymentIntent } from '@shared/types/payment';

vi.mock('@/features/order/api/orderApi', () => ({
  orderApi: {
    quote: vi.fn(),
    checkout: vi.fn(),
    history: vi.fn(),
    show: vi.fn(),
  },
}));

vi.mock('@/features/payment/api/paymentIntentApi', () => ({
  paymentIntentApi: {
    create: vi.fn(),
    show: vi.fn(),
    refresh: vi.fn(),
    cancel: vi.fn(),
  },
}));

vi.mock('@/features/dining/api/diningApi', () => ({
  diningApi: {
    quote: vi.fn().mockResolvedValue({
      data: {
        data: {
          bill_id: 12,
          bill_number: 'BILL-OUTLET-01-0001',
          bill_version: 7,
          subtotal_amount: '50000.00',
          service_charge_amount: '0.00',
          item_tax_amount: '0.00',
          service_charge_tax_amount: '0.00',
          tax_amount: '0.00',
          rounding_amount: '0.00',
          grand_total: '50000.00',
          payment_policy: {
            cash_rounding_mode: 'none',
            enabled_payment_methods: ['cash', 'qris'],
            require_reference_for_edc: false,
            require_reference_for_transfer: false,
            max_split_payments: 4,
            qris_mode: 'dynamic_gateway',
            gateway_enabled: true,
            gateway_provider: 'sandbox',
          },
          items: [],
        },
      },
    }),
  },
}));

const quote = (qrisMode: 'manual_static' | 'dynamic_gateway' | 'both' = 'dynamic_gateway'): OrderQuote => ({
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  channel_config_hash: 'sha256:abc',
  tax_inclusive: false,
  subtotal_amount: '50000.00',
  service_charge_amount: '0.00',
  item_tax_amount: '0.00',
  service_charge_tax_amount: '0.00',
  tax_amount: '0.00',
  rounding_amount: '0.00',
  grand_total: '50000.00',
  items: [
    {
      variant_id: 10,
      product_name: 'Latte',
      variant_name: 'Large',
      quantity: 2,
      unit_base_price: '25000.00',
      unit_modifiers_total: '0.00',
      unit_price: '25000.00',
      line_subtotal: '50000.00',
      modifiers: [],
    },
  ],
  payment_policy: {
    cash_rounding_mode: 'none',
    enabled_payment_methods: ['cash', 'qris'],
    require_reference_for_edc: false,
    require_reference_for_transfer: false,
    max_split_payments: 4,
    qris_mode: qrisMode,
    gateway_enabled: true,
    gateway_provider: 'sandbox',
  },
});

const intent = (overrides: Partial<PaymentIntent> = {}): PaymentIntent => ({
  uuid: '11111111-1111-4111-8111-111111111111',
  source_type: 'direct_checkout',
  status: 'pending',
  provider: 'sandbox',
  payment_method: 'qris',
  amount: '50000.00',
  captured_amount: null,
  merchant_order_id: 'SR-OUTLET-01-ABC',
  open_bill_id: null,
  qr_string: 'SANDBOX-QRIS|TEST|50000.00',
  qr_image_url: null,
  expires_at: new Date(Date.now() + 300_000).toISOString(),
  provider_expires_at: null,
  failure_reason: null,
  unsettled_reason: null,
  settled_order_id: null,
  last_polled_at: null,
  created_at: new Date().toISOString(),
  updated_at: new Date().toISOString(),
  ...overrides,
});

const order = (): PosOrder => ({
  id: 101,
  order_number: 'ORD-OUTLET-01-20261225-0001',
  status: 'completed',
  version: 0,
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  subtotal_amount: '50000.00',
  service_charge_amount: '0.00',
  item_tax_amount: '0.00',
  service_charge_tax_amount: '0.00',
  tax_amount: '0.00',
  tax_inclusive: false,
  rounding_amount: '0.00',
  grand_total: '50000.00',
  payments: [],
  total_paid: '50000.00',
  items: [],
  customer_note: null,
  completed_at: new Date().toISOString(),
});

const mountDrawer = (props: Record<string, unknown> = {}) => {
  const pinia = createPinia();
  setActivePinia(pinia);

  return mount(CheckoutDrawer, {
    props: {
      isOpen: true,
      channelId: 1,
      lines: [{ lineKey: '10', variantId: 10, productId: 1, productName: 'Latte', variantName: 'Large', unitPrice: '25000.00', optionIds: [], optionNames: [], qty: 2 }],
      ...props,
    },
    global: {
      plugins: [pinia],
      stubs: { Teleport: true },
    },
  });
};

beforeEach(() => {
  vi.clearAllMocks();
});

describe('CheckoutDrawer dynamic QRIS', () => {
  it('creates a direct intent, renders local QR and checks/cancels via API', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote('dynamic_gateway') } } as never);
    vi.mocked(paymentIntentApi.create).mockResolvedValue({ data: { data: intent() } } as never);
    vi.mocked(paymentIntentApi.refresh).mockResolvedValue({
      data: { data: intent({ status: 'captured_unsettled', captured_amount: '45000.00', unsettled_reason: 'amount_mismatch', qr_string: null }) },
    } as never);

    const wrapper = mountDrawer();
    await flushPromises();

    expect(wrapper.find('[data-testid="submit-payment"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="qris-svg"]').exists()).toBe(false);

    await wrapper.find('[data-testid="create-dynamic-qris"]').trigger('click');
    await flushPromises();

    expect(paymentIntentApi.create).toHaveBeenCalledWith(
      {
        source_type: 'direct_checkout',
        sales_channel_id: 1,
        expected_grand_total: '50000.00',
        items: [{ variant_id: 10, quantity: 2, selected_option_ids: [] }],
      },
      expect.any(String),
    );
    expect(wrapper.find('[data-testid="qris-svg"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="qris-countdown"]').text()).toMatch(/^\d{2}:\d{2}$/);
    expect(wrapper.find('[data-testid="qris-check-now"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="qris-cancel"]').exists()).toBe(true);

    await wrapper.find('[data-testid="qris-check-now"]').trigger('click');
    await flushPromises();

    expect(paymentIntentApi.refresh).toHaveBeenCalledWith('11111111-1111-4111-8111-111111111111');
    expect(wrapper.find('[data-testid="qris-unsettled"]').text()).toContain(
      'Uang diterima — perlu tindak lanjut Back Office, jangan minta bayar ulang',
    );
    expect(wrapper.find('[data-testid="qris-unsettled"]').text()).toContain('Nominal');
  });

  it('emits the settled order and reset state after capture settles', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote('dynamic_gateway') } } as never);
    vi.mocked(paymentIntentApi.create).mockResolvedValue({ data: { data: intent() } } as never);
    vi.mocked(paymentIntentApi.refresh).mockResolvedValue({
      data: { data: intent({ status: 'settled', settled_order_id: 101, qr_string: null }) },
    } as never);
    vi.mocked(orderApi.show).mockResolvedValue({ data: { data: order() } } as never);

    const wrapper = mountDrawer();
    await flushPromises();

    await wrapper.find('[data-testid="create-dynamic-qris"]').trigger('click');
    await flushPromises();
    await wrapper.find('[data-testid="qris-check-now"]').trigger('click');
    await flushPromises();

    expect(orderApi.show).toHaveBeenCalledWith(101);
    expect(wrapper.emitted('paid')?.[0]?.[0]).toMatchObject({ id: 101 });
  });

  it('shows failed, expired and cancelled statuses with a new attempt action', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote('dynamic_gateway') } } as never);
    vi.mocked(paymentIntentApi.create).mockResolvedValue({ data: { data: intent() } } as never);
    vi.mocked(paymentIntentApi.refresh)
      .mockResolvedValueOnce({ data: { data: intent({ status: 'failed', failure_reason: 'provider_create_failed', qr_string: null }) } } as never)
      .mockResolvedValueOnce({ data: { data: intent({ status: 'expired', qr_string: null }) } } as never);
    vi.mocked(paymentIntentApi.cancel).mockResolvedValue({
      data: { data: intent({ status: 'cancelled', qr_string: null }) },
    } as never);

    const wrapper = mountDrawer();
    await flushPromises();
    await wrapper.find('[data-testid="create-dynamic-qris"]').trigger('click');
    await flushPromises();

    await wrapper.find('[data-testid="qris-check-now"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="qris-failed"]').text()).toContain('Pembayaran gagal');

    await wrapper.find('[data-testid="qris-new-attempt"]').trigger('click');
    await wrapper.find('[data-testid="create-dynamic-qris"]').trigger('click');
    await flushPromises();

    await wrapper.find('[data-testid="qris-check-now"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="qris-expired"]').text()).toContain('QRIS kedaluwarsa');

    await wrapper.find('[data-testid="qris-new-attempt"]').trigger('click');
    await wrapper.find('[data-testid="create-dynamic-qris"]').trigger('click');
    await flushPromises();

    await wrapper.find('[data-testid="qris-cancel"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="qris-cancelled"]').text()).toContain('QRIS dibatalkan');
  });

  it('supports both mode by toggling between manual and dynamic tabs', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote('both') } } as never);

    const wrapper = mountDrawer();
    await flushPromises();

    expect(wrapper.find('[data-testid="payment-mode-tabs"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="submit-payment"]').exists()).toBe(true);

    await wrapper.find('[data-testid="payment-mode-dynamic"]').trigger('click');
    expect(wrapper.find('[data-testid="create-dynamic-qris"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="submit-payment"]').exists()).toBe(false);

    await wrapper.find('[data-testid="payment-mode-manual"]').trigger('click');
    expect(wrapper.find('[data-testid="submit-payment"]').exists()).toBe(true);
  });

  it('resumes an existing Open Bill intent without creating a new one', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote('dynamic_gateway') } } as never);
    vi.mocked(paymentIntentApi.show).mockResolvedValue({
      data: { data: intent({ source_type: 'open_bill', open_bill_id: 12 }) },
    } as never);

    const wrapper = mountDrawer({
      mode: 'settle-open-bill',
      openBillId: 12,
      billVersion: 7,
      resumeIntentUuid: '11111111-1111-4111-8111-111111111111',
    });
    await flushPromises();

    expect(paymentIntentApi.show).toHaveBeenCalledWith('11111111-1111-4111-8111-111111111111');
    expect(paymentIntentApi.create).not.toHaveBeenCalled();
    expect(wrapper.find('[data-testid="qris-svg"]').exists()).toBe(true);
  });
});
