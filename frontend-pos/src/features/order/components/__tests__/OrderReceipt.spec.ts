import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import OrderReceipt from '../OrderReceipt.vue';
import type { PosOrder } from '@shared/types/order';

const order = (): PosOrder => ({
  id: 101,
  order_number: 'ORD-OUTLET-01-20261223-0001',
  status: 'completed',
  version: 0,
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  subtotal_amount: '29000.00',
  service_charge_amount: '1450.00',
  item_tax_amount: '3045.00',
  service_charge_tax_amount: '145.00',
  tax_amount: '3190.00',
  tax_inclusive: false,
  rounding_amount: '0.00',
  grand_total: '33640.00',
  payments: [
    {
      id: 1,
      payment_method: 'cash',
      provider: 'manual',
      payment_status: 'captured',
      amount: '33640.00',
      cash_received: '50000.00',
      change_amount: '16360.00',
      external_reference: null,
      reference_number: null,
      issuer_label: null,
      card_last4: null,
    },
  ],
  total_paid: '33640.00',
  items: [
    {
      id: 1,
      product_name: 'Latte',
      variant_name: 'Large',
      sku: 'LAT-L',
      quantity: 1,
      unit_price: '29000.00',
      line_subtotal: '29000.00',
      notes: 'Less ice',
      modifiers: [{ group_name: 'Milk', option_name: 'Oat', price_delta: '4000.00' }],
    },
  ],
  customer_note: 'Tanpa sedotan',
  completed_at: '2026-12-23T10:00:00+00:00',
});

const mountReceipt = () =>
  mount(OrderReceipt, {
    props: { isOpen: true, order: order() },
    global: { stubs: { Teleport: true } },
  });

beforeEach(() => {
  vi.restoreAllMocks();
});

describe('OrderReceipt', () => {
  it('renders the order, modifiers, notes and totals', () => {
    const wrapper = mountReceipt();
    const text = wrapper.text();

    expect(text).toContain('ORD-OUTLET-01-20261223-0001');
    expect(text).toContain('Latte · Large × 1');
    expect(text).toContain('Oat');
    expect(text).toContain('Less ice');
    expect(text).toContain('Rp 33.640');
    expect(text).toContain('Rp 16.360');
    expect(text).toContain('Tanpa sedotan');
  });

  it('prints the receipt and closes with New Order', async () => {
    const print = vi.spyOn(window, 'print').mockImplementation(() => {});
    const wrapper = mountReceipt();

    const buttons = wrapper.findAll('button');
    await buttons.find((button) => button.text().includes('Print Receipt'))!.trigger('click');
    await buttons.find((button) => button.text().includes('New Order'))!.trigger('click');

    expect(print).toHaveBeenCalledTimes(1);
    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});
