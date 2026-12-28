import api from '@/shared/api/axios';
import type {
  GeneratedQr,
  SelfOrderHistoryFilters,
  SelfOrderHistoryItem,
  SelfOrderHistoryMeta,
  SelfOrderQrTable,
  SelfOrderSalesChannelOption,
  SelfOrderSetting,
  SelfOrderSettingPayload,
} from '../types/selfOrder';

/**
 * Back Office Self Order QR, policy and request history endpoints.
 * The active outlet is sent automatically via X-Outlet-Id by shared axios.
 */
export const selfOrderApi = {
  listTables() {
    return api.get<{ data: SelfOrderQrTable[] }>('/backoffice/self-order/tables');
  },

  generateQr(tableId: number) {
    return api.post<{ data: GeneratedQr }>(`/backoffice/self-order/tables/${tableId}/qr`);
  },

  revokeQr(tableId: number, reason?: string) {
    return api.post<{ data: { table_id: number; qr_status: string; revoked_at: string | null } }>(
      `/backoffice/self-order/tables/${tableId}/qr/revoke`,
      reason ? { reason } : {},
    );
  },

  getSettings() {
    return api.get<{ data: SelfOrderSetting }>('/backoffice/self-order/settings');
  },

  updateSettings(payload: SelfOrderSettingPayload) {
    return api.put<{ message: string; data: SelfOrderSetting }>(
      '/backoffice/self-order/settings',
      payload,
    );
  },

  listSalesChannels() {
    return api.get<{ data: SelfOrderSalesChannelOption[] }>('/backoffice/catalog/sales-channels', {
      params: {
        all: 'true',
        is_active: 'true',
        channel_type: 'direct',
      },
    });
  },

  listRequests(filters: SelfOrderHistoryFilters) {
    return api.get<{ data: SelfOrderHistoryItem[]; meta: SelfOrderHistoryMeta }>(
      '/backoffice/self-order/requests',
      { params: filters },
    );
  },
};
