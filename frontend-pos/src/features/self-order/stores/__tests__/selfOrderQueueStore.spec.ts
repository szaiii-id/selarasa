import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useSelfOrderQueueStore } from '../selfOrderQueueStore';
import { posSelfOrderApi } from '@/features/self-order/api/posSelfOrderApi';
import type { PosSelfOrderQueueItem } from '@/features/self-order/types/selfOrder';

vi.mock('@/features/self-order/api/posSelfOrderApi', () => ({
  posSelfOrderApi: {
    getQueue: vi.fn(),
    confirm: vi.fn(),
    reject: vi.fn(),
  },
}));

const queued: PosSelfOrderQueueItem = {
  id: 7,
  request_code: 'SO-20261228-000001',
  status: 'pending_confirmation',
  table_id: 2,
  table_label: 'Meja A01',
  guest_name: 'Budi',
  order_note: null,
  subtotal: '25000.00',
  service_charge_amount: '0.00',
  tax_amount: '0.00',
  estimated_total: '25000.00',
  expires_at: '2026-12-28T12:00:00+00:00',
  created_at: '2026-12-28T11:30:00+00:00',
  items: [
    {
      name: 'Latte',
      variant_name: 'Large',
      qty: 1,
      unit_price: '25000.00',
      modifiers: [],
      modifiers_total: '0.00',
      line_total: '25000.00',
      item_note: null,
    },
  ],
};

describe('selfOrderQueueStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('loads the disabled queue payload cleanly', async () => {
    vi.mocked(posSelfOrderApi.getQueue).mockResolvedValue({
      data: { enabled: false, data: [], pending_count: 0 },
    } as never);

    const store = useSelfOrderQueueStore();
    await store.fetchQueue();

    expect(store.enabled).toBe(false);
    expect(store.items).toEqual([]);
    expect(store.pendingCount).toBe(0);
    expect(store.errorMessage).toBeNull();
  });

  it('confirms with a fresh Idempotency-Key and refreshes the queue', async () => {
    vi.mocked(posSelfOrderApi.getQueue)
      .mockResolvedValueOnce({ data: { enabled: true, data: [queued], pending_count: 1 } } as never)
      .mockResolvedValueOnce({ data: { enabled: true, data: [], pending_count: 0 } } as never);
    vi.mocked(posSelfOrderApi.confirm).mockResolvedValue({
      data: {
        data: {
          request: { ...queued, status: 'confirmed' },
          open_bill_id: 9,
          open_bill_round_no: 1,
        },
      },
    } as never);

    const store = useSelfOrderQueueStore();
    await store.fetchQueue();
    expect(store.pendingCount).toBe(1);

    await expect(store.confirm(7)).resolves.toBe(true);
    expect(posSelfOrderApi.confirm).toHaveBeenCalledWith(7, expect.stringMatching(/^[0-9a-f-]{36}$/));
    expect(store.pendingCount).toBe(0);
    expect(store.errorMessage).toBeNull();
  });

  it('rejects with a reason and maps conflict errors from the backend', async () => {
    vi.mocked(posSelfOrderApi.getQueue).mockResolvedValue({
      data: { enabled: true, data: [queued], pending_count: 1 },
    } as never);
    vi.mocked(posSelfOrderApi.reject).mockResolvedValue({
      data: { data: { ...queued, status: 'rejected', reject_reason: 'Stok habis' } },
    } as never);

    const store = useSelfOrderQueueStore();
    await store.fetchQueue();
    await expect(store.reject(7, 'Stok habis')).resolves.toBe(true);
    expect(posSelfOrderApi.reject).toHaveBeenCalledWith(7, 'Stok habis');

    vi.mocked(posSelfOrderApi.confirm).mockRejectedValueOnce({
      response: { status: 409, data: { code: 'price_changed_since_submit', message: 'raw' } },
    });
    await expect(store.confirm(7)).resolves.toBe(false);
    expect(store.errorMessage).toContain('Harga menu berubah');
  });
});
