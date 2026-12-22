import api from '@/shared/api/axios';
import type {
  ChannelAvailabilityPayload,
  ChannelPriceFilters,
  OutletSalesChannelPayload,
  SalesChannelFilters,
  SalesChannelPayload,
  SalesChannelUpdatePayload,
  VariantChannelPricePayload,
} from '../types/salesChannel';

/**
 * Sales channel master data and the current outlet's configuration.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Catalog\{
 *   SalesChannelController, OutletSalesChannelController}.
 */
export const salesChannelApi = {
  getChannels(params: SalesChannelFilters = {}) {
    return api.get('/backoffice/catalog/sales-channels', { params });
  },

  getChannel(id: number) {
    return api.get(`/backoffice/catalog/sales-channels/${id}`);
  },

  createChannel(payload: SalesChannelPayload) {
    return api.post('/backoffice/catalog/sales-channels', payload);
  },

  /** `expected_version` is the optimistic lock (409 when stale). */
  updateChannel(id: number, payload: SalesChannelUpdatePayload) {
    return api.put(`/backoffice/catalog/sales-channels/${id}`, payload);
  },

  deleteChannel(id: number) {
    return api.delete(`/backoffice/catalog/sales-channels/${id}`);
  },

  /** 404 when the outlet has no configuration row yet. */
  getOutletSetting(id: number) {
    return api.get(`/backoffice/catalog/sales-channels/${id}/outlet-settings`);
  },

  /** Upsert: version 0 creates the row, an existing row needs its version. */
  updateOutletSetting(id: number, payload: OutletSalesChannelPayload) {
    return api.put(`/backoffice/catalog/sales-channels/${id}/outlet-settings`, payload);
  },

  // ==========================================
  // VARIANT CHANNEL PRICES
  // ==========================================
  getVariantPrices(channelId: number, params: ChannelPriceFilters = {}) {
    return api.get(`/backoffice/catalog/sales-channels/${channelId}/variant-prices`, { params });
  },

  /** Upsert: version 0 creates the row; a stale version is a 409. */
  updateVariantPrice(channelId: number, variantId: number, payload: VariantChannelPricePayload) {
    return api.put(
      `/backoffice/catalog/sales-channels/${channelId}/variant-prices/${variantId}`,
      payload,
    );
  },

  /** Requires an existing channel row (404 otherwise). */
  updateVariantAvailability(
    channelId: number,
    variantId: number,
    payload: ChannelAvailabilityPayload,
  ) {
    return api.patch(
      `/backoffice/catalog/sales-channels/${channelId}/variant-prices/${variantId}/availability`,
      payload,
    );
  },
};
