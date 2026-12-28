// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import KdsPage from '../KdsPage.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useKdsUiStore } from '@/features/kds/stores/kdsUiStore';
import { kdsApi } from '@/features/kds/api/kdsApi';
import { playKdsChime } from '@/features/kds/utils/kdsAudio';
import type { KdsTicket, KdsTicketItem } from '@shared/types/kds';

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

vi.mock('@/features/kds/utils/kdsAudio', () => ({
  playKdsChime: vi.fn(),
  unlockKdsAudio: vi.fn().mockResolvedValue(true),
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

const baseItem: KdsTicketItem = {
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
  status: 'new',
  started_at: null,
  ready_at: null,
  last_void_reason: null,
  last_void_by_name: null,
  last_void_at: null,
};

const activeTicket: KdsTicket = {
  id: 50,
  outlet_id: 1,
  station_id: 1,
  station: ticketStation,
  source_type: 'open_bill_round',
  source_group_key: 'open_bill:1:r:1',
  open_bill_id: 1,
  order_id: null,
  round_no: 1,
  ticket_number: 'BILL-OUTLET-01-20261227-0001',
  table_label: 'Meja 1',
  guest_label: 'Tamu',
  channel_name: 'Dine In',
  status: 'new',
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

const ticketsResponse = (tickets: KdsTicket[], allDayCounts: unknown[] = []) => ({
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
  Object.defineProperty(window, 'innerWidth', { value: 1440, configurable: true, writable: true });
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
  it('renders three lanes, zero-money details, notes, all-day sidebar and item actions', async () => {
    await mountPage();

    expect(kdsApi.getStations).toHaveBeenCalledWith(1);
    expect(kdsApi.getTickets).toHaveBeenCalledWith({ scope: 'active', limit: 100 }, 1);

    const page = wrapper!;
    expect(page.find('[data-testid="kds-lane-new"]').text()).toContain('Baru');
    expect(page.find('[data-testid="kds-lane-in_progress"]').exists()).toBe(true);
    expect(page.find('[data-testid="kds-lane-ready"]').exists()).toBe(true);
    expect(page.find('[data-testid="kds-ticket-card"]').exists()).toBe(true);
    expect(page.text()).toContain('Latte');
    expect(page.text()).toContain('Tanpa es');
    expect(page.text()).toContain('Less Sugar');
    expect(page.text()).not.toContain('Rp');
    expect(page.find('[data-testid="kds-all-day-counts"]').text()).toContain('Total Item Aktif');
    expect(page.find('[data-testid="kds-all-day-counts"]').text()).toContain('seluruh outlet');
    expect(page.find('[data-testid="kds-all-day-counts"]').text()).toContain('2');
    expect(page.find('[data-testid="kds-item-start-btn"]').exists()).toBe(true);
    expect(page.find('[data-testid="kds-item-ready-btn"]').exists()).toBe(true);
    expect(page.find('[data-testid="kds-ticket-start-all-btn"]').text()).toBe('Mulai');
    expect(page.find('[data-testid="kds-readonly-banner"]').exists()).toBe(false);
  });

  it('sends expected_version when starting items and bumping a ready ticket, then shows undo toast', async () => {
    await mountPage();

    const readyTicket: KdsTicket = {
      ...activeTicket,
      status: 'ready',
      version: 2,
      items: [{ ...baseItem, status: 'ready' }],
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
    expect(wrapper!.find('[data-testid="kds-ticket-bump-btn"]').text()).toBe('Selesaikan');

    const bumpedTicket: KdsTicket = { ...readyTicket, status: 'bumped', version: 3, bumped_at: new Date().toISOString() };
    vi.mocked(kdsApi.ticketAction).mockResolvedValue({
      data: { data: bumpedTicket },
    } as never);

    await wrapper!.find('[data-testid="kds-ticket-bump-btn"]').trigger('click');
    await flushPromises();

    expect(kdsApi.ticketAction).toHaveBeenCalledWith(
      50,
      { action: 'bump', expected_version: 2 },
      1,
    );
    expect(wrapper!.find('[data-testid="kds-ticket-card"]').exists()).toBe(false);
    expect(wrapper!.find('[data-testid="kds-undo-toast"]').exists()).toBe(true);
    expect(wrapper!.find('[data-testid="kds-undo-btn"]').text()).toBe('Urungkan');

    const recalledTicket: KdsTicket = { ...readyTicket, status: 'ready', version: 4 };
    vi.mocked(kdsApi.ticketAction).mockResolvedValue({
      data: { data: recalledTicket },
    } as never);
    await wrapper!.find('[data-testid="kds-undo-btn"]').trigger('click');
    await flushPromises();

    expect(kdsApi.ticketAction).toHaveBeenLastCalledWith(
      50,
      { action: 'recall', expected_version: 3 },
      1,
    );
  });

  it('is read-only for cashier while still rendering the kiosk board', async () => {
    const authStore = useAuthStore();
    authStore.user = {
      ...authStore.user!,
      id: 'u2',
      name: 'Kasir',
      username: 'cashier',
      role: 'cashier',
    };

    await mountPage();

    expect(wrapper!.find('[data-testid="kds-readonly-banner"]').exists()).toBe(true);
    expect(wrapper!.find('[data-testid="kds-ticket-card"]').exists()).toBe(true);
    expect(wrapper!.find('[data-testid="kds-item-start-btn"]').exists()).toBe(false);
    expect(wrapper!.find('[data-testid="kds-item-ready-btn"]').exists()).toBe(false);
    expect(wrapper!.find('[data-testid="kds-ticket-bump-btn"]').exists()).toBe(false);
    expect(wrapper!.find('[data-testid="kds-ticket-start-all-btn"]').exists()).toBe(false);
  });

  it('keeps partial void cookable, acks void per item with fresh versions, and locks bump until acked', async () => {
    const partialVoidItem: KdsTicketItem = {
      ...baseItem,
      status: 'ready',
      quantity: 2,
      voided_qty: 1,
      acked_void_qty: 0,
      active_qty: 1,
      last_void_reason: 'Tamu batal 1',
      last_void_by_name: 'Kasir',
    };
    const pendingTicket: KdsTicket = {
      ...activeTicket,
      status: 'ready',
      version: 2,
      has_void_pending_ack: true,
      items: [partialVoidItem],
    };
    vi.mocked(kdsApi.getTickets).mockResolvedValue(ticketsResponse([pendingTicket]) as never);

    await mountPage();

    expect(wrapper!.find('[data-testid="kds-ticket-status"]').text()).toContain(
      'VOID PERLU KONFIRMASI',
    );
    expect(wrapper!.find('[data-testid="kds-ticket-bump-btn"]').attributes('disabled')).toBeDefined();
    expect(wrapper!.text()).toContain('Konfirmasi void dulu');

    const ackedTicket: KdsTicket = {
      ...pendingTicket,
      version: 3,
      has_void_pending_ack: false,
      items: [{ ...partialVoidItem, acked_void_qty: 1 }],
    };
    vi.mocked(kdsApi.ackVoid).mockResolvedValue({ data: { data: ackedTicket } } as never);
    await wrapper!.find('[data-testid="kds-ack-void"]').trigger('click');
    await flushPromises();

    expect(kdsApi.ackVoid).toHaveBeenCalledWith(50, 100, { expected_version: 2 }, 1);
    expect(wrapper!.find('[data-testid="kds-ticket-bump-btn"]').attributes('disabled')).toBeUndefined();
  });

  it('keeps the active portion of a partial void cookable', async () => {
    const partialItem: KdsTicketItem = {
      ...baseItem,
      status: 'in_progress',
      quantity: 2,
      voided_qty: 1,
      acked_void_qty: 0,
      active_qty: 1,
    };
    const pendingTicket: KdsTicket = {
      ...activeTicket,
      status: 'in_progress',
      version: 2,
      has_void_pending_ack: true,
      items: [partialItem],
    };
    vi.mocked(kdsApi.getTickets).mockResolvedValue(ticketsResponse([pendingTicket]) as never);
    vi.mocked(kdsApi.updateItemStatus).mockResolvedValue({
      data: {
        data: {
          ...pendingTicket,
          version: 3,
          items: [{ ...partialItem, status: 'ready' }],
        },
      },
    } as never);

    await mountPage();
    await wrapper!.find('[data-testid="kds-item-ready-btn"]').trigger('click');
    await flushPromises();

    expect(kdsApi.updateItemStatus).toHaveBeenCalledWith(
      50,
      100,
      { status: 'ready', expected_version: 2 },
      1,
    );
  });

  it('handles two pending void items sequentially using the latest ticket version', async () => {
    const firstItem: KdsTicketItem = {
      ...baseItem,
      id: 100,
      status: 'ready',
      quantity: 1,
      voided_qty: 1,
      acked_void_qty: 0,
      active_qty: 0,
    };
    const secondItem: KdsTicketItem = {
      ...baseItem,
      id: 101,
      kds_ticket_id: 50,
      status: 'ready',
      quantity: 1,
      voided_qty: 1,
      acked_void_qty: 0,
      active_qty: 0,
    };
    const pendingTicket: KdsTicket = {
      ...activeTicket,
      status: 'ready',
      version: 2,
      has_void_pending_ack: true,
      items: [firstItem, secondItem],
    };
    vi.mocked(kdsApi.getTickets).mockResolvedValue(ticketsResponse([pendingTicket]) as never);

    await mountPage();
    expect(wrapper!.findAll('[data-testid="kds-ack-void"]')).toHaveLength(2);

    const afterFirst: KdsTicket = {
      ...pendingTicket,
      version: 3,
      has_void_pending_ack: true,
      items: [
        { ...firstItem, acked_void_qty: 1 },
        secondItem,
      ],
    };
    const afterSecond: KdsTicket = {
      ...pendingTicket,
      version: 4,
      has_void_pending_ack: false,
      items: [
        { ...firstItem, acked_void_qty: 1 },
        { ...secondItem, acked_void_qty: 1 },
      ],
    };

    vi.mocked(kdsApi.ackVoid)
      .mockResolvedValueOnce({ data: { data: afterFirst } } as never)
      .mockResolvedValueOnce({ data: { data: afterSecond } } as never);

    await wrapper!.findAll('[data-testid="kds-ack-void"]')[0]!.trigger('click');
    await flushPromises();
    await wrapper!.findAll('[data-testid="kds-ack-void"]')[0]!.trigger('click');
    await flushPromises();

    expect(kdsApi.ackVoid).toHaveBeenNthCalledWith(1, 50, 100, { expected_version: 2 }, 1);
    expect(kdsApi.ackVoid).toHaveBeenNthCalledWith(2, 50, 101, { expected_version: 3 }, 1);
    expect(wrapper!.find('[data-testid="kds-ticket-bump-btn"]').attributes('disabled')).toBeUndefined();
  });

  it('recalls bumped history tickets and keeps Expo + Riwayat accessible', async () => {
    const bumpedTicket: KdsTicket = {
      ...activeTicket,
      id: 60,
      status: 'bumped',
      version: 5,
      has_void_pending_ack: false,
      bumped_at: new Date().toISOString(),
      items: [{ ...baseItem, id: 101, kds_ticket_id: 60, status: 'ready', notes: 'Tanpa gula' }],
    };
    const historyGroup = {
      source_group_key: 'open_bill:1:r:1',
      source_type: 'open_bill_round' as const,
      open_bill_id: 1,
      order_id: null,
      round_no: 1,
      table_label: 'Meja 1',
      guest_label: 'Tamu',
      channel_name: 'Dine In',
      latest_ticket_number: 'BILL-0001',
      overall_status: 'bumped' as const,
      has_void_pending_ack: false,
      stations: [],
      tickets: [bumpedTicket],
    };

    vi.mocked(kdsApi.getTickets).mockImplementation(async (filters = {}) => {
      if (filters.scope === 'history') return ticketsResponse([bumpedTicket]) as never;
      return ticketsResponse([activeTicket]) as never;
    });
    vi.mocked(kdsApi.getExpo).mockResolvedValue({
      data: { data: { server_time: '2026-12-26T10:00:10+00:00', groups: [historyGroup] } },
    } as never);

    await mountPage();

    await wrapper!.find('[data-testid="kds-view-expo"]').trigger('click');
    await flushPromises();
    await wrapper!.find('[data-testid="kds-scope-history"]').trigger('click');
    await flushPromises();
    await flushPromises();

    expect(kdsApi.getExpo).toHaveBeenLastCalledWith({ scope: 'history' }, 1);
    expect(wrapper!.find('[data-testid="kds-expo-group"]').exists()).toBe(true);

    await wrapper!.find('[data-testid="kds-view-board"]').trigger('click');
    await flushPromises();
    await flushPromises();

    const historyCard = wrapper!.find('[data-testid="kds-ticket-card"]');
    expect(historyCard.exists()).toBe(true);
    expect(historyCard.attributes('data-ticket-status')).toBe('bumped');
    expect(historyCard.text()).toContain('Tanpa gula');

    const recallButton = historyCard.find('[data-testid="kds-ticket-recall-btn"]');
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

  it('highlights matching tickets from Total Item Aktif and shows a no-match message', async () => {
    vi.mocked(kdsApi.getTickets).mockResolvedValue(
      ticketsResponse(
        [activeTicket],
        [{ product_name: 'Latte', variant_name: 'Large', active_qty: 2, ticket_ids: [50] }],
      ) as never,
    );

    await mountPage();
    await wrapper!.find('[data-testid="kds-all-day-item"]').trigger('click');

    expect(wrapper!.find('[data-testid="kds-ticket-card"]').attributes('data-highlighted')).toBe('true');

    await wrapper!.find('[data-testid="kds-all-day-item"]').trigger('click');
    expect(wrapper!.find('[data-testid="kds-ticket-card"]').attributes('data-highlighted')).toBe('false');

    await wrapper!.find('[data-testid="kds-all-day-item"]').trigger('click');
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    await flushPromises();
    expect(wrapper!.find('[data-testid="kds-ticket-card"]').attributes('data-highlighted')).toBe('false');
  });

  it('shows no-match feedback when the item has no ticket in the selected station', async () => {
    vi.mocked(kdsApi.getTickets).mockResolvedValue(
      ticketsResponse(
        [activeTicket],
        [{ product_name: 'Latte', variant_name: 'Large', active_qty: 2, ticket_ids: [999] }],
      ) as never,
    );

    await mountPage();
    await wrapper!.find('[data-testid="kds-all-day-item"]').trigger('click');

    expect(wrapper!.find('[data-testid="kds-all-day-no-match"]').text()).toContain(
      'Tidak ada tiket item ini di stasiun terpilih',
    );
    expect(wrapper!.find('[data-testid="kds-ticket-card"]').attributes('data-highlighted')).toBe('false');
  });

  it('collapses sidebar by default below 1440px and opens it as an overlay from the control bar', async () => {
    Object.defineProperty(window, 'innerWidth', { value: 1280, configurable: true, writable: true });
    await mountPage();

    expect(wrapper!.find('[data-testid="kds-all-day-counts"]').exists()).toBe(false);
    expect(wrapper!.find('[data-testid="kds-sidebar-toggle"]').text()).toContain('Total Item Aktif (2)');

    await wrapper!.find('[data-testid="kds-sidebar-toggle"]').trigger('click');
    expect(wrapper!.find('[data-testid="kds-all-day-counts"]').exists()).toBe(true);
  });

  it('does not chime on initial load but chimes when a ticket transitions to pending void', async () => {
    vi.mocked(kdsApi.getTickets).mockResolvedValue(ticketsResponse([activeTicket]) as never);
    await mountPage();
    expect(playKdsChime).not.toHaveBeenCalled();

    const pendingTicket: KdsTicket = {
      ...activeTicket,
      status: 'ready',
      version: 2,
      has_void_pending_ack: true,
      items: [{ ...baseItem, status: 'ready', voided_qty: 1, active_qty: 1 }],
    };
    vi.mocked(kdsApi.getTickets).mockResolvedValue(ticketsResponse([pendingTicket]) as never);
    document.dispatchEvent(new Event('visibilitychange'));
    await flushPromises();
    await flushPromises();

    expect(playKdsChime).toHaveBeenCalledWith('void');
  });

  it('persists theme toggle and ignores shortcuts while typing in an input', async () => {
    await mountPage();
    const ui = useKdsUiStore();

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 't' }));
    await flushPromises();
    expect(ui.theme).toBe('light');
    expect(window.localStorage.setItem).toHaveBeenCalledWith('selarasa_kds_theme', 'light');

    const input = document.createElement('input');
    document.body.appendChild(input);
    input.dispatchEvent(new KeyboardEvent('keydown', { key: '2', bubbles: true }));
    await flushPromises();
    expect(ui.theme).toBe('light');

    input.remove();
  });

  it('shows historical duration instead of live elapsed_seconds in Expo + Riwayat', async () => {
    const historyTicket: KdsTicket = {
      ...activeTicket,
      id: 70,
      status: 'bumped',
      version: 5,
      elapsed_seconds: 3600,
      created_at: '2026-12-26T10:00:00+00:00',
      bumped_at: '2026-12-26T10:01:30+00:00',
      items: [{ ...baseItem, id: 102, kds_ticket_id: 70, status: 'ready' }],
    };
    const historyGroup = {
      source_group_key: 'open_bill:1:r:1',
      source_type: 'open_bill_round' as const,
      open_bill_id: 1,
      order_id: null,
      round_no: 1,
      table_label: 'Meja 1',
      guest_label: 'Tamu',
      channel_name: 'Dine In',
      latest_ticket_number: 'BILL-0001',
      overall_status: 'bumped' as const,
      has_void_pending_ack: false,
      stations: [],
      tickets: [historyTicket],
    };

    vi.mocked(kdsApi.getTickets).mockImplementation(async (filters = {}) => {
      if (filters.scope === 'history') return ticketsResponse([historyTicket]) as never;
      return ticketsResponse([activeTicket]) as never;
    });
    vi.mocked(kdsApi.getExpo).mockResolvedValue({
      data: { data: { server_time: '2026-12-26T10:00:10+00:00', groups: [historyGroup] } },
    } as never);

    await mountPage();
    await wrapper!.find('[data-testid="kds-view-expo"]').trigger('click');
    await flushPromises();
    await wrapper!.find('[data-testid="kds-scope-history"]').trigger('click');
    await flushPromises();
    await flushPromises();

    const elapsed = wrapper!.find('[data-testid="kds-expo-ticket-elapsed"]');
    expect(elapsed.text()).toBe('01:30');
    expect(wrapper!.text()).not.toContain('60:00');
  });

  it('shows Expo groups and bumps the whole group with expected ticket versions', async () => {
    const readyTicket: KdsTicket = {
      ...activeTicket,
      status: 'ready',
      version: 4,
      items: [{ ...baseItem, status: 'ready' }],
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
      latest_ticket_number: 'BILL-0001',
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
    expect(page.find('[data-testid="kds-expo-bump-group-btn"]').text()).toBe('Selesaikan Semua');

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
