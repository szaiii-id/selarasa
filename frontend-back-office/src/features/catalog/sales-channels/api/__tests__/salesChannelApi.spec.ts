import { beforeEach, describe, expect, it, vi } from 'vitest';
import { salesChannelApi } from '../salesChannelApi';
import api from '@/shared/api/axios';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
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

  it('maps the variant channel price endpoints', () => {
    salesChannelApi.getVariantPrices(2, { availability: 'price_missing' });
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/sales-channels/2/variant-prices', {
      params: { availability: 'price_missing' },
    });

    salesChannelApi.updateVariantPrice(2, 7, { price: '35000.00', expected_version: 1 });
    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/sales-channels/2/variant-prices/7', {
      price: '35000.00',
      expected_version: 1,
    });

    salesChannelApi.updateVariantAvailability(2, 7, {
      is_available_on_channel: false,
      unavailable_reason: 'Sold out',
      expected_version: 2,
    });
    expect(api.patch).toHaveBeenCalledWith(
      '/backoffice/catalog/sales-channels/2/variant-prices/7/availability',
      { is_available_on_channel: false, unavailable_reason: 'Sold out', expected_version: 2 },
    );
  });

  it('maps the modifier and bulk endpoints', () => {
    salesChannelApi.getModifierPrices(2, { search: 'milk' });
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/sales-channels/2/modifier-prices', {
      params: { search: 'milk' },
    });

    salesChannelApi.updateModifierPrice(2, 9, { price_delta: '1500.00', expected_version: 1 });
    expect(api.put).toHaveBeenCalledWith(
      '/backoffice/catalog/sales-channels/2/modifier-prices/9',
      { price_delta: '1500.00', expected_version: 1 },
    );

    salesChannelApi.updateModifierAvailability(2, 9, {
      is_available_on_channel: true,
      expected_version: 2,
    });
    expect(api.patch).toHaveBeenCalledWith(
      '/backoffice/catalog/sales-channels/2/modifier-prices/9/availability',
      { is_available_on_channel: true, expected_version: 2 },
    );

    const bulk = {
      scope: 'variants' as const,
      source_ref: 'base',
      markup_type: 'percent' as const,
      markup_value: '10.00',
    };
    salesChannelApi.simulateBulkPricing(2, bulk);
    expect(api.post).toHaveBeenCalledWith(
      '/backoffice/catalog/sales-channels/2/bulk-pricing/simulate',
      bulk,
    );

    salesChannelApi.executeBulkPricing(2, { ...bulk, reason: 'Markup' }, 'key-1');
    expect(api.post).toHaveBeenCalledWith(
      '/backoffice/catalog/sales-channels/2/bulk-pricing',
      { ...bulk, reason: 'Markup' },
      { headers: { 'Idempotency-Key': 'key-1' } },
    );
  });
});
