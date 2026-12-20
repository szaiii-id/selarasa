import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { ref, nextTick } from 'vue';
import { useMovementPreview } from '../useMovementPreview';
import { inventoryApi } from '@/features/inventory/api/inventoryApi';
import type { StockMovementPayload } from '@/features/inventory/types/inventory';

vi.mock('@/features/inventory/api/inventoryApi', () => ({
  inventoryApi: {
    previewMovement: vi.fn(),
  },
}));

const mockPreview = vi.mocked(inventoryApi.previewMovement);

const payload = (overrides: Partial<StockMovementPayload> = {}): StockMovementPayload => ({
  raw_material_id: 1,
  movement_type: 'PURCHASE_IN',
  input_qty: '2.0000',
  input_unit_id: 3,
  cost_input_mode: 'total',
  gross_total_cost: '250000.00',
  reason: 'Supplier Delivery',
  ...overrides,
});

const previewResponse = (overrides: Record<string, unknown> = {}) => ({
  data: {
    data: {
      raw_material_id: 1,
      input_unit_code: 'KARTON',
      base_unit_code: 'KG',
      qty_delta: '24.0000',
      stock_before: '10.0000',
      stock_after: '34.0000',
      wac_before: '10000.0000',
      wac_after: '16666.6667',
      requires_approval: false,
      variance_percent: null,
      ...overrides,
    },
  },
});

describe('useMovementPreview', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('menunda request 300 ms setelah perubahan terakhir', async () => {
    mockPreview.mockResolvedValue(previewResponse());

    const payloadRef = ref<StockMovementPayload | null>(payload());
    useMovementPreview(payloadRef);

    await nextTick();
    expect(mockPreview).not.toHaveBeenCalled();

    vi.advanceTimersByTime(299);
    await nextTick();
    expect(mockPreview).not.toHaveBeenCalled();

    vi.advanceTimersByTime(1);
    await nextTick();
    expect(mockPreview).toHaveBeenCalledTimes(1);
  });

  it('hanya mengirim payload terakhir saat input berubah cepat', async () => {
    mockPreview.mockResolvedValue(previewResponse());

    const payloadRef = ref<StockMovementPayload | null>(payload());
    useMovementPreview(payloadRef);

    payloadRef.value = payload({ gross_total_cost: '300000.00' });
    await nextTick();
    await vi.advanceTimersByTimeAsync(150);
    payloadRef.value = payload({ gross_total_cost: '400000.00' });
    await nextTick();
    await vi.advanceTimersByTimeAsync(300);

    expect(mockPreview).toHaveBeenCalledTimes(1);
    expect(mockPreview.mock.calls[0]![0].gross_total_cost).toBe('400000.00');
  });

  it('mengosongkan pratinjau tanpa request saat payload null', async () => {
    const payloadRef = ref<StockMovementPayload | null>(null);
    const { preview, isLoading } = useMovementPreview(payloadRef);

    await nextTick();
    await vi.advanceTimersByTimeAsync(500);

    expect(mockPreview).not.toHaveBeenCalled();
    expect(preview.value).toBeNull();
    expect(isLoading.value).toBe(false);
  });

  it('menyimpan hasil pratinjau', async () => {
    mockPreview.mockResolvedValue(previewResponse());

    const { preview, isLoading } = useMovementPreview(ref(payload()));
    await vi.advanceTimersByTimeAsync(300);

    expect(preview.value?.stock_after).toBe('34.0000');
    expect(isLoading.value).toBe(false);
  });

    it('mengabaikan respons lama (race guard)', async () => {
    let resolveFirst!: (value: unknown) => void;
    mockPreview
      .mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)))
      .mockResolvedValueOnce(previewResponse({ stock_after: '99.0000' }));

    const payloadRef = ref<StockMovementPayload | null>(payload());
    const { preview } = useMovementPreview(payloadRef);

    await vi.advanceTimersByTimeAsync(300);

    payloadRef.value = payload({ gross_total_cost: '999.00' });
    await nextTick();
    await vi.advanceTimersByTimeAsync(300);

    resolveFirst(previewResponse({ stock_after: '1.0000' }));
    await nextTick();

    expect(preview.value?.stock_after).toBe('99.0000');
  });

  it('menampilkan pesan error 422 pertama', async () => {
    mockPreview.mockRejectedValueOnce({
      response: {
        status: 422,
        data: { message: 'The given data was invalid.', errors: { input_qty: ['Jumlah tidak valid.'] } },
      },
    });

    const { error } = useMovementPreview(ref(payload()));
    await vi.advanceTimersByTimeAsync(300);

    expect(error.value).toBe('Jumlah tidak valid.');
  });
});
