import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { diningApi } from '../../api/diningApi';
import { useDiningStore } from '../diningStore';
import type { OpenBill } from '@shared/types/dining';

vi.mock('../../api/diningApi', () => ({
  diningApi: {
    areas: vi.fn(),
    bills: vi.fn(),
    show: vi.fn(),
    open: vi.fn(),
    addItem: vi.fn(),
    updateItem: vi.fn(),
    removeItem: vi.fn(),
    fire: vi.fn(),
    voidItem: vi.fn(),
    moveTable: vi.fn(),
    moveGroup: vi.fn(),
    merge: vi.fn(),
    printProforma: vi.fn(),
    split: vi.fn(),
    equalSplit: vi.fn(),
    cancel: vi.fn(),
    quote: vi.fn(),
    settle: vi.fn(),
  },
}));

const bill = (overrides: Record<string, unknown> = {}): Record<string, unknown> => ({
  id: 12,
  bill_number: 'BILL-OUTLET-01-20261223-0001',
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
  channel_rates: {},
  running_subtotal: '25000.00',
  proforma: { printed_at: null, print_count: 0, needs_reprint: false },
  items: [],
  events: [],
  opened_at: '2026-12-23T10:00:00+00:00',
  settled_at: null,
  cancelled_at: null,
  ...overrides,
});

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useDiningStore (POS)', () => {
  it('opens a bill and refreshes the table grid', async () => {
    vi.mocked(diningApi.open).mockResolvedValue({ data: { data: bill() } } as never);
    vi.mocked(diningApi.areas).mockResolvedValue({ data: { data: [] } } as never);

    const store = useDiningStore();
    const success = await store.openBill({ channel_id: 1, dining_table_id: 1 });

    expect(success).toBe(true);
    expect(store.activeBill?.bill_number).toBe('BILL-OUTLET-01-20261223-0001');
    expect(diningApi.areas).toHaveBeenCalled();
  });

  it('sends the current bill version when adding an item', async () => {
    vi.mocked(diningApi.addItem).mockResolvedValue({ data: {} } as never);
    vi.mocked(diningApi.show).mockResolvedValue({ data: { data: bill() } } as never);

    const store = useDiningStore();
    store.activeBill = bill() as unknown as OpenBill;

    expect(await store.addItem(10, [5], 2, 'Less ice')).toBe(true);
    expect(diningApi.addItem).toHaveBeenCalledWith(12, {
      expected_version: 3,
      variant_id: 10,
      quantity: 2,
      selected_option_ids: [5],
      notes: 'Less ice',
    });
  });

  it('stores the new KOT after firing', async () => {
    vi.mocked(diningApi.fire).mockResolvedValue({
      data: { data: { kot_ticket: { bill_number: 'BILL-1', round_no: 2, items: [] } } },
    } as never);
    vi.mocked(diningApi.show).mockResolvedValue({ data: { data: bill() } } as never);

    const store = useDiningStore();
    store.activeBill = bill() as unknown as OpenBill;

    expect(await store.fire()).toBe(true);
    expect(store.lastKot?.round_no).toBe(2);
  });

  it('maps settle errors to the shared order error shape', async () => {
    vi.mocked(diningApi.settle).mockRejectedValue({
      response: { status: 409, data: { code: 'open_bill_not_open', message: 'Bill sudah ditutup.' } },
    });

    const store = useDiningStore();
    store.activeBill = bill() as unknown as OpenBill;

    const order = await store.settle(12, [{ payment_method: 'cash', amount: '25000.00', cash_received: '30000.00' }], '25000.00', 'none', 'key');

    expect(order).toBeNull();
    expect(store.error?.code).toBe('open_bill_not_open');
  });

  it('splits fired items and refreshes the group summaries', async () => {
    const source = bill({
      version: 4,
      is_split_group: true,
      active_siblings_count: 1,
      sibling_bills: [
        {
          id: 13,
          bill_number: 'BILL-02',
          status: 'open',
          bill_printed_at: null,
          running_subtotal: '10000.00',
        },
      ],
    });
    const child = bill({ id: 13, bill_number: 'BILL-02', is_split_group: true, active_siblings_count: 1 });
    vi.mocked(diningApi.split).mockResolvedValue({
      data: { data: { source_bill: source, child_bill: child } },
    } as never);
    vi.mocked(diningApi.areas).mockResolvedValue({ data: { data: [] } } as never);
    vi.mocked(diningApi.bills).mockResolvedValue({ data: { data: [source, child] } } as never);

    const store = useDiningStore();
    store.activeBill = bill() as unknown as OpenBill;

    const success = await store.splitBill([2, 3], '  Pisah pembayaran  ', { username: 'manager', pin: '123456' });

    expect(success).toBe(true);
    expect(diningApi.split).toHaveBeenCalledWith(
      12,
      {
        expected_version: 3,
        item_ids: [2, 3],
        reason: 'Pisah pembayaran',
        approval_username: 'manager',
        approval_pin: '123456',
      },
      expect.any(String),
    );
    expect(store.activeBill?.version).toBe(4);
    expect(store.activeBill?.sibling_bills[0]?.id).toBe(13);
    expect(diningApi.areas).toHaveBeenCalled();
    expect(diningApi.bills).toHaveBeenCalled();
  });

  it('sends a null reason for an empty unprinted split reason', async () => {
    vi.mocked(diningApi.split).mockResolvedValue({
      data: { data: { source_bill: bill(), child_bill: bill({ id: 13 }) } },
    } as never);
    vi.mocked(diningApi.areas).mockResolvedValue({ data: { data: [] } } as never);
    vi.mocked(diningApi.bills).mockResolvedValue({ data: { data: [] } } as never);

    const store = useDiningStore();
    store.activeBill = bill() as unknown as OpenBill;

    expect(await store.splitBill([2], '   ')).toBe(true);
    expect(diningApi.split).toHaveBeenCalledWith(
      12,
      expect.objectContaining({ reason: null, approval_username: null, approval_pin: null }),
      expect.any(String),
    );
  });

  it('maps split conflicts to Indonesian cashier messages', async () => {
    vi.mocked(diningApi.split).mockRejectedValue({
      response: {
        status: 409,
        data: { code: 'split_leaves_no_fired_item', message: 'The source bill must keep at least one fired item.' },
      },
    });

    const store = useDiningStore();
    store.activeBill = bill() as unknown as OpenBill;

    expect(await store.splitBill([2], '')).toBe(false);
    expect(store.error?.code).toBe('split_leaves_no_fired_item');
    expect(store.error?.message).toBe('Tagihan sumber harus menyisakan minimal satu item fired.');
  });

  it('sends partial-qty split specs when a item moves only part of its quantity', async () => {
    const source = bill({ version: 4 });
    const child = bill({ id: 13, bill_number: 'BILL-02' });
    vi.mocked(diningApi.split).mockResolvedValue({
      data: { data: { source_bill: source, child_bill: child } },
    } as never);
    vi.mocked(diningApi.areas).mockResolvedValue({ data: { data: [] } } as never);
    vi.mocked(diningApi.bills).mockResolvedValue({ data: { data: [source, child] } } as never);

    const store = useDiningStore();
    store.activeBill = bill() as unknown as OpenBill;

    expect(await store.splitBill([{ open_bill_item_id: 7, qty: 1 }, 8], '  ')).toBe(true);
    expect(diningApi.split).toHaveBeenCalledWith(
      12,
      {
        expected_version: 3,
        items: [{ open_bill_item_id: 7, qty: 1 }, { open_bill_item_id: 8 }],
        reason: null,
        approval_username: null,
        approval_pin: null,
      },
      expect.any(String),
    );
  });

  it('equal-splits a bill, selects the first share and refreshes summaries', async () => {
    const parent = bill({ status: 'split', version: 4, is_equal_split_parent: true, equal_split_count: 3 });
    const share = bill({
      id: 13,
      bill_number: 'BILL-02',
      is_equal_split_share: true,
      equal_split_parent_bill_id: 12,
      equal_split_index: 1,
      equal_split_count: 3,
      running_subtotal: '8333.33',
    });
    vi.mocked(diningApi.equalSplit).mockResolvedValue({
      data: { data: { source_bill: parent, parent_bill: parent, share_bills: [share] } },
    } as never);
    vi.mocked(diningApi.areas).mockResolvedValue({ data: { data: [] } } as never);
    vi.mocked(diningApi.bills).mockResolvedValue({ data: { data: [share] } } as never);

    const store = useDiningStore();
    store.activeBill = bill() as unknown as OpenBill;

    expect(await store.equalSplit(3, '  Bagi rata tamu  ', { username: 'manager', pin: '123456' })).toBe(true);
    expect(diningApi.equalSplit).toHaveBeenCalledWith(
      12,
      {
        expected_version: 3,
        parts: 3,
        reason: 'Bagi rata tamu',
        approval_username: 'manager',
        approval_pin: '123456',
      },
      expect.any(String),
    );
    expect(store.activeBill?.id).toBe(13);
    expect(store.activeBill?.equal_split_index).toBe(1);
    expect(diningApi.areas).toHaveBeenCalled();
    expect(diningApi.bills).toHaveBeenCalled();
  });

  it('moves a split group with group and bill versions', async () => {
    const moved = bill({ version: 4, split_group_version: 5, is_split_group: true, active_siblings_count: 1 });
    vi.mocked(diningApi.moveGroup).mockResolvedValue({ data: { data: moved } } as never);
    vi.mocked(diningApi.areas).mockResolvedValue({ data: { data: [] } } as never);
    vi.mocked(diningApi.bills).mockResolvedValue({ data: { data: [moved] } } as never);

    const store = useDiningStore();
    store.activeBill = bill({ split_group_version: 4, is_split_group: true }) as unknown as OpenBill;

    expect(await store.moveGroup(2)).toBe(true);
    expect(diningApi.moveGroup).toHaveBeenCalledWith(
      12,
      {
        expected_group_version: 4,
        expected_bill_version: 3,
        target_dining_table_id: 2,
      },
      expect.any(String),
    );
    expect(store.activeBill?.version).toBe(4);
    expect(store.activeBill?.split_group_version).toBe(5);
  });

  it('maps equal-split conflicts to Indonesian cashier messages', async () => {
    vi.mocked(diningApi.equalSplit).mockRejectedValue({
      response: {
        status: 409,
        data: { code: 'cannot_modify_equal_split_share', message: 'Equal split shares cannot be modified.' },
      },
    });

    const store = useDiningStore();
    store.activeBill = bill({ is_equal_split_share: true }) as unknown as OpenBill;

    expect(await store.equalSplit(2, '')).toBe(false);
    expect(store.error?.code).toBe('cannot_modify_equal_split_share');
    expect(store.error?.message).toBe(
      'Bagian bagi rata tidak dapat ditambah, di-void, digabung, atau dipisah lagi.',
    );
  });

  it('maps an open bill quote into the checkout drawer quote', async () => {
    vi.mocked(diningApi.quote).mockResolvedValue({
      data: {
        data: {
          bill_id: 12,
          bill_number: 'BILL-1',
          subtotal_amount: '25000.00',
          service_charge_amount: '0.00',
          item_tax_amount: '0.00',
          service_charge_tax_amount: '0.00',
          tax_amount: '0.00',
          rounding_amount: '0.00',
          grand_total: '25000.00',
          payment_policy: {
            cash_rounding_mode: 'nearest_100',
            enabled_payment_methods: ['cash', 'qris'],
            require_reference_for_edc: false,
            require_reference_for_transfer: false,
            max_split_payments: 4,
          },
          items: [],
        },
      },
    } as never);

    const store = useDiningStore();
    await store.loadQuote(12);

    expect(store.drawerQuote?.grand_total).toBe('25000.00');
    expect(store.drawerQuote?.channel.type).toBe('direct');
  });
});
