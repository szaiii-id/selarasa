import api from '@/shared/api/axios';
import type {
  OfflineBootstrap,
  OfflineOrderPayload,
  OfflineSyncResponse,
} from '../types';

export interface OfflineDeviceResponse {
  id: number;
  outlet_id: number;
  device_uuid: string;
  device_code: string;
  label: string;
  is_active: boolean;
  last_catalog_version: string | null;
  last_seen_at: string | null;
  last_synced_at: string | null;
}

export interface SyncOfflineOrdersRequest {
  device_uuid: string;
  admin_override?: boolean;
  override_reason?: string;
  orders: OfflineOrderPayload[];
}

/**
 * POS offline endpoints (PRD-SR-OFF-001).
 */
export const offlineApi = {
  registerDevice(payload: { device_uuid: string; label?: string }) {
    return api.post<{ message: string; data: OfflineDeviceResponse }>(
      '/pos/offline/devices/register',
      payload,
    );
  },

  bootstrap(deviceUuid?: string) {
    return api.get<{ data: OfflineBootstrap }>('/pos/offline-bootstrap', {
      params: deviceUuid !== undefined ? { device_uuid: deviceUuid } : {},
    });
  },

  syncOrders(payload: SyncOfflineOrdersRequest) {
    return api.post<{ data: OfflineSyncResponse }>('/pos/sync/orders', payload);
  },
};
