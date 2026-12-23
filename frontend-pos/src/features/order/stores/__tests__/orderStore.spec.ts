import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { orderApi } from '../../api/orderApi';
import { useOrderStore } from '../orderStore';
import type { CartLine } from '@/features/cashier/stores/cartStore';
import type { OrderQuote, PosOrder, PosOrderSummary } from '@shared/types/order';

vi.mock('../../api/orderApi', () => ({
  orderApi: {
    quote: vi.fn(),
    checkout: vi.fn(),
    history: vi.fn(),
    show: vi.fn(),
  },
}));

const line = (overrides: Partial<CartLine> = {}): CartLine => ({
  lineKey: '10:5',
  variantId: 10,
  productId: 1,
  productName: 'Latte',
  variantName: 'Large',
  unitPrice: '29000.00',
  optionIds: [5],
  optionNames: ['Oat'],
  qty: 2,
  ...overrides,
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

const order = (overrides: Partial<PosOrder> = {}): PosOrder => ({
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
  ...overrides,
});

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

const apiError = (status: number, data: unknown) => ({ response: { status, data } });

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useOrderStore', () => {
  it('stores the server quote and the cart snapshot it was built from', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote() } } as never);

    const store = useOrderStore();
    const loaded = await store.loadQuote(1, [line()]);

    expect(loaded).toBe(true);
    expect(store.quote?.grand_total).toBe('58000.00');
    expect(store.quotedItems).toEqual([{ variant_id: 10, quantity: 2, selected_option_ids: [5] }]);
    expect(orderApi.quote).toHaveBeenCalledWith({
      channel_id: 1,
      items: [{ variant_id: 10, quantity: 2, selected_option_ids: [5] }],
    });
  });

  it('maps a catalog_changed quote error with its changes', async () => {
    vi.mocked(orderApi.quote).mockRejectedValue(
      apiError(409, {
        code: 'catalog_changed',
        message: 'Harga berubah.',
        changes: [{ variant_id: 10, type: 'price_changed' }],
      }),
    );

    const store = useOrderStore();
    const loaded = await store.loadQuote(1, [line()]);

    expect(loaded).toBe(false);
    expect(store.quote).toBeNull();
    expect(store.error).toMatchObject({
      code: 'catalog_changed',
      status: 409,
      changes: [{ variant_id: 10, type: 'price_changed' }],
    });
  });

  it('builds the checkout payload from the quote, not from the cart', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote() } } as never);
    vi.mocked(orderApi.checkout).mockResolvedValue({ data: { data: order() } } as never);

    const store = useOrderStore();
    await store.loadQuote(1, [line()]);

    const result = await store.checkout(
      [{ payment_method: 'cash', amount: '58000.00', cash_received: '100000.00' }],
      '9b2f7e40-8a15-4c0f-9a21-6c4d5b012345',
    );

    expect(result?.id).toBe(101);
    expect(orderApi.checkout).toHaveBeenCalledWith(
      {
        channel_id: 1,
        expected_channel_config_hash: 'sha256:abc',
        expected_grand_total: '58000.00',
        expected_rounding_mode: null,
        items: [
          {
            variant_id: 10,
            quantity: 2,
            selected_option_ids: [5],
            expected_unit_price: '29000.00',
            expected_modifier_price_deltas: { 5: '4000.00' },
          },
        ],
        payments: [expect.objectContaining({ payment_method: 'cash', cash_received: '100000.00' })],
      },
      '9b2f7e40-8a15-4c0f-9a21-6c4d5b012345',
    );
  });

  it('maps insufficient_stock checkout errors to the shortage list', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote() } } as never);
    vi.mocked(orderApi.checkout).mockRejectedValue(
      apiError(409, {
        code: 'insufficient_stock',
        message: 'Stok bahan tidak mencukupi.',
        errors: [{ raw_material_name: 'Susu Oat', sku: 'RM-0012' }],
      }),
    );

    const store = useOrderStore();
    await store.loadQuote(1, [line()]);

    const result = await store.checkout(
      [{ payment_method: 'cash', amount: '58000.00', cash_received: '100000.00' }],
      '9b2f7e40-8a15-4c0f-9a21-6c4d5b012345',
    );

    expect(result).toBeNull();
    expect(store.error?.code).toBe('insufficient_stock');
    expect(store.error?.stockShortages).toEqual([{ raw_material_name: 'Susu Oat', sku: 'RM-0012' }]);
  });

  it('stores the shift history with its pagination meta', async () => {
    vi.mocked(orderApi.history).mockResolvedValue({
      data: {
        data: [summary()],
        meta: { current_page: 1, last_page: 3, total: 25 },
      },
    } as never);

    const store = useOrderStore();
    const loaded = await store.loadHistory({ status: 'completed' });

    expect(loaded).toBe(true);
    expect(store.history).toHaveLength(1);
    expect(store.historyMeta).toEqual({ current_page: 1, last_page: 3, total: 25 });
    expect(orderApi.history).toHaveBeenCalledWith({ status: 'completed' });
  });

  it('resets the quote and error between checkout dialogs', async () => {
    vi.mocked(orderApi.quote).mockResolvedValue({ data: { data: quote() } } as never);

    const store = useOrderStore();
    await store.loadQuote(1, [line()]);
    store.resetCheckout();

    expect(store.quote).toBeNull();
    expect(store.quotedItems).toEqual([]);
    expect(store.error).toBeNull();
  });
});
