// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import KdsPage from '../KdsPage.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { kdsApi } from '@/features/kds/api/kdsApi';

vi.mock('@/features/kds/api/kdsApi', () => ({
  kdsApi: {
    getStations: vi.fn(),
    getTickets: vi.fn(),
    getExpo: vi.fn(),
    updateItemStatus: vi.fn(),
    ticketAction: vi.fn(),
    ackVoid: vi.fn(),
    bumpGroup: vi.fn(),
  },
}));

const station = {
  id: 1,
  outlet_id: 1,
  code: 'kitchen',
  name: 'Dapur Utama',
  role: 'kitchen' as const,
  linked_printer_id: null,
  warning_minutes: 10,
  overdue_minutes: 15,
  recall_window_minutes: 120,
  sound_enabled: true,
  is_default_for_role: true,
  is_active: true,
  version: 1,
  created_at: null,
  updated_at: null,
};

const ticketStation = {
  id: 1,
  code: 'kitchen',
  name: 'Dapur Utama',
  role: 'kitchen' as const,
  warning_minutes: 10,
  overdue_minutes: 15,
  recall_window_minutes: 120,
  sound_enabled: true,
};

const baseItem = {
  id: 100,
  kds_ticket_id: 50,
  open_bill_item_id: 10,
  order_item_id: null,
  product_name: 'Latte',
  variant_name: 'Large',
  modifiers: [{ name: 'Less Sugar', quantity: 1 }],
  quantity: 2,
  voided_qty: 0,
  acked_void_qty: 0,
  active_qty: 2,
  notes: 'Tanpa es',
  status: 'new' as const,
  started_at: null,
  ready_at: null,
  last_void_reason: null,
  last_void_by_name: null,
  last_void_at: null,
};

const activeTicket = {
  id: 50,
  outlet_id: 1,
  station_id: 1,
  station: ticketStation,
  source_type: 'open_bill_round' as const,
  source_group_key: 'open_bill:1:r:1',
  open_bill_id: 1,
  order_id: null,
  round_no: 1,
  ticket_number: 'B-001',
  table_label: 'Meja 1',
  guest_label: 'Tamu',
  channel_name: 'Dine In',
  status: 'new' as const,
  recalled_count: 0,
  started_at: null,
  ready_at: null,
  bumped_at: null,
  cancelled_at: null,
  recalled_at: null,
  bumped_by: null,
  version: 1,
  elapsed_seconds: 15,
  has_void_pending_ack: false,
  items: [baseItem],
  created_at: '2026-12-26T10:00:00+00:00',
  updated_at: '2026-12-26T10:00:00+00:00',
};

const ticketsResponse = (tickets: unknown[], allDayCounts: unknown[] = []) => ({
  data: {
    data: {
      server_time: '2026-12-26T10:00:10+00:00',
      full_sync: true,
      tickets,
      removed_ticket_ids: [],
      all_day_counts: allDayCounts,
    },
  },
});

const mountPage = async (): Promise<VueWrapper> => {
  wrapper = mount(KdsPage);
  await flushPromises();
  await flushPromises();
  return wrapper;
};

let wrapper: VueWrapper | null = null;

beforeEach(() => {
  Object.defineProperty(window, 'localStorage', {
    value: {
      getItem: vi.fn(() => null),
      setItem: vi.fn(),
      removeItem: vi.fn(),
    },
    configurable: true,
  });
  setActivePinia(createPinia());
  vi.clearAllMocks();

  const authStore = useAuthStore();
  authStore.user = {
    id: 'u1',
    name: 'Chef',
    username: 'kitchen',
    role: 'kitchen',
    is_active: true,
    joined_at: null,
  };
  authStore.accessibleOutlets = [
    {
      id: 1,
      code: 'OUTLET-01',
      name: 'Outlet Utama',
      timezone: 'Asia/Jakarta',
      is_active: true,
      is_primary: true,
    },
  ];
  authStore.defaultOutletId = 1;

  vi.mocked(kdsApi.getStations).mockResolvedValue({ data: { data: [station] } } as never);
  vi.mocked(kdsApi.getTickets).mockResolvedValue(
    ticketsResponse(
      [activeTicket],
      [{ product_name: 'Latte', variant_name: 'Large', active_qty: 2, ticket_ids: [50] }],
    ) as never,
  );
  vi.mocked(kdsApi.getExpo).mockResolvedValue({
    data: { data: { server_time: '2026-12-26T10:00:10+00:00', groups: [] } },
  } as never);
});

