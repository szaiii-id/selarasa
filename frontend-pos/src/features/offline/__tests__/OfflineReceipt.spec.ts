import { beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import OfflineReceipt from '../components/OfflineReceipt.vue';
import type { OfflineOutboxOrder } from '../types';

const order = (): OfflineOutboxOrder => ({
  client_order_uuid: '11111111-1111-4111-8111-111111111111',
  offline_ref_number: 'OFF-POS1-20261226-0001',
  cashier_shift_id: 1,
  cashier_user_id: 'cashier',
  channel_id: 1,
  tax_config: {
    tax_rate_percent: '11.00',
    service_charge_rate_percent: '5.00',
    tax_inclusive: false,
    service_charge_taxable: true,
  },
  rounding_mode: 'none',
  device_occurred_at: '2026-12-26T10:00:00.000Z',
  occurred_at: '2026-12-26T10:00:00.000Z',
  catalog_version: 'v1',
  customer_note: null,
  subtotal_amount: '29000.00',
  service_charge_amount: '1450.00',
  item_tax_amount: '3190.00',
  service_charge_tax_amount: '159.50',
  tax_amount: '3349.50',
  rounding_amount: '0.00',
  grand_total: '33799.50',
  items: [
    {
      variant_id: 10,
      quantity: 1,
      product_name: 'Latte',
      variant_name: 'Large',
      sku: 'LAT-L',
      unit_base_price: '25000.00',
      unit_modifiers_total: '4000.00',
      unit_price: '29000.00',
      line_subtotal: '29000.00',
      is_taxable: true,
      is_service_chargeable: true,
      selected_option_ids: [5],
      modifiers: [
        { modifier_option_id: 5, group_name: 'Milk', option_name: 'Oat', price_delta: '4000.00' },
      ],
      notes: null,
    },
  ],
  payments: [
    {
      payment_method: 'cash',
      amount: '33799.50',
      cash_received: '50000.00',
      reference_number: null,
      issuer_label: null,
      card_last4: null,
    },
  ],
  status: 'pending',
  local_seq: 1,
  created_at: '2026-12-26T10:00:00.000Z',
  last_attempt_at: null,
  last_error: null,
  sync_attempts: 0,
  channel_name: 'Dine In',
  channel_code: 'dine_in',
  tax_inclusive: false,
});

beforeEach(() => {
  vi.restoreAllMocks();
});

describe('OfflineReceipt', () => {
  it('shows the offline label, OFF number, items, totals and prints via window.print', async () => {
    const print = vi.spyOn(window, 'print').mockImplementation(() => {});
    const wrapper = mount(OfflineReceipt, {
      props: { isOpen: true, order: order() },
      global: { stubs: { Teleport: true } },
    });

    const text = wrapper.text();
    expect(text).toContain('STRUK OFFLINE — MENUNGGU SINKRONISASI');
    expect(text).toContain('OFF-POS1-20261226-0001');
    expect(text).toContain('Latte · Large × 1');
    expect(text).toContain('Oat');
    expect(text).toContain('Rp 33.799,50');
    expect(text).toContain('Rp 16.200,50');

    await wrapper.find('[data-testid="offline-receipt-print"]').trigger('click');
    expect(print).toHaveBeenCalledTimes(1);

    await wrapper.find('[data-testid="offline-receipt-close"]').trigger('click');
    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});
