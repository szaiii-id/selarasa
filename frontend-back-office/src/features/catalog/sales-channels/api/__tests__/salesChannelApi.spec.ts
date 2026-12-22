import { beforeEach, describe, expect, it, vi } from 'vitest';
import { salesChannelApi } from '../salesChannelApi';
import api from '@/shared/api/axios';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
  },
}));

describe('salesChannelApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('maps the master endpoints', () => {
    salesChannelApi.getChannels({ search: 'gofood', per_page: 10 });
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/sales-channels', {
      params: { search: 'gofood', per_page: 10 },
    });

    salesChannelApi.getChannel(3);
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/sales-channels/3');

    salesChannelApi.createChannel({
      code: 'tiktok_food',
      name: 'TikTok Food',
      channel_type: 'aggregator',
    });
    expect(api.post).toHaveBeenCalledWith('/backoffice/catalog/sales-channels', {
      code: 'tiktok_food',
      name: 'TikTok Food',
      channel_type: 'aggregator',
    });

    salesChannelApi.updateChannel(3, { name: 'GoFood', expected_version: 2 });
    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/sales-channels/3', {
      name: 'GoFood',
      expected_version: 2,
    });

    salesChannelApi.deleteChannel(3);
    expect(api.delete).toHaveBeenCalledWith('/backoffice/catalog/sales-channels/3');
  });

  it('maps the outlet settings endpoints', () => {
    salesChannelApi.getOutletSetting(3);
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/sales-channels/3/outlet-settings');

    salesChannelApi.updateOutletSetting(3, { tax_rate_percent: '11.00', expected_version: 0 });
    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/sales-channels/3/outlet-settings', {
      tax_rate_percent: '11.00',
      expected_version: 0,
    });
  });
});
