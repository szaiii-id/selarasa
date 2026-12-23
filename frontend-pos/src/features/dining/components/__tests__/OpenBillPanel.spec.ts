// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createTestingPinia } from '@pinia/testing';
import OpenBillPanel from '../OpenBillPanel.vue';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import { useCatalogStore } from '@/features/cashier/stores/catalogStore';
import type { OpenBill } from '@shared/types/dining';

const makeBill = (overrides: Partial<OpenBill> = {}): OpenBill => ({
  id: 12,
  bill_number: 'BILL-01',
  status: 'open',
  version: 3,
  current_round_no: 1,
  guest_label: null,
  dining_table: { id: 1, code: 'A01', name: 'Meja A01' },
  channel: { id: 1, code: 'dine_in', name: 'Dine In', type: 'direct' },
  channel_rates: { tax_percent: '10.00', service_charge_percent: '5.00', commission_percent: '0.00', tax_inclusive: false, service_charge_taxable: true },
  running_subtotal: '25000.00',
  proforma: { printed_at: null, print_count: 0, needs_reprint: false },
  items: [],
  events: [],
  opened_at: '2026-12-23T10:00:00+00:00',
  settled_at: null,
  cancelled_at: null,
  ...overrides,
});

const draftItem = { id: 1, origin_bill_id: 12, origin_bill_number: null, product_name: 'Nasi Goreng', variant_name: 'Reg', sku: 'NG-1', quantity: 1, unit_price: '25000.00', modifiers_unit_total: '0.00', line_subtotal: '25000.00', notes: null, status: 'draft' as const, round_no: null, fired_at: null, voided_at: null, void_reason: null, modifiers: [] };
const firedItem = { ...draftItem, id: 2, status: 'fired' as const, round_no: 1, fired_at: '2026-12-23T10:05:00+00:00' };

const mountPanel = (bill: OpenBill, opts: { isSubmitting?: boolean; error?: { code: string; message: string } | null } = {}) =>
  mount(OpenBillPanel, {
    props: { bill, tables: [], bills: [] },
    global: {
      plugins: [
        createTestingPinia({
          createSpy: vi.fn,
          initialState: {
            dining: { activeBill: bill, isSubmitting: opts.isSubmitting ?? false, error: opts.error ?? null },
            catalog: { products: [], channels: [], categories: [], activeChannelId: 1 },
          },
        }),
      ],
      stubs: { Teleport: true },
    },
  });

beforeEach(() => {
  vi.clearAllMocks();
});

describe('OpenBillPanel (POS)', () => {
  it('disables proforma, merge and settle while draft items exist', async () => {
    const bill = makeBill({ items: [draftItem] });
    const wrapper = mountPanel(bill);
    await flushPromises();

    expect(wrapper.find('[data-testid="print-proforma"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="merge-submit"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="settle-submit"]').attributes('disabled')).toBeDefined();
  });

  it('enables proforma, merge and settle when only fired items remain', async () => {
    const bill = makeBill({ items: [firedItem] });
    const wrapper = mountPanel(bill);
    await flushPromises();

    expect(wrapper.find('[data-testid="print-proforma"]').attributes('disabled')).toBeUndefined();
    expect(wrapper.find('[data-testid="merge-submit"]').attributes('disabled')).toBeUndefined();
    expect(wrapper.find('[data-testid="settle-submit"]').attributes('disabled')).toBeUndefined();
  });

  it('renders the dining error message for 409 table_occupied', async () => {
    const bill = makeBill({ items: [firedItem] });
    const wrapper = mountPanel(bill, { error: { code: 'table_occupied', message: 'Meja sudah terisi.' } });
    await flushPromises();

    expect(wrapper.find('[data-testid="dining-error"]').text()).toContain('Meja sudah terisi.');
  });

  it('renders the dining error message for insufficient_available_stock', async () => {
    const bill = makeBill({ items: [firedItem] });
    const wrapper = mountPanel(bill, { error: { code: 'insufficient_available_stock', message: 'Stok tidak cukup.' } });
    await flushPromises();

    expect(wrapper.find('[data-testid="dining-error"]').text()).toContain('Stok tidak cukup.');
  });

  it('renders the dining error message for shift_overtime_locked', async () => {
    const bill = makeBill({ items: [draftItem] });
    const wrapper = mountPanel(bill, { error: { code: 'shift_overtime_locked', message: 'Shift overtime.' } });
    await flushPromises();

    expect(wrapper.find('[data-testid="dining-error"]').text()).toContain('Shift overtime.');
  });

  it('opens the void dialog and submits with approval credentials', async () => {
    const bill = makeBill({ items: [firedItem] });
    const wrapper = mountPanel(bill);
    await flushPromises();

    const store = useDiningStore();
    vi.mocked(store.voidItem).mockResolvedValue({} as never);

    await wrapper.find('[data-testid="void-item-trigger"]').trigger('click');
    await wrapper.find('input[placeholder="Alasan void (5–255)"]').setValue('Salah input');
    await wrapper.find('input[placeholder="Username supervisor"]').setValue('manager');
    await wrapper.find('input[placeholder="PIN"]').setValue('123456');
    await wrapper.find('[data-testid="void-confirm"]').trigger('click');
    await flushPromises();

    expect(store.voidItem).toHaveBeenCalledWith(
      firedItem.id,
      'Salah input',
      { username: 'manager', pin: '123456' },
    );
  });

  it('shows approval inputs in cancel dialog', async () => {
    const bill = makeBill({ items: [firedItem] });
    const wrapper = mountPanel(bill);
    await flushPromises();

    await wrapper.find('[data-testid="cancel-bill-trigger"]').trigger('click');
    expect(wrapper.text()).toContain('Pembatalan bill wajib alasan');
    expect(wrapper.find('input[placeholder="Username supervisor"]').exists()).toBe(true);
  });

  it('move table section renders available target selector', async () => {
    const bill = makeBill({ items: [firedItem] });
    const wrapper = mount(OpenBillPanel, {
      props: { bill, tables: [{ id: 2, code: 'A02', name: 'Meja A02', capacity: 4, status: 'available' }], bills: [] },
      global: {
        plugins: [
          createTestingPinia({
            createSpy: vi.fn,
            initialState: {
              dining: { activeBill: bill, isSubmitting: false, error: null },
              catalog: { products: [], channels: [], categories: [], activeChannelId: 1 },
            },
          }),
        ],
        stubs: { Teleport: true },
      },
    });
    await flushPromises();

    const select = wrapper.find('select');
    expect(select.text()).toContain('Meja A02');
    expect(wrapper.find('[data-testid="move-submit"]').exists()).toBe(true);
  });
});
