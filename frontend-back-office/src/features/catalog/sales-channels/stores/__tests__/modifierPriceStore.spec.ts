import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { salesChannelApi } from '../../api/salesChannelApi';
import { useModifierPriceStore } from '../modifierPriceStore';
import type { ChannelModifierPrice } from '../../types/salesChannel';

vi.mock('../../api/salesChannelApi', () => ({
  salesChannelApi: {
    getModifierPrices: vi.fn(),
    updateModifierPrice: vi.fn(),
    updateModifierAvailability: vi.fn(),
  },
}));

const matrixRow = (overrides: Partial<ChannelModifierPrice> = {}): ChannelModifierPrice => ({
  id: 1,
  modifier_option_id: 9,
  option_name: 'Extra Shot',
  modifier_group_id: 2,
  modifier_group_name: 'Coffee',
  outlet_price_delta: '3000.00',
  outlet_available: true,
  outlet_unavailable_reason: null,
  channel_price_delta: null,
  channel_available: null,
  channel_unavailable_reason: null,
  channel_price_version: null,
  status: 'channel_price_missing',
  ...overrides,
});

const loadRows = async (store: ReturnType<typeof useModifierPriceStore>, rows: ChannelModifierPrice[]) => {
  vi.mocked(salesChannelApi.getModifierPrices).mockResolvedValue({ data: { data: rows, meta: null } } as never);
  await store.fetchModifierMatrix(2);
};

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useModifierPriceStore', () => {
  it('loads the matrix and seeds drafts from the channel price', async () => {
    const store = useModifierPriceStore();
    await loadRows(store, [matrixRow(), matrixRow({ modifier_option_id: 10, channel_price_delta: '4000.00' })]);

    expect(store.modifierRows[0].draftPrice).toBe('');
    expect(store.modifierRows[1].draftPrice).toBe('4000.00');
  });

  it('patches the row from the saved response', async () => {
    const store = useModifierPriceStore();
    await loadRows(store, [matrixRow()]);
    vi.mocked(salesChannelApi.updateModifierPrice).mockResolvedValue({
      data: {
        data: {
          id: 1,
          modifier_option_id: 9,
          price_delta: '4500.00',
          is_available_on_channel: true,
          unavailable_reason: null,
          version: 1,
        },
      },
    } as never);

    store.setDraftPrice(9, '4500.00');
    const ok = await store.saveModifierPrice(9);

    expect(ok).toBe(true);
    expect(salesChannelApi.updateModifierPrice).toHaveBeenCalledWith(2, 9, {
      price_delta: '4500.00',
      expected_version: 0,
    });
    expect(store.modifierRows[0].row.channel_price_version).toBe(1);
    expect(store.modifierRows[0].row.status).toBe('available');
  });

  it('refuses availability without a channel row', async () => {
    const store = useModifierPriceStore();
    await loadRows(store, [matrixRow()]);

    const ok = await store.setModifierAvailability(9, false);

    expect(ok).toBe(false);
    expect(salesChannelApi.updateModifierAvailability).not.toHaveBeenCalled();
  });
});
