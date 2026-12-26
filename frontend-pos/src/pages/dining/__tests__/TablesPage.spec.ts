// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createTestingPinia } from '@pinia/testing';
import TablesPage from '../TablesPage.vue';
import { useDiningStore } from '@/features/dining/stores/diningStore';
import type { DiningAreaWithTables, DiningTableSummary } from '@shared/types/dining';

const { pushMock } = vi.hoisted(() => ({ pushMock: vi.fn() }));

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: pushMock }),
}));

const makeTable = (overrides: Partial<DiningTableSummary> = {}): DiningTableSummary => ({
  id: 1,
  code: 'A01',
  name: 'Meja A01',
  capacity: 4,
  status: 'available',
  active_bill_id: null,
  guest_label: null,
  running_subtotal: '0.00',
  opened_at: null,
  active_bills_count: 0,
  has_split_bills: false,
  active_bills: [],
  ...overrides,
});

const splitTable = (): DiningTableSummary =>
  makeTable({
    status: 'bill_printed',
    active_bill_id: 12,
    guest_label: 'Tamu Split',
    running_subtotal: '50000.00',
    opened_at: '2026-12-25T10:00:00+00:00',
    active_bills_count: 2,
    has_split_bills: true,
    active_bills: [
      {
        id: 12,
        bill_number: 'BILL-OUTLET-01-0001',
        status: 'open',
        bill_printed_at: null,
        running_subtotal: '25000.00',
      },
      {
        id: 13,
        bill_number: 'BILL-OUTLET-01-0002',
        status: 'open',
        bill_printed_at: '2026-12-25T10:05:00+00:00',
        running_subtotal: '25000.00',
      },
    ],
  });

const mountPage = async (tables: DiningTableSummary[]) => {
  const areas: DiningAreaWithTables[] = [{ id: 1, name: 'Indoor', tables }];
  const pinia = createTestingPinia({
    createSpy: vi.fn,
    initialState: {
      dining: { areas, bills: [], activeBill: null, isSubmitting: false, error: null },
      catalog: {
        channels: [{ id: 1, code: 'dine_in', name: 'Dine In', is_default: true }],
        products: [],
        categories: [],
        activeChannelId: 1,
      },
    },
  });
  const wrapper = mount(TablesPage, {
    global: {
      plugins: [pinia],
      stubs: { Teleport: true },
    },
  });
  await flushPromises();

  return { wrapper, store: useDiningStore(pinia) };
};

beforeEach(() => {
  vi.clearAllMocks();
});

describe('TablesPage (POS split bill)', () => {
  it('shows group total, split count badge and printed badge on the table card', async () => {
    const { wrapper } = await mountPage([splitTable()]);

    expect(wrapper.text()).toContain('Rp 50.000');
    expect(wrapper.find('[data-testid="table-split-badge"]').text()).toContain('Split · 2 tagihan');
    expect(wrapper.find('[data-testid="table-printed-badge"]').text()).toContain('Perlu Cetak Ulang');
    expect(wrapper.find('[data-table-code="A01"]').attributes('data-table-status')).toBe('bill_printed');
  });

  it('opens a bill picker for a table with multiple active bills and loads the chosen bill', async () => {
    const { wrapper, store } = await mountPage([splitTable()]);
    vi.mocked(store.loadBill).mockResolvedValue(true);

    await wrapper.find('[data-table-code="A01"]').trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-testid="table-bill-picker"]').exists()).toBe(true);
    expect(wrapper.findAll('[data-testid="bill-picker-option"]')).toHaveLength(2);
    expect(wrapper.find('[data-testid="table-bill-picker"]').text()).toContain('BILL-OUTLET-01-0001');
    expect(wrapper.find('[data-testid="table-bill-picker"]').text()).toContain('BILL-OUTLET-01-0002');
    expect(wrapper.find('[data-testid="table-bill-picker"]').text()).toContain('Perlu Cetak Ulang');
    expect(store.loadBill).not.toHaveBeenCalled();

    const childOption = wrapper
      .findAll('[data-testid="bill-picker-option"]')
      .find((option) => option.attributes('data-bill-id') === '13');

    await childOption!.trigger('click');
    await flushPromises();

    expect(store.loadBill).toHaveBeenCalledWith(13);
    expect(wrapper.find('[data-testid="table-bill-picker"]').exists()).toBe(false);
  });

  it('labels equal-split shares on the table badge and bill picker', async () => {
    const equalTable = makeTable({
      status: 'occupied',
      active_bill_id: 21,
      running_subtotal: '50000.00',
      active_bills_count: 2,
      has_split_bills: true,
      active_bills: [
        {
          id: 21,
          bill_number: 'BILL-OUTLET-01-0021',
          status: 'open',
          bill_printed_at: null,
          running_subtotal: '25000.00',
          equal_split_index: 1,
          equal_split_count: 2,
          is_equal_split_share: true,
        },
        {
          id: 22,
          bill_number: 'BILL-OUTLET-01-0022',
          status: 'open',
          bill_printed_at: null,
          running_subtotal: '25000.00',
          equal_split_index: 2,
          equal_split_count: 2,
          is_equal_split_share: true,
        },
      ],
    });
    const { wrapper, store } = await mountPage([equalTable]);
    vi.mocked(store.loadBill).mockResolvedValue(true);

    expect(wrapper.find('[data-testid="table-split-badge"]').text()).toContain('Bagi Rata · 2 bagian');
    await wrapper.find('[data-table-code="A01"]').trigger('click');
    await flushPromises();

    expect(wrapper.findAll('[data-testid="bill-picker-equal-share"]')).toHaveLength(2);
    expect(wrapper.find('[data-testid="table-bill-picker"]').text()).toContain('Bagian 1/2');
    expect(wrapper.find('[data-testid="table-bill-picker"]').text()).toContain('Bagian 2/2');
  });

  it('loads a single active bill directly without the picker', async () => {
    const single = makeTable({
      status: 'occupied',
      active_bill_id: 12,
      running_subtotal: '25000.00',
      active_bills_count: 1,
      active_bills: [
        {
          id: 12,
          bill_number: 'BILL-OUTLET-01-0001',
          status: 'open',
          bill_printed_at: null,
          running_subtotal: '25000.00',
        },
      ],
    });
    const { wrapper, store } = await mountPage([single]);
    vi.mocked(store.loadBill).mockResolvedValue(true);

    await wrapper.find('[data-table-code="A01"]').trigger('click');
    await flushPromises();

    expect(store.loadBill).toHaveBeenCalledWith(12);
    expect(wrapper.find('[data-testid="table-bill-picker"]').exists()).toBe(false);
  });

  it('opens a new bill on an available table', async () => {
    const { wrapper, store } = await mountPage([makeTable()]);
    vi.mocked(store.openBill).mockResolvedValue(true);

    await wrapper.find('[data-table-code="A01"]').trigger('click');
    await flushPromises();

    expect(store.openBill).toHaveBeenCalledWith({ channel_id: 1, dining_table_id: 1 });
  });
});
