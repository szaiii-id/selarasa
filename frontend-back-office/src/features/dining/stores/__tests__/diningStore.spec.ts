import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { diningApi } from '../../api/diningApi';
import { useDiningStore } from '../diningStore';

vi.mock('../../api/diningApi', () => ({
  diningApi: {
    areas: vi.fn(),
    createArea: vi.fn(),
    updateArea: vi.fn(),
    tables: vi.fn(),
    createTable: vi.fn(),
    updateTable: vi.fn(),
    bills: vi.fn(),
    bill: vi.fn(),
    forceCancel: vi.fn(),
    events: vi.fn(),
    settings: vi.fn(),
    updateSettings: vi.fn(),
  },
}));

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useDiningStore (Back Office)', () => {
  it('loads master areas and tables', async () => {
    vi.mocked(diningApi.areas).mockResolvedValue({ data: { data: [{ id: 1, name: 'Indoor', is_active: true, version: 0 }] } } as never);
    vi.mocked(diningApi.tables).mockResolvedValue({ data: { data: [{ id: 2, code: 'A01', name: 'Meja A01', capacity: 4, is_active: true, version: 0, dining_area_id: 1 }] } } as never);

    const store = useDiningStore();
    await store.loadMaster();

    expect(store.areas).toHaveLength(1);
    expect(store.tables[0]?.code).toBe('A01');
    expect(store.errorMessage).toBeNull();
  });

  it('loads paginated open bills', async () => {
    vi.mocked(diningApi.bills).mockResolvedValue({
      data: { data: [{ id: 9, bill_number: 'BILL-1' }], meta: { current_page: 2, last_page: 4, per_page: 15, total: 55 } },
    } as never);

    const store = useDiningStore();
    await store.loadBills();

    expect(store.bills).toHaveLength(1);
    expect(store.meta.current_page).toBe(2);
  });

  it('force cancels with an idempotency key and refreshes the list', async () => {
    vi.mocked(diningApi.forceCancel).mockResolvedValue({ data: { data: {} } } as never);
    vi.mocked(diningApi.bills).mockResolvedValue({ data: { data: [], meta: {} } } as never);

    const store = useDiningStore();
    const success = await store.forceCancel(9, 3, 'Kasir meninggalkan meja');

    expect(success).toBe(true);
    expect(diningApi.forceCancel).toHaveBeenCalledWith(
      9,
      { expected_version: 3, reason: 'Kasir meninggalkan meja' },
      expect.stringMatching(/^[0-9a-f-]{36}$/),
    );
    expect(diningApi.bills).toHaveBeenCalled();
  });

  it('maps API errors to errorMessage', async () => {
    vi.mocked(diningApi.events).mockRejectedValue({ response: { data: { message: 'Forbidden.' } } });

    const store = useDiningStore();
    await store.loadEvents();

    expect(store.errorMessage).toBe('Forbidden.');
  });
});
