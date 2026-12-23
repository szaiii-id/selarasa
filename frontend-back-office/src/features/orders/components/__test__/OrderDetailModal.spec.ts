import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import OrderDetailModal from '../OrderDetailModal.vue';
import type { BackOfficeOrderDetail, OrderError } from '@shared/types/order';

const detail = (overrides: Partial<BackOfficeOrderDetail> = {}): BackOfficeOrderDetail => ({
  id: 101,
  order_number: 'ORD-OUTLET-01-20261223-0001',
  status: 'completed',
  version: 3,
  is_grace_period_order: false,
  has_stock_warning: false,
  outlet: { id: 1, code: 'OUTLET-01', name: 'SelaRasa', timezone: 'Asia/Makassar' },
  cashier: { id: 'user-1', name: 'Kasir Satu', username: 'kasir' },
  cashier_shift_id: 5,
  shift_is_open: true,
  payment_method: 'cash',
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  channel_config_snapshot: {
    commission_percent: '0.00',
    tax_rate_percent: '0.00',
    service_charge_rate_percent: '0.00',
    tax_inclusive: false,
    service_charge_taxable: true,
  },
  amounts: {
    subtotal_amount: '58000.00',
    service_charge_amount: '0.00',
    item_tax_amount: '0.00',
    service_charge_tax_amount: '0.00',
    tax_amount: '0.00',
    rounding_amount: '0.00',
    grand_total: '58000.00',
  },
  financials: {
    commission_amount: '5800.00',
    net_proceeds: '52200.00',
    merchant_payout_estimate: '52200.00',
    total_hpp: '20000.00',
    gross_margin: '38000.00',
  },
  total_paid: '58000.00',
  cash_paid_total: '58000.00',
  non_cash_direct_paid_total: '0.00',
  aggregator_paid_total: '0.00',
  hpp_status: 'complete',
  items: [
    {
      id: 1,
      product_id: 10,
      product_variant_id: 20,
      product_name: 'Latte',
      variant_name: 'Large',
      sku: 'LAT-L',
      is_taxable: true,
      is_service_chargeable: true,
      unit_base_price: '25000.00',
      unit_modifiers_total: '4000.00',
      unit_price: '29000.00',
      quantity: 2,
      line_subtotal: '58000.00',
      unit_hpp: '10000.00',
      line_hpp: '20000.00',
      hpp_status: 'complete',
      notes: 'Less ice',
      modifiers: [
        {
          modifier_group_id: 1,
          modifier_option_id: 5,
          group_name: 'Milk',
          option_name: 'Oat',
          price_delta: '4000.00',
        },
      ],
    },
  ],
  payments: [
    {
      id: 1,
      payment_method: 'cash',
      amount: '58000.00',
      cash_received: '100000.00',
      change_amount: '42000.00',
      external_reference: null,
      paid_at: '2026-12-23T10:00:00+00:00',
    },
  ],
  stock_movements: [
    {
      id: 7,
      movement_type: 'SALE_OUT',
      raw_material: { id: 3, name: 'Susu Oat', sku: 'RM-0012' },
      qty_delta: '-20.0000',
      unit_cost: '1000.00',
      reference_movement_id: null,
      created_at: '2026-12-23T10:00:00+00:00',
    },
  ],
  customer_note: 'Tanpa sedotan',
  void: { voided_at: null, voided_by: null, void_reason: null },
  completed_at: '2026-12-23T10:00:00+00:00',
  created_at: '2026-12-23T10:00:00+00:00',
  updated_at: '2026-12-23T10:00:00+00:00',
  ...overrides,
});

const voidError = (): OrderError => ({
  code: 'already_voided',
  message: 'This order has already been voided.',
  status: 409,
});

const mountModal = (props: Record<string, unknown> = {}) =>
  mount(OrderDetailModal, {
    props: {
      isOpen: true,
      order: detail(),
      isLoading: false,
      errorMessage: null,
      isVoiding: false,
      voidError: null,
      voidReplayed: false,
      ...props,
    },
    global: { stubs: { Teleport: true } },
  });

describe('OrderDetailModal', () => {
  it('renders the financials, items and stock trail', () => {
    const text = mountModal().text();

    expect(text).toContain('ORD-OUTLET-01-20261223-0001');
    expect(text).toContain('Latte · Large × 2');
    expect(text).toContain('Milk: Oat');
    expect(text).toContain('Rp 58.000');
    expect(text).toContain('Rp 5.800');
    expect(text).toContain('Rp 20.000');
    expect(text).toContain('SALE_OUT');
    expect(text).toContain('Susu Oat (RM-0012)');
  });

  it('splits the void warning between cash and non-cash portions', () => {
    const wrapper = mountModal({
      order: detail({
        payment_method: 'split',
        cash_paid_total: '30000.00',
        non_cash_direct_paid_total: '50000.00',
        aggregator_paid_total: '0.00',
      }),
    });
    const text = wrapper.text();

    expect(text).toContain('Kembalikan fisik tunai Rp 30.000');
    expect(text).toContain('Non-tunai Rp 50.000');
  });

  it('warns about returning cash when the order shift is still open', () => {
    expect(mountModal().text()).toContain('Kembalikan fisik');

    const closed = mountModal({
      order: detail({ shift_is_open: false }),
    });

    expect(closed.text()).not.toContain('Kembalikan fisik');
  });

  it('requires a valid reason before emitting the void payload', async () => {
    const wrapper = mountModal();
    const button = () =>
      wrapper.findAll('button').find((element) => element.text().includes('Batalkan Pesanan'))!;

    expect(button().attributes('disabled')).toBeDefined();

    await wrapper.find('textarea').setValue('abc');
    expect(button().attributes('disabled')).toBeDefined();

    await wrapper.find('textarea').setValue('Salah input pesanan');
    expect(button().attributes('disabled')).toBeUndefined();

    await button().trigger('click');

    const payload = wrapper.emitted('void')?.[0]?.[0] as {
      expected_version: number;
      reason: string;
      idempotency_key: string;
    };

    expect(payload.expected_version).toBe(3);
    expect(payload.reason).toBe('Salah input pesanan');
    expect(payload.idempotency_key).toMatch(
      /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
    );
  });

  it('shows the void error and the replayed notice', () => {
    const wrapper = mountModal({ voidError: voidError(), voidReplayed: true });
    const text = wrapper.text();

    expect(text).toContain('This order has already been voided.');
    expect(text).toContain('Pesanan ini sudah dibatalkan sebelumnya.');
    expect(text).toContain('replay idempoten');
  });

  it('replaces the void form with the void audit once voided', () => {
    const wrapper = mountModal({
      order: detail({
        status: 'voided',
        version: 4,
        void: {
          voided_at: '2026-12-23T11:00:00+00:00',
          voided_by: 'user-2',
          void_reason: 'Salah input pesanan',
        },
      }),
    });

    expect(wrapper.text()).toContain('Salah input pesanan');
    expect(wrapper.find('textarea').exists()).toBe(false);
  });
});