afterEach(() => {
  wrapper?.unmount();
  wrapper = null;
});

describe('KdsPage', () => {
  it('loads kitchen tickets without a shift, renders zero-money details, notes and all-day counts', async () => {
    await mountPage();

    expect(kdsApi.getStations).toHaveBeenCalledWith(1);
    expect(kdsApi.getTickets).toHaveBeenCalledWith(
      { scope: 'active', limit: 100 },
      1,
    );

    const page = wrapper!;
    expect(page.find('[data-testid="kds-ticket-card"]').exists()).toBe(true);
    expect(page.text()).toContain('Latte');
    expect(page.text()).toContain('Tanpa es');
    expect(page.text()).toContain('Less Sugar');
    expect(page.find('[data-testid="kds-all-day-counts"]').text()).toContain('2');
    expect(page.find('[data-testid="kds-item-start-btn"]').exists()).toBe(true);
    expect(page.find('[data-testid="kds-item-ready-btn"]').exists()).toBe(true);
    expect(page.find('[data-testid="kds-readonly-banner"]').exists()).toBe(false);
  });

  it('sends expected_version when starting items and bumping a ready ticket', async () => {
    await mountPage();

    const readyTicket = {
      ...activeTicket,
      status: 'ready' as const,
      version: 2,
      items: [{ ...baseItem, status: 'ready' as const }],
    };
    vi.mocked(kdsApi.updateItemStatus).mockResolvedValue({
      data: { data: readyTicket },
    } as never);

    await wrapper!.find('[data-testid="kds-item-ready-btn"]').trigger('click');
    await flushPromises();

    expect(kdsApi.updateItemStatus).toHaveBeenCalledWith(
      50,
      100,
      { status: 'ready', expected_version: 1 },
      1,
    );
    expect(wrapper!.find('[data-testid="kds-ticket-bump-btn"]').attributes('disabled')).toBeUndefined();

    vi.mocked(kdsApi.ticketAction).mockResolvedValue({
      data: { data: { ...readyTicket, status: 'bumped', version: 3 } },
    } as never);

    await wrapper!.find('[data-testid="kds-ticket-bump-btn"]').trigger('click');
    await flushPromises();

    expect(kdsApi.ticketAction).toHaveBeenCalledWith(
      50,
      { action: 'bump', expected_version: 2 },
      1,
    );
    expect(wrapper!.find('[data-testid="kds-ticket-card"]').exists()).toBe(false);
  });

  it('is read-only for cashier while still rendering the kiosk board', async () => {
    const authStore = useAuthStore();
    authStore.user = { ...authStore.user!, id: 'u2', name: 'Kasir', username: 'cashier', role: 'cashier' };

    await mountPage();

    expect(wrapper!.find('[data-testid="kds-readonly-banner"]').exists()).toBe(true);
    expect(wrapper!.find('[data-testid="kds-ticket-card"]').exists()).toBe(true);
    expect(wrapper!.find('[data-testid="kds-item-start-btn"]').exists()).toBe(false);
    expect(wrapper!.find('[data-testid="kds-item-ready-btn"]').exists()).toBe(false);
    expect(wrapper!.find('[data-testid="kds-ticket-bump-btn"]').exists()).toBe(false);
  });

  it('acknowledges pending voids and recalls bumped tickets from history', async () => {
    const voidedItem = {
      ...baseItem,
      quantity: 2,
      voided_qty: 1,
      acked_void_qty: 0,
      active_qty: 1,
      status: 'in_progress' as const,
      last_void_reason: 'Tamu batal 1',
      last_void_by_name: 'Kasir',
    };
    const pendingTicket = {
      ...activeTicket,
      status: 'in_progress' as const,
      version: 2,
      has_void_pending_ack: true,
      items: [voidedItem],
    };
    const bumpedTicket = {
      ...pendingTicket,
      id: 60,
      status: 'bumped' as const,
      version: 5,
      has_void_pending_ack: false,
      bumped_at: new Date().toISOString(),
      items: [{ ...baseItem, id: 101, kds_ticket_id: 60, status: 'ready' as const }],
    };

    vi.mocked(kdsApi.getTickets).mockImplementation(async (filters = {}) => {
      if (filters.scope === 'history') {
        return ticketsResponse([bumpedTicket]) as never;
      }
      return ticketsResponse([pendingTicket]) as never;
    });

    await mountPage();

    const page = wrapper!;
    const ackButton = page.find('[data-testid="kds-ack-void"]');
    expect(ackButton.exists()).toBe(true);
    expect(page.find('[data-testid="kds-ticket-bump-btn"]').attributes('disabled')).toBeDefined();

    vi.mocked(kdsApi.ackVoid).mockResolvedValue({
      data: { data: { ...pendingTicket, version: 3, has_void_pending_ack: false } },
    } as never);

    await ackButton.trigger('click');
    await flushPromises();
    expect(kdsApi.ackVoid).toHaveBeenCalledWith(
      50,
      100,
      { expected_version: 2 },
      1,
    );

    await page.find('[data-testid="kds-scope-history"]').trigger('click');
    await flushPromises();

    expect(kdsApi.getTickets).toHaveBeenCalledWith(
      { scope: 'history', limit: 100 },
      1,
    );
    const recallButton = page.find('[data-testid="kds-ticket-recall-btn"]');
    expect(recallButton.exists()).toBe(true);

    vi.mocked(kdsApi.ticketAction).mockResolvedValue({
      data: { data: { ...bumpedTicket, status: 'ready', version: 6 } },
    } as never);

    await recallButton.trigger('click');
    await flushPromises();
    expect(kdsApi.ticketAction).toHaveBeenCalledWith(
      60,
      { action: 'recall', expected_version: 5 },
      1,
    );
  });

  it('shows Expo groups and bumps the whole group with expected ticket versions', async () => {
    const readyTicket = {
      ...activeTicket,
      status: 'ready' as const,
      version: 4,
      items: [{ ...baseItem, status: 'ready' as const }],
    };
    const group = {
      source_group_key: 'open_bill:1:r:1',
      source_type: 'open_bill_round' as const,
      open_bill_id: 1,
      order_id: null,
      round_no: 1,
      table_label: 'Meja 1',
      guest_label: 'Tamu',
      channel_name: 'Dine In',
      latest_ticket_number: 'B-001',
      overall_status: 'ready' as const,
      has_void_pending_ack: false,
      stations: [
        {
          station_id: 1,
          station_name: 'Dapur Utama',
          role: 'kitchen' as const,
          ticket_id: 50,
          status: 'ready' as const,
          ticket_version: 4,
          item_count: 1,
          ready_count: 1,
          has_void_pending_ack: false,
        },
      ],
      tickets: [readyTicket],
    };

    vi.mocked(kdsApi.getTickets).mockResolvedValue(ticketsResponse([readyTicket]) as never);
    vi.mocked(kdsApi.getExpo).mockResolvedValue({
      data: { data: { server_time: '2026-12-26T10:00:10+00:00', groups: [group] } },
    } as never);
    vi.mocked(kdsApi.bumpGroup).mockResolvedValue({ data: { data: [] } } as never);

    await mountPage();
    await wrapper!.find('[data-testid="kds-view-expo"]').trigger('click');
    await flushPromises();
    await flushPromises();

    const page = wrapper!;
    expect(page.find('[data-testid="kds-expo-group"]').exists()).toBe(true);
    expect(page.text()).toContain('Meja 1');

    const bumpButton = page.find('[data-testid="kds-expo-bump-group-btn"]');
    expect(bumpButton.attributes('disabled')).toBeUndefined();

    await bumpButton.trigger('click');
    await flushPromises();

    expect(kdsApi.bumpGroup).toHaveBeenCalledWith(
      {
        source_group_key: 'open_bill:1:r:1',
        expected_versions: { '50': 4 },
      },
      1,
    );
  });
});
