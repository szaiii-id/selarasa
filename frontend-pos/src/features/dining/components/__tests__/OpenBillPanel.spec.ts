// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createTestingPinia } from '@pinia/testing';
import OpenBillPanel from '../OpenBillPanel.vue';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import type { OpenBill } from '@shared/types/dining';

const makeBill = (overrides: Partial<OpenBill> = {}): OpenBill => ({
  id: 12,
  bill_number: 'BILL-01',
  status: 'open',
  version: 3,
  current_round_no: 1,
  guest_label: null,
  split_group_id: 1,
  is_split_group: false,
  active_siblings_count: 0,
  sibling_bills: [],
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
      props: {
        bill,
        tables: [
          {
            id: 2,
            code: 'A02',
            name: 'Meja A02',
            capacity: 4,
            status: 'available',
            active_bill_id: null,
            guest_label: null,
            running_subtotal: '0.00',
            opened_at: null,
            active_bills_count: 0,
            has_split_bills: false,
            active_bills: [],
          },
        ],
        bills: [],
      },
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
    expect(wrapper.find('[data-testid="move-submit"]').attributes('disabled')).toBeUndefined();
  });

  it('shows the QRIS blocker, disables mutations, and resumes the payment intent', async () => {
    const bill = makeBill({
      items: [firedItem],
      payment_intent: {
        uuid: '11111111-1111-4111-8111-111111111111',
        status: 'pending',
        amount: '25000.00',
        captured_amount: null,
        expires_at: new Date().toISOString(),
        unsettled_reason: null,
      },
    });
    const wrapper = mountPanel(bill);
    await flushPromises();

    expect(wrapper.find('[data-testid="payment-intent-blocker"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="payment-intent-status"]').text()).toBe('pending');
    expect(wrapper.find('[data-testid="settle-submit"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="print-proforma"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="cancel-bill-trigger"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="split-mode-toggle"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="merge-submit"]').attributes('disabled')).toBeDefined();

    await wrapper.find('[data-testid="resume-qris-intent"]').trigger('click');
    expect(wrapper.emitted('settle')?.[0]).toEqual([bill.id]);
  });

  it('shows the explicit captured_unsettled warning on the Open Bill blocker', async () => {
    const bill = makeBill({
      items: [firedItem],
      payment_intent: {
        uuid: '11111111-1111-4111-8111-111111111111',
        status: 'captured_unsettled',
        amount: '25000.00',
        captured_amount: '24000.00',
        expires_at: new Date().toISOString(),
        unsettled_reason: 'amount_mismatch',
      },
    });
    const wrapper = mountPanel(bill);
    await flushPromises();

    expect(wrapper.find('[data-testid="payment-intent-blocker"]').text()).toContain(
      'Uang diterima — perlu tindak lanjut Back Office, jangan minta bayar ulang.',
    );
    expect(wrapper.find('[data-testid="payment-intent-status"]').text()).toBe('captured_unsettled');
  });

  it('selects fired items for split and blocks emptying the source bill', async () => {
    const secondFired = { ...firedItem, id: 3, product_name: 'Es Teh', line_subtotal: '10000.00' };
    const wrapper = mountPanel(makeBill({ items: [firedItem, secondFired] }));
    await flushPromises();

    await wrapper.find('[data-testid="split-mode-toggle"]').trigger('click');
    const checkboxes = wrapper.findAll('[data-testid="split-item-checkbox"]');
    expect(checkboxes).toHaveLength(2);

    await checkboxes[0]!.setValue(true);
    await flushPromises();
    expect(wrapper.find('[data-testid="split-selected-total"]').text()).toContain('Rp 25.000');
    expect(wrapper.find('[data-testid="split-bill-trigger"]').attributes('disabled')).toBeUndefined();

    await checkboxes[1]!.setValue(true);
    await flushPromises();
    expect(wrapper.find('[data-testid="split-selected-total"]').text()).toContain('Rp 35.000');
    expect(wrapper.find('[data-testid="split-bill-trigger"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="split-empty-warning"]').exists()).toBe(true);
  });

  it('disables split while draft items exist', async () => {
    const secondFired = { ...firedItem, id: 3, product_name: 'Es Teh', line_subtotal: '10000.00' };
    const wrapper = mountPanel(makeBill({ items: [draftItem, firedItem, secondFired] }));
    await flushPromises();

    await wrapper.find('[data-testid="split-mode-toggle"]').trigger('click');
    await wrapper.findAll('[data-testid="split-item-checkbox"]')[0]!.setValue(true);
    await flushPromises();

    expect(wrapper.find('[data-testid="split-draft-warning"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="split-bill-trigger"]').attributes('disabled')).toBeDefined();
  });

  it('submits a split with an optional reason for an unprinted bill', async () => {
    const secondFired = { ...firedItem, id: 3, product_name: 'Es Teh', line_subtotal: '10000.00' };
    const wrapper = mountPanel(makeBill({ items: [firedItem, secondFired] }));
    await flushPromises();

    const store = useDiningStore();
    vi.mocked(store.splitBill).mockResolvedValue(true);

    await wrapper.find('[data-testid="split-mode-toggle"]').trigger('click');
    await wrapper.findAll('[data-testid="split-item-checkbox"]')[0]!.setValue(true);
    await flushPromises();
    await wrapper.find('[data-testid="split-bill-trigger"]').trigger('click');

    expect(wrapper.find('[data-testid="split-dialog"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="split-selected-items"]').text()).toContain('Nasi Goreng');
    expect(wrapper.find('[data-testid="split-approval-username"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="split-confirm"]').attributes('disabled')).toBeUndefined();

    await wrapper.find('[data-testid="split-confirm"]').trigger('click');
    await flushPromises();

    expect(store.splitBill).toHaveBeenCalledWith([firedItem.id], '', undefined);
    expect(wrapper.find('[data-testid="split-dialog"]').exists()).toBe(false);
  });

  it('requires a 5-character reason and forwards supervisor credentials for a printed bill', async () => {
    const secondFired = { ...firedItem, id: 3, product_name: 'Es Teh', line_subtotal: '10000.00' };
    const printedBill = makeBill({
      items: [firedItem, secondFired],
      proforma: { printed_at: '2026-12-23T10:10:00+00:00', print_count: 1, needs_reprint: false },
    });
    const wrapper = mountPanel(printedBill);
    await flushPromises();

    const store = useDiningStore();
    vi.mocked(store.splitBill).mockResolvedValue(true);

    await wrapper.find('[data-testid="split-mode-toggle"]').trigger('click');
    await wrapper.findAll('[data-testid="split-item-checkbox"]')[0]!.setValue(true);
    await flushPromises();
    await wrapper.find('[data-testid="split-bill-trigger"]').trigger('click');

    expect(wrapper.find('[data-testid="split-approval-username"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="split-confirm"]').attributes('disabled')).toBeDefined();

    await wrapper.find('[data-testid="split-reason"]').setValue('Sala');
    expect(wrapper.find('[data-testid="split-confirm"]').attributes('disabled')).toBeDefined();

    await wrapper.find('[data-testid="split-reason"]').setValue('Pisah pembayaran');
    await wrapper.find('[data-testid="split-approval-username"]').setValue('manager');
    await wrapper.find('[data-testid="split-approval-pin"]').setValue('123456');
    expect(wrapper.find('[data-testid="split-confirm"]').attributes('disabled')).toBeUndefined();

    await wrapper.find('[data-testid="split-confirm"]').trigger('click');
    await flushPromises();

    expect(store.splitBill).toHaveBeenCalledWith(
      [firedItem.id],
      'Pisah pembayaran',
      { username: 'manager', pin: '123456' },
    );
  });

  it('shows a Qty Split stepper for quantity > 1 and submits only the chosen quantity', async () => {
    const qtyThree = { ...firedItem, id: 5, quantity: 3, line_subtotal: '75000.00' };
    const wrapper = mountPanel(makeBill({ items: [qtyThree] }));
    await flushPromises();

    const store = useDiningStore();
    vi.mocked(store.splitBill).mockResolvedValue(true);

    await wrapper.find('[data-testid="split-mode-toggle"]').trigger('click');
    expect(wrapper.find('[data-testid="split-qty-stepper"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="split-qty-value"]').text()).toBe('1');

    await wrapper.find('[data-testid="split-item-checkbox"]').setValue(true);
    await flushPromises();
    expect(wrapper.find('[data-testid="split-selected-total"]').text()).toContain('Rp 25.000');
    expect(wrapper.find('[data-testid="split-bill-trigger"]').attributes('disabled')).toBeUndefined();

    await wrapper.find('[data-testid="split-qty-increment"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="split-qty-value"]').text()).toBe('2');
    expect(wrapper.find('[data-testid="split-selected-total"]').text()).toContain('Rp 50.000');

    await wrapper.find('[data-testid="split-qty-increment"]').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="split-qty-value"]').text()).toBe('3');
    expect(wrapper.find('[data-testid="split-bill-trigger"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="split-empty-warning"]').exists()).toBe(true);

    await wrapper.find('[data-testid="split-qty-decrement"]').trigger('click');
    await flushPromises();
    await wrapper.find('[data-testid="split-bill-trigger"]').trigger('click');
    expect(wrapper.find('[data-testid="split-selected-items"]').text()).toContain('2× Nasi Goreng');
    expect(wrapper.find('[data-testid="split-dialog-total"]').text()).toContain('Rp 50.000');
    await wrapper.find('[data-testid="split-confirm"]').trigger('click');
    await flushPromises();

    expect(store.splitBill).toHaveBeenCalledWith(
      [{ open_bill_item_id: qtyThree.id, qty: 2 }],
      '',
      undefined,
    );
  });

  it('opens Bagi Rata, previews exact shares and submits parts with reason and PIN for printed bills', async () => {
    const firedTwo = { ...firedItem, id: 2 };
    const printed = makeBill({
      items: [firedTwo],
      proforma: { printed_at: '2026-12-23T10:10:00+00:00', print_count: 1, needs_reprint: false },
    });
    const wrapper = mountPanel(printed);
    await flushPromises();

    const store = useDiningStore();
    vi.mocked(store.loadQuote).mockResolvedValue(true);
    vi.mocked(store.equalSplit).mockResolvedValue(true);
    store.quote = {
      bill_id: printed.id,
      bill_number: printed.bill_number,
      subtotal_amount: '25000.00',
      service_charge_amount: '1500.00',
      item_tax_amount: '2500.00',
      service_charge_tax_amount: '150.00',
      tax_amount: '2650.00',
      rounding_amount: '0.00',
      grand_total: '29150.00',
      payment_policy: {
        cash_rounding_mode: 'none',
        enabled_payment_methods: ['cash'],
        require_reference_for_edc: false,
        require_reference_for_transfer: false,
        max_split_payments: 4,
      },
      items: [],
    };

    await wrapper.find('[data-testid="equal-split-open"]').trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-testid="equal-split-dialog"]').exists()).toBe(true);
    expect(store.loadQuote).toHaveBeenCalledWith(printed.id);
    expect(wrapper.find('[data-testid="equal-split-total"]').text()).toContain('Rp 29.150');
    expect(wrapper.findAll('[data-testid="equal-split-preview-share"]')).toHaveLength(2);
    expect(wrapper.find('[data-testid="equal-split-preview"]').text()).toContain('Rp 14.575');

    await wrapper.find('[data-testid="equal-split-parts"]').setValue('3');
    await flushPromises();
    const previewTexts = wrapper.findAll('[data-testid="equal-split-preview-share"]').map((node) => node.text());
    expect(previewTexts).toHaveLength(3);
    expect(previewTexts[0]).toContain('Rp 9.716,66');
    expect(previewTexts[1]).toContain('Rp 9.716,67');
    expect(previewTexts[2]).toContain('Rp 9.716,67');

    const confirm = wrapper.find('[data-testid="equal-split-confirm"]');
    expect(confirm.attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="equal-split-approval-username"]').exists()).toBe(true);

    await wrapper.find('[data-testid="equal-split-reason"]').setValue('Sala');
    expect(confirm.attributes('disabled')).toBeDefined();
    await wrapper.find('[data-testid="equal-split-reason"]').setValue('Bagi rata tamu');
    expect(confirm.attributes('disabled')).toBeUndefined();

    await wrapper.find('[data-testid="equal-split-approval-username"]').setValue('manager');
    await wrapper.find('[data-testid="equal-split-approval-pin"]').setValue('123456');
    await confirm.trigger('click');
    await flushPromises();

    expect(store.equalSplit).toHaveBeenCalledWith(3, 'Bagi rata tamu', { username: 'manager', pin: '123456' });
    expect(wrapper.find('[data-testid="equal-split-dialog"]').exists()).toBe(false);
  });

  it('renders equal-split share view read-only and keeps group move plus settle', async () => {
    const share = makeBill({
      status: 'split',
      is_equal_split_share: true,
      equal_split_parent_bill_id: 1,
      equal_split_index: 2,
      equal_split_count: 3,
      equal_split_allocated_subtotal: '8333.33',
      equal_split_allocated_service_charge: '500.00',
      equal_split_allocated_item_tax: '833.33',
      equal_split_allocated_service_charge_tax: '50.00',
      equal_split_allocated_tax: '883.33',
      equal_split_allocated_rounding: '0.00',
      equal_split_allocated_grand_total: '9716.66',
      running_subtotal: '8333.33',
      items: [],
      is_split_group: true,
      active_siblings_count: 2,
      sibling_bills: [
        {
          id: 13,
          bill_number: 'BILL-02',
          status: 'open',
          bill_printed_at: null,
          running_subtotal: '8333.33',
          equal_split_index: 1,
          equal_split_count: 3,
          is_equal_split_share: true,
        },
      ],
    });
    const wrapper = mountPanel(share);
    await flushPromises();

    expect(wrapper.find('[data-testid="equal-split-share-view"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="equal-split-share-view"]').text()).toContain('Bagian 2 dari 3');
    expect(wrapper.find('[data-testid="equal-split-share-grand-total"]').text()).toContain('Rp 9.716,66');
    expect(wrapper.find('[data-testid="equal-split-share-badge"]').text()).toBe('Bagian 2/3');
    expect(wrapper.find('[data-testid="split-mode-toggle"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="equal-split-open"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="void-item-trigger"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="merge-submit"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="move-submit"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="move-group-submit"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="move-group-submit"]').attributes('disabled')).toBeUndefined();
    expect(wrapper.find('[data-testid="settle-submit"]').attributes('disabled')).toBeUndefined();
    expect(wrapper.find('[data-testid="split-group-badge"]').text()).toContain('Bagi Rata · 3 bagian');
  });

  it('shows the group badge, switches to a sibling bill and disables move table', async () => {
    const bill = makeBill({
      items: [firedItem],
      is_split_group: true,
      active_siblings_count: 1,
      sibling_bills: [
        {
          id: 13,
          bill_number: 'BILL-02',
          status: 'open',
          bill_printed_at: null,
          running_subtotal: '12000.00',
        },
      ],
    });
    const wrapper = mountPanel(bill);
    await flushPromises();

    const store = useDiningStore();
    vi.mocked(store.loadBill).mockResolvedValue(true);

    expect(wrapper.find('[data-testid="split-group-badge"]').text()).toContain('Grup 2 tagihan');
    expect(wrapper.find('[data-testid="move-submit"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-testid="move-disabled-reason"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="move-group-submit"]').attributes('disabled')).toBeUndefined();

    vi.mocked(store.moveGroup).mockResolvedValue(true);
    await wrapper.find('[data-testid="move-group-submit"]').trigger('click');
    await flushPromises();
    expect(store.moveGroup).toHaveBeenCalledWith(null);

    const siblingTab = wrapper
      .findAll('[data-testid="sibling-bill-tab"]')
      .find((tab) => tab.attributes('data-bill-id') === '13');

    await siblingTab!.trigger('click');
    await flushPromises();

    expect(store.loadBill).toHaveBeenCalledWith(13);
  });
});
