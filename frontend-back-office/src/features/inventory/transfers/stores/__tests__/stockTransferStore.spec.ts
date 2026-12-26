import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { stockTransferApi } from '../../api/stockTransferApi';
import { useStockTransferStore } from '../stockTransferStore';
import type { StockTransfer } from '../../types/transfer';

vi.mock('../../api/stockTransferApi', () => ({
  stockTransferApi: {
    list: vi.fn(),
    show: vi.fn(),
    create: vi.fn(),
    dispatch: vi.fn(),
    receive: vi.fn(),
    cancel: vi.fn(),
  },
}));

const transfer = {
  id: 11,
  transfer_number: 'TRF-OUTLET-01-20261226-0001',
  source_outlet_id: 1,
  destination_outlet_id: 2,
  source_outlet: { id: 1, code: 'OUTLET-01', name: 'Outlet Utama', timezone: 'Asia/Makassar' },
  destination_outlet: { id: 2, code: 'OUTLET-02', name: 'Outlet Dua', timezone: 'Asia/Jakarta' },
  status: 'draft',
  discrepancy_resolution: null,
  notes: null,
  discrepancy_notes: null,
  cancel_reason: null,
  created_by: 'user-1',
  dispatched_by: null,
  dispatched_at: null,
  received_by: null,
  received_at: null,
  cancelled_by: null,
  cancelled_at: null,
  version: 1,
  in_transit_age_hours: null,
  is_overdue_24h: false,
  is_critical_48h: false,
  created_at: '2026-12-26T02:00:00+00:00',
  updated_at: '2026-12-26T02:00:00+00:00',
  items: [],
  events: [],
} as StockTransfer;

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useStockTransferStore', () => {
  it('loads list and detail payloads', async () => {
    vi.mocked(stockTransferApi.list).mockResolvedValue({
      data: {
        data: [transfer],
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
      },
    } as never);
    vi.mocked(stockTransferApi.show).mockResolvedValue({ data: { data: transfer } } as never);

    const store = useStockTransferStore();

    expect(await store.fetchList({ direction: 'outgoing' })).toBe(true);
    expect(store.transfers).toHaveLength(1);
    expect(store.meta.total).toBe(1);
    expect(await store.fetchDetail(11)).toBe(true);
    expect(store.current?.transfer_number).toBe(transfer.transfer_number);
  });

  it('creates, dispatches, receives and cancels with idempotency headers', async () => {
    vi.mocked(stockTransferApi.create).mockResolvedValue({ data: { data: transfer } } as never);
    vi.mocked(stockTransferApi.dispatch).mockResolvedValue({
      data: { data: { ...transfer, status: 'in_transit', version: 2 } },
    } as never);
    vi.mocked(stockTransferApi.receive).mockResolvedValue({
      data: { data: { ...transfer, status: 'received', version: 3 } },
    } as never);
    vi.mocked(stockTransferApi.cancel).mockResolvedValue({
      data: { data: { ...transfer, status: 'cancelled', version: 2 } },
    } as never);

    const store = useStockTransferStore();

    expect(
      await store.create({
        destination_outlet_id: 2,
        items: [{ raw_material_id: 7, sent_qty: '4' }],
      }),
    )?.toMatchObject({ id: 11 });

    const dispatched = await store.dispatch(11, 1, 'key-dispatch');
    expect(dispatched?.status).toBe('in_transit');
    expect(stockTransferApi.dispatch).toHaveBeenCalledWith(11, 1, 'key-dispatch');

    const received = await store.receive(
      11,
      {
        version: 2,
        items: [{ raw_material_id: 7, received_qty: '3', discrepancy_reason: 'lost' }],
        discrepancy_resolution: 'transit_loss',
      },
      'key-receive',
    );
    expect(received?.status).toBe('received');
    expect(stockTransferApi.receive).toHaveBeenCalledWith(
      11,
      expect.objectContaining({ version: 2, discrepancy_resolution: 'transit_loss' }),
      'key-receive',
    );

    const cancelled = await store.cancel(11, 2, 'salah input');
    expect(cancelled?.status).toBe('cancelled');
    expect(stockTransferApi.cancel).toHaveBeenCalledWith(11, 2, 'salah input');
  });

  it('maps baseline/valuation conflicts to human-friendly Indonesian messages', async () => {
    vi.mocked(stockTransferApi.receive).mockRejectedValue({
      response: {
        status: 409,
        data: {
          code: 'transfer_target_needs_cost_baseline',
          message: 'Stock transfer inbound rejected: ...',
          details: [{ raw_material_id: 7, sku: 'RM-7', outlet_id: 2, stock_qty: '10.0000' }],
        },
      },
    });

    const store = useStockTransferStore();
    await store.receive(
      11,
      { version: 2, items: [{ raw_material_id: 7, received_qty: '4' }] },
      'key-baseline',
    );

    expect(store.errorCode).toBe('transfer_target_needs_cost_baseline');
    expect(store.errorMessage).toContain('baseline biaya');
    expect(store.errorMessage).toContain('outlet tujuan/asal');

    vi.mocked(stockTransferApi.receive).mockRejectedValue({
      response: {
        status: 409,
        data: { code: 'transfer_unvalued_into_valued_stock', message: 'Rejected' },
      },
    });
    await store.receive(
      11,
      { version: 2, items: [{ raw_material_id: 7, received_qty: '3' }] },
      'key-unvalued',
    );

    expect(store.errorCode).toBe('transfer_unvalued_into_valued_stock');
    expect(store.errorMessage).toContain('Stok tanpa nilai');
  });

  it('captures validation errors and conflict codes', async () => {
    vi.mocked(stockTransferApi.create).mockRejectedValue({
      response: {
        status: 422,
        data: { message: 'Invalid', errors: { items: ['A transfer needs at least one item.'] } },
      },
    });
    vi.mocked(stockTransferApi.dispatch).mockRejectedValue({
      response: {
        status: 409,
        data: { code: 'transfer_insufficient_stock', message: 'Stok tidak cukup.' },
      },
    });

    const store = useStockTransferStore();

    expect(await store.create({ destination_outlet_id: 2, items: [] })).toBeNull();
    expect(store.errorMessage).toBe('Invalid');
    expect(store.validationErrors.items).toEqual(['A transfer needs at least one item.']);

    expect(await store.dispatch(11, 1, 'key')).toBeNull();
    expect(store.errorCode).toBe('transfer_insufficient_stock');
    expect(store.errorMessage).toBe('Stok tidak cukup.');
  });
});
