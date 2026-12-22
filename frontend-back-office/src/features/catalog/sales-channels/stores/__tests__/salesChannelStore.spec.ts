import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { salesChannelApi } from '../../api/salesChannelApi';
import { useSalesChannelStore } from '../salesChannelStore';
import type { OutletSalesChannel, SalesChannel } from '../../types/salesChannel';

vi.mock('../../api/salesChannelApi', () => ({
  salesChannelApi: {
    getChannels: vi.fn(),
    getChannel: vi.fn(),
    createChannel: vi.fn(),
    updateChannel: vi.fn(),
    deleteChannel: vi.fn(),
    getOutletSetting: vi.fn(),
    updateOutletSetting: vi.fn(),
  },
}));

const channel = (overrides: Partial<SalesChannel> = {}): SalesChannel => ({
  id: 1,
  code: 'gofood',
  name: 'GoFood',
  channel_type: 'aggregator',
  is_default: false,
  sort_order: 0,
  is_active: true,
  version: 0,
  outlet_setting: null,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const outletSetting = (overrides: Partial<OutletSalesChannel> = {}): OutletSalesChannel => ({
  id: 1,
  outlet_id: 1,
  sales_channel_id: 1,
  is_active: true,
  commission_percent: '0.00',
  tax_rate_percent: '11.00',
  service_charge_rate_percent: '0.00',
  tax_inclusive: false,
  service_charge_taxable: true,
  version: 2,
  updated_by: null,
  updated_at: null,
  ...overrides,
});

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useSalesChannelStore', () => {
  it('loads channels and pagination', async () => {
    vi.mocked(salesChannelApi.getChannels).mockResolvedValue({
      data: {
        data: [channel()],
        meta: { current_page: 2, last_page: 3, per_page: 15, total: 31 },
      },
    } as never);

    const store = useSalesChannelStore();
    await store.fetchChannels({ search: 'go' });

    expect(salesChannelApi.getChannels).toHaveBeenCalledWith({ search: 'go' });
    expect(store.channels).toHaveLength(1);
    expect(store.pagination).toEqual({
      current_page: 2,
      last_page: 3,
      per_page: 15,
      total: 31,
    });
  });

  it('captures a 409 conflict on update', async () => {
    vi.mocked(salesChannelApi.updateChannel).mockRejectedValue({
      response: { status: 409, data: { message: 'Changed by someone else.' } },
    });

    const store = useSalesChannelStore();
    const result = await store.updateChannel(1, { name: 'X', expected_version: 0 });

    expect(result).toBeNull();
    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe('Changed by someone else.');
  });

  it('treats a missing outlet setting as version 0', async () => {
    vi.mocked(salesChannelApi.getOutletSetting).mockRejectedValue({ response: { status: 404 } });

    const store = useSalesChannelStore();
    await store.fetchOutletSetting(1);

    expect(store.outletSetting).toBeNull();
    expect(store.errorStatus).toBe(404);
    expect(store.errorMessage).toBeNull();
  });

  it('maps 422 to field errors on outlet setting update', async () => {
    vi.mocked(salesChannelApi.updateOutletSetting).mockRejectedValue({
      response: { status: 422, data: { errors: { tax_rate_percent: ['Invalid rate.'] } } },
    });

    const store = useSalesChannelStore();
    const result = await store.updateOutletSetting(1, { expected_version: 0 });

    expect(result).toBeNull();
    expect(store.validationErrors).toEqual({ tax_rate_percent: ['Invalid rate.'] });
  });

  it('removes a deleted channel from the list', async () => {
    vi.mocked(salesChannelApi.getChannels).mockResolvedValue({
      data: { data: [channel(), channel({ id: 2 })], meta: null },
    } as never);
    vi.mocked(salesChannelApi.deleteChannel).mockResolvedValue({ data: null } as never);

    const store = useSalesChannelStore();
    await store.fetchChannels();
    const ok = await store.deleteChannel(1);

    expect(ok).toBe(true);
    expect(store.channels.map((item) => item.id)).toEqual([2]);
  });

  it('replaces the list entry after a successful update', async () => {
    vi.mocked(salesChannelApi.getChannels).mockResolvedValue({
      data: { data: [channel()], meta: null },
    } as never);
    vi.mocked(salesChannelApi.updateChannel).mockResolvedValue({
      data: { data: channel({ name: 'GoFood Baru', version: 1 }) },
    } as never);

    const store = useSalesChannelStore();
    await store.fetchChannels();
    const updated = await store.updateChannel(1, { name: 'GoFood Baru', expected_version: 0 });

    expect(updated?.name).toBe('GoFood Baru');
    expect(store.channels[0].name).toBe('GoFood Baru');
    expect(store.channels[0].version).toBe(1);
  });

  it('stores the outlet setting after a successful save', async () => {
    vi.mocked(salesChannelApi.updateOutletSetting).mockResolvedValue({
      data: { data: outletSetting({ version: 3 }) },
    } as never);

    const store = useSalesChannelStore();
    const result = await store.updateOutletSetting(1, {
      tax_rate_percent: '11.00',
      expected_version: 2,
    });

    expect(result?.version).toBe(3);
    expect(store.outletSetting?.version).toBe(3);
  });

  it('captures a 409 conflict on outlet setting update', async () => {
    vi.mocked(salesChannelApi.updateOutletSetting).mockRejectedValue({
      response: { status: 409, data: { message: 'Stale version.' } },
    });

    const store = useSalesChannelStore();
    await store.updateOutletSetting(1, { expected_version: 0 });

    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe('Stale version.');
  });
});
