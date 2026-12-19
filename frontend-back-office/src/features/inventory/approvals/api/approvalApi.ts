import api from '@/shared/api/axios';
import type {
  ApproveMovementRequestPayload,
  InventorySettingPayload,
  MovementRequestFilters,
  RejectMovementRequestPayload,
} from '../types/approval';

/**
 * ==========================================
 * API PERSETUJUAN BIAYA & PENGATURAN
 * ==========================================
 * Base path: /api/v1/backoffice/inventory (lihat backend/routes/api.php)
 */
export const approvalApi = {
  // ------------------------------------------
  // PENGAJUAN MOVEMENT
  // ------------------------------------------
  getRequests(params: MovementRequestFilters = {}) {
    return api.get('/backoffice/inventory/movement-requests', { params });
  },

  approveRequest(id: number, payload: ApproveMovementRequestPayload = {}) {
    return api.post(`/backoffice/inventory/movement-requests/${id}/approve`, payload);
  },

  rejectRequest(id: number, payload: RejectMovementRequestPayload) {
    return api.post(`/backoffice/inventory/movement-requests/${id}/reject`, payload);
  },

  // ------------------------------------------
  // PENGATURAN INVENTORY
  // ------------------------------------------
  getSettings() {
    return api.get('/backoffice/inventory/settings');
  },

  updateSettings(payload: InventorySettingPayload) {
    return api.put('/backoffice/inventory/settings', payload);
  },
};
