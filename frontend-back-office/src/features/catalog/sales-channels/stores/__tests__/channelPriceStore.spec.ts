import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { salesChannelApi } from '../../api/salesChannelApi';
import { useChannelPriceStore } from '../channelPriceStore';
import type { ChannelVariantPrice } from '../../types/salesChannel';

vi.mock('../../api/salesChannelApi', () => ({
  salesChannelApi: {
    getVariantPrices: vi.fn(),
    updateVariantPrice: vi.fn(),
    updateVariantAvailability: vi.fn(),
  },
}));

const matrixRow = (overrides: Partial<ChannelVariantPrice> = {}): ChannelVariantPrice => ({
  id: 1,
  product_variant_id: 7,
  variant_name: 'Large',
  sku: 'SKU-7',
  product_id: 3,
  product_name: 'Latte',
  outlet_price: '28000.00',
  outlet_available: true,
  outlet_unavailable_reason: null,
  channel_price: null,
  channel_available: null,
  channel_unavailable_reason: null,
  channel_price_version: null,
  status: 'channel_price_missing',
  ...overrides,
});

const loadRows = async (store: ReturnType<typeof useChannelPriceStore>, rows: ChannelVariantPrice[]) => {
  vi.mocked(salesChannelApi.getVariantPrices).mockResolvedValue({
    data: { data: rows, meta: null },
  } as never);
  await store.fetchVariantMatrix(2);
};

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useChannelPriceStore', () => {
  it('loads the matrix and seeds drafts from the channel price', async () => {
    const store = useChannelPriceStore();
    await loadRows(store, [
      matrixRow(),
      matrixRow({
        product_variant_id: 8,
        channel_price: '35000.00',
        channel_available: true,
        channel_price_version: 2,
        status: 'available',
      }),
    ]);

    expect(salesChannelApi.getVariantPrices).toHaveBeenCalledWith(2, {});
    expect(store.variantRows[0].draftPrice).toBe('');
    expect(store.variantRows[1].draftPrice).toBe('35000.00');
  });

  it('rejects an invalid draft without calling the API', async () => {
    const store = useChannelPriceStore();
    await loadRows(store, [matrixRow()]);

    store.setDraftPrice(7, 'abc');
    const ok = await store.saveVariantPrice(7);

    expect(ok).toBe(false);
    expect(store.variantRows[0].error).toContain('non-negative');
    expect(salesChannelApi.updateVariantPrice).not.toHaveBeenCalled();
  });

  it('patches the row from the saved response', async () => {
    const store = useChannelPriceStore();
    await loadRows(store, [matrixRow()]);
    vi.mocked(salesChannelApi.updateVariantPrice).mockResolvedValue({
      data: {
        data: {
          id: 1,
          product_variant_id: 7,
          price: '35000.00',
          is_available_on_channel: true,
          unavailable_reason: null,
          version: 1,
        },
      },
    } as never);

    store.setDraftPrice(7, '35000.00');
    const ok = await store.saveVariantPrice(7);

    expect(ok).toBe(true);
    expect(salesChannelApi.updateVariantPrice).toHaveBeenCalledWith(2, 7, {
      price: '35000.00',
      expected_version: 0,
    });
    expect(store.variantRows[0].row.channel_price_version).toBe(1);
    expect(store.variantRows[0].row.status).toBe('available');
  });

  it('marks only the conflicting row on 409', async () => {
    const store = useChannelPriceStore();
    await loadRows(store, [
      matrixRow(),
      matrixRow({ product_variant_id: 8, channel_price: '10000.00', channel_price_version: 1 }),
    ]);
    vi.mocked(salesChannelApi.updateVariantPrice).mockRejectedValue({
      response: { status: 409 },
    });

    store.setDraftPrice(7, '20000.00');
    const ok = await store.saveVariantPrice(7);

    expect(ok).toBe(false);
    expect(store.variantRows[0].conflict).toBe(true);
    expect(store.variantRows[1].conflict).toBe(false);
  });

  it('only commits the latest matrix request', async () => {
    const store = useChannelPriceStore();
    let resolveFirst!: (value: unknown) => void;
    const first = new Promise((resolve) => {
      resolveFirst = resolve;
    });

    vi.mocked(salesChannelApi.getVariantPrices)
      .mockReturnValueOnce(first as never)
      .mockResolvedValueOnce({
        data: { data: [matrixRow({ product_variant_id: 8 })], meta: null },
      } as never);

    const firstCall = store.fetchVariantMatrix(1);
    const secondCall = store.fetchVariantMatrix(2);
    await secondCall;

    resolveFirst({ data: { data: [matrixRow()], meta: null } });
    await firstCall;

    expect(store.variantRows.map((state) => state.row.product_variant_id)).toEqual([8]);
    expect(store.channelId).toBe(2);
  });

  it('keeps an unsaved price draft when availability is patched', async () => {
    const store = useChannelPriceStore();
    await loadRows(store, [
      matrixRow({
        channel_price: '35000.00',
        channel_available: true,
        channel_price_version: 2,
        status: 'available',
      }),
    ]);
    vi.mocked(salesChannelApi.updateVariantAvailability).mockResolvedValue({
      data: {
        data: {
          id: 1,
          product_variant_id: 7,
          price: '35000.00',
          is_available_on_channel: false,
          unavailable_reason: null,
          version: 3,
        },
      },
    } as never);

    store.setDraftPrice(7, '40000.00');
    await store.setVariantAvailability(7, false);

    expect(store.variantRows[0].draftPrice).toBe('40000.00');
    expect(store.variantRows[0].row.channel_price_version).toBe(3);
  });

  it('does not patch availability without a channel row', async () => {
    const store = useChannelPriceStore();
    await loadRows(store, [matrixRow()]);

    const ok = await store.setVariantAvailability(7, false);

    expect(ok).toBe(false);
    expect(salesChannelApi.updateVariantAvailability).not.toHaveBeenCalled();
  });

  it('updates availability with the row version', async () => {
    const store = useChannelPriceStore();
    await loadRows(store, [
      matrixRow({
        channel_price: '35000.00',
        channel_available: true,
        channel_price_version: 2,
        status: 'available',
      }),
    ]);
    vi.mocked(salesChannelApi.updateVariantAvailability).mockResolvedValue({
      data: {
        data: {
          id: 1,
          product_variant_id: 7,
          price: '35000.00',
          is_available_on_channel: false,
          unavailable_reason: 'Sold out',
          version: 3,
        },
      },
    } as never);

    const ok = await store.setVariantAvailability(7, false, 'Sold out');

    expect(ok).toBe(true);
    expect(salesChannelApi.updateVariantAvailability).toHaveBeenCalledWith(2, 7, {
      is_available_on_channel: false,
      unavailable_reason: 'Sold out',
      expected_version: 2,
    });
    expect(store.variantRows[0].row.channel_price_version).toBe(3);
  });
});
