// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useKdsStore } from '../kdsStore';
import { useAuthStore } from '@/shared/stores/authStore';
import { kdsApi } from '../../api/kdsApi';
import type { KdsTicket } from '@shared/types/kds';

vi.mock('../../api/kdsApi', () => ({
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
  name: 'Dapur',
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

const makeTicket = (status: KdsTicket['status'], version: number, itemStatus: KdsTicket['items'][number]['status']): KdsTicket => ({
  id: 50,
  outlet_id: 1,
  station_id: 1,
  station: {
    id: 1,
    code: 'kitchen',
    name: 'Dapur',
    role: 'kitchen',
    warning_minutes: 10,
    overdue_minutes: 15,
    recall_window_minutes: 120,
    sound_enabled: true,
  },
  source_type: 'direct_order',
  source_group_key: 'order:1',
  open_bill_id: null,
  order_id: 1,
  round_no: null,
  ticket_number: 'KDS-1',
  table_label: null,
  guest_label: null,
  channel_name: 'Dine In',
  status,
  recalled_count: 0,
  started_at: null,
  ready_at: null,
  bumped_at: null,
  cancelled_at: null,
  recalled_at: null,
  bumped_by: null,
  version,
  elapsed_seconds: 10,
  has_void_pending_ack: false,
  items: [
    {
      id: 5,
      kds_ticket_id: 50,
      open_bill_item_id: null,
      order_item_id: 1,
      product_name: 'Latte',
      variant_name: 'Hot',
      modifiers: [],
      quantity: 1,
      voided_qty: 0,
      acked_void_qty: 0,
      active_qty: 1,
      notes: null,
      status: itemStatus,
      started_at: null,
      ready_at: null,
      last_void_reason: null,
      last_void_by_name: null,
      last_void_at: null,
    },
  ],
  created_at: '2026-12-26T10:00:00+00:00',
  updated_at: '2026-12-26T10:00:00+00:00',
});

const ticketsPayload = (ticket: KdsTicket, serverTime: string) => ({
  data: {
    data: {
      server_time: serverTime,
      full_sync: true,
      tickets: [ticket],
      removed_ticket_ids: [],
      all_day_counts: [],
    },
  },
});

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
  const auth = useAuthStore();
  auth.user = {
    id: 'u1',
    name: 'Chef',
    username: 'kitchen',
    role: 'kitchen',
    is_active: true,
    joined_at: null,
  };
  auth.accessibleOutlets = [
    {
      id: 1,
      code: 'OUTLET-01',
      name: 'Outlet Utama',
      timezone: 'Asia/Jakarta',
      is_active: true,
      is_primary: true,
    },
  ];
  auth.defaultOutletId = 1;
  vi.mocked(kdsApi.getStations).mockResolvedValue({ data: { data: [station] } } as never);
});

describe('kdsStore stale-response guard', () => {
  it('ignores a poll response that started before a mutation finished', async () => {
    const store = useKdsStore();
    const fresh = makeTicket('new', 1, 'new');
    const ready = makeTicket('ready', 2, 'ready');

    vi.mocked(kdsApi.getTickets).mockResolvedValueOnce(ticketsPayload(fresh, '2026-12-26T10:00:10+00:00') as never);
    await store.init();

    let resolveStale: (value: ReturnType<typeof ticketsPayload>) => void = () => undefined;
    const stalePromise = new Promise<ReturnType<typeof ticketsPayload>>((resolve) => {
      resolveStale = resolve;
    });
    vi.mocked(kdsApi.getTickets).mockReturnValueOnce(stalePromise as never);
    vi.mocked(kdsApi.updateItemStatus).mockResolvedValueOnce({ data: { data: ready } } as never);

    // Start an incremental poll (read-only) before the mutation.
    const poll = store.fetchTickets({ reset: false });
    const mutation = store.updateItemStatus(fresh, fresh.items[0]!, 'ready');
    await mutation;

    expect(store.tickets[0]?.status).toBe('ready');

    // A stale response that arrives after the mutation must not roll the ticket back.
    resolveStale(ticketsPayload(fresh, '2026-12-26T10:00:11+00:00'));
    await poll;

    expect(store.tickets[0]?.status).toBe('ready');
    expect(store.tickets[0]?.version).toBe(2);
  });

  it('returns the updated ticket and maps void_ack_required before refreshing on conflict', async () => {
    const store = useKdsStore();
    const fresh = makeTicket('ready', 2, 'ready');

    vi.mocked(kdsApi.getTickets).mockResolvedValue(
      ticketsPayload(fresh, '2026-12-26T10:00:10+00:00') as never,
    );
    await store.init();

    vi.mocked(kdsApi.ticketAction).mockRejectedValueOnce({
      response: {
        status: 409,
        data: { code: 'void_ack_required', message: 'Acknowledge all pending voided items' },
      },
    });
    const failed = await store.ticketAction(fresh, 'bump');

    expect(failed).toBeNull();
    expect(store.errorMessage).toContain('Konfirmasi void item terlebih dahulu');
    expect(kdsApi.getTickets).toHaveBeenCalledTimes(2);

    vi.mocked(kdsApi.ticketAction).mockResolvedValueOnce({
      data: { data: { ...fresh, version: 3, status: 'bumped' } },
    } as never);
    const updated = await store.ticketAction(fresh, 'bump');

    expect(updated?.version).toBe(3);
    expect(updated?.status).toBe('bumped');
  });

  it('maps recall and invalid-state errors to Indonesian copy instead of backend English text', async () => {
    const store = useKdsStore();
    const fresh = makeTicket('ready', 2, 'ready');

    vi.mocked(kdsApi.getTickets).mockResolvedValue(
      ticketsPayload(fresh, '2026-12-26T10:00:10+00:00') as never,
    );
    await store.init();

    vi.mocked(kdsApi.ticketAction).mockRejectedValueOnce({
      response: {
        status: 409,
        data: {
          code: 'kds_recall_window_expired',
          message: 'This ticket is outside the station recall window and can no longer be recalled.',
        },
      },
    });
    await store.ticketAction(fresh, 'recall');
    expect(store.errorMessage).toBe('Batas waktu panggil ulang sudah berakhir.');
    expect(store.errorMessage).not.toContain('outside the station');

    vi.mocked(kdsApi.ticketAction).mockRejectedValueOnce({
      response: {
        status: 409,
        data: {
          code: 'kds_invalid_state',
          message: 'Only bumped KDS tickets can be recalled.',
        },
      },
    });
    await store.ticketAction(fresh, 'recall');
    expect(store.errorMessage).toBe(
      'Status tiket sudah berubah dan tidak dapat diproses — tampilan disinkronkan.',
    );
    expect(store.errorMessage).not.toContain('Only bumped');
  });
});
