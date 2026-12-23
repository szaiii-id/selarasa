import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { diningApi } from '../../api/diningApi';
import { useDiningStore } from '../diningStore';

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
    merge: vi.fn(),
    printProforma: vi.fn(),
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
    store.activeBill = bill() as never;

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
    store.activeBill = bill() as never;

    expect(await store.fire()).toBe(true);
    expect(store.lastKot?.round_no).toBe(2);
  });

  it('maps settle errors to the shared order error shape', async () => {
    vi.mocked(diningApi.settle).mockRejectedValue({
      response: { status: 409, data: { code: 'open_bill_not_open', message: 'Bill sudah ditutup.' } },
    });

    const store = useDiningStore();
    store.activeBill = bill() as never;

    const order = await store.settle(12, [{ payment_method: 'cash', amount: '25000.00', cash_received: '30000.00' }], '25000.00', 'none', 'key');

    expect(order).toBeNull();
    expect(store.error?.code).toBe('open_bill_not_open');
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
