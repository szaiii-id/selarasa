import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useCostApprovalStore } from '../costApprovalStore';
import { approvalApi } from '../../api/approvalApi';
import type { InventorySetting, StockMovementRequest } from '../../types/approval';

vi.mock('../../api/approvalApi', () => ({
  approvalApi: {
    getRequests: vi.fn(),
    approveRequest: vi.fn(),
    rejectRequest: vi.fn(),
    getSettings: vi.fn(),
    updateSettings: vi.fn(),
  },
}));

// ==========================================================
// FIXTURES
// ==========================================================
const request = (overrides: Partial<StockMovementRequest> = {}): StockMovementRequest => ({
  id: 1,
  status: 'pending',
  outlet_id: 1,
  raw_material_id: 5,
  movement_type: 'PURCHASE_IN',
  payload: { reason: 'Harga naik' },
  quantity: null,
  input_qty: '12.0000',
  input_unit_id: 3,
  cost_input_mode: 'total',
  gross_total_cost: '600000.00',
  unit_cost: '50000.00',
  discount_amount: null,
  allocated_extra_cost: null,
  reason: 'Harga naik',
  reference_id: null,
  variance_percent: '45.50',
  unit_cost_snapshot: '50000.0000',
  wac_before: '34364.0000',
  request_fingerprint: 'abc',
  resulting_movement_id: null,
  review_note: null,
  reviewed_at: null,
  created_at: '2026-12-19T10:00:00+08:00',
  updated_at: null,
  ...overrides,
});

const setting = (overrides: Partial<InventorySetting> = {}): InventorySetting => ({
  id: 1,
  outlet_id: 1,
  outlet_code: 'OUTLET-01',
  outlet_name: 'SelaRasa Pusat',
  cost_variance_threshold_percent: '30.00',
  created_at: null,
  updated_at: null,
  ...overrides,
});

describe('useCostApprovalStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  // =========================================================================
  // DAFTAR PENGAJUAN
  // =========================================================================
  describe('Daftar pengajuan', () => {
    it('[Happy Path] fetchRequests() mengisi requests + pagination', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.getRequests).mockResolvedValueOnce({
        data: {
          data: [request(), request({ id: 2 })],
          meta: { current_page: 1, last_page: 2, per_page: 15, total: 16 },
        },
      } as unknown as never);

      await store.fetchRequests({ status: 'pending', page: 1 });

      expect(approvalApi.getRequests).toHaveBeenCalledWith({ status: 'pending', page: 1 });
      expect(store.requests).toHaveLength(2);
      expect(store.pagination.total).toBe(16);
      expect(store.errorMessage).toBeNull();
      expect(store.isLoading).toBe(false);
    });

    it('[Negative Path] fetchRequests() mengisi errorMessage saat gagal', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.getRequests).mockRejectedValueOnce({
        response: { data: { message: 'Server error' } },
      });

      await store.fetchRequests();

      expect(store.errorMessage).toBe('Server error');
      expect(store.isLoading).toBe(false);
    });

    it('[Happy Path] refreshPendingCount() mengambil total status pending', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.getRequests).mockResolvedValueOnce({
        data: { data: [], meta: { total: 7 } },
      } as unknown as never);

      await store.refreshPendingCount();

      expect(approvalApi.getRequests).toHaveBeenCalledWith({
        status: 'pending',
        per_page: 1,
        page: 1,
      });
      expect(store.pendingCount).toBe(7);
    });

    it('[Edge Case] refreshPendingCount() gagal secara senyap', async () => {
      const store = useCostApprovalStore();
      store.pendingCount = 3;
      vi.mocked(approvalApi.getRequests).mockRejectedValueOnce(new Error('network'));

      await store.refreshPendingCount();

      expect(store.pendingCount).toBe(3);
      expect(store.errorMessage).toBeNull();
    });
  });

  // =========================================================================
  // APPROVE / REJECT
  // =========================================================================
  describe('Approve / Reject', () => {
    it('[Happy Path] approveRequest() mengirim catatan dan refresh badge', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.approveRequest).mockResolvedValueOnce({ data: { data: request({ status: 'approved' }) } } as unknown as never);
      vi.mocked(approvalApi.getRequests).mockResolvedValueOnce({
        data: { data: [], meta: { total: 0 } },
      } as unknown as never);

      const success = await store.approveRequest(1, '  Sesuai nota.  ');

      expect(success).toBe(true);
      expect(approvalApi.approveRequest).toHaveBeenCalledWith(1, { review_note: 'Sesuai nota.' });
      expect(store.pendingCount).toBe(0);
      expect(store.isReviewing).toBe(false);
    });

    it('[Edge Case] approveRequest() tanpa catatan mengirim object kosong', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.approveRequest).mockResolvedValueOnce({} as unknown as never);
      vi.mocked(approvalApi.getRequests).mockResolvedValueOnce({ data: { meta: { total: 1 } } } as unknown as never);

      await store.approveRequest(1, '   ');

      expect(approvalApi.approveRequest).toHaveBeenCalledWith(1, {});
    });

    it('[422 Partition] approveRequest() menyimpan reviewErrors', async () => {
      const store = useCostApprovalStore();
      const errors = { review_note: ['Catatan terlalu panjang.'] };
      vi.mocked(approvalApi.approveRequest).mockRejectedValueOnce({
        response: { status: 422, data: { errors } },
      });

      const success = await store.approveRequest(1, 'catatan');

      expect(success).toBe(false);
      expect(store.reviewErrors).toEqual(errors);
      expect(store.reviewErrorMessage).toBeNull();
    });

    it('[409 Partition] rejectRequest() mengisi reviewErrorMessage dari body', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.rejectRequest).mockRejectedValueOnce({
        response: {
          status: 409,
          data: { message: 'This request has already been reviewed.' },
        },
      });

      const success = await store.rejectRequest(1, 'Harga tidak wajar.');

      expect(success).toBe(false);
      expect(store.reviewErrorMessage).toBe('This request has already been reviewed.');
    });

    it('[Happy Path] rejectRequest() mengirim catatan yang di-trim', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.rejectRequest).mockResolvedValueOnce({} as unknown as never);
      vi.mocked(approvalApi.getRequests).mockResolvedValueOnce({ data: { meta: { total: 2 } } } as unknown as never);

      const success = await store.rejectRequest(4, '  Harga tidak wajar.  ');

      expect(success).toBe(true);
      expect(approvalApi.rejectRequest).toHaveBeenCalledWith(4, { review_note: 'Harga tidak wajar.' });
      expect(store.pendingCount).toBe(2);
    });
  });

  // =========================================================================
  // SETTINGS
  // =========================================================================
  describe('Settings', () => {
    it('[Happy Path] fetchSettings() mengisi setting', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.getSettings).mockResolvedValueOnce({ data: { data: setting() } } as unknown as never);

      await store.fetchSettings();

      expect(store.settings?.cost_variance_threshold_percent).toBe('30.00');
      expect(store.settingsErrorMessage).toBeNull();
    });

    it('[Negative Path] fetchSettings() mengisi settingsErrorMessage', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.getSettings).mockRejectedValueOnce({
        response: { data: { message: 'Forbidden' } },
      });

      await store.fetchSettings();

      expect(store.settingsErrorMessage).toBe('Forbidden');
    });

    it('[Happy Path] updateSettings() menyimpan nilai baru', async () => {
      const store = useCostApprovalStore();
      vi.mocked(approvalApi.updateSettings).mockResolvedValueOnce({
        data: { data: setting({ cost_variance_threshold_percent: '25.00' }) },
      } as unknown as never);

      const success = await store.updateSettings(25);

      expect(success).toBe(true);
      expect(approvalApi.updateSettings).toHaveBeenCalledWith({
        cost_variance_threshold_percent: 25,
      });
      expect(store.settings?.cost_variance_threshold_percent).toBe('25.00');
      expect(store.isSavingSettings).toBe(false);
    });

    it('[422 Partition] updateSettings() menyimpan settingsErrors', async () => {
      const store = useCostApprovalStore();
      const errors = { cost_variance_threshold_percent: ['The value must be at most 100.'] };
      vi.mocked(approvalApi.updateSettings).mockRejectedValueOnce({
        response: { status: 422, data: { errors } },
      });

      const success = await store.updateSettings(150);

      expect(success).toBe(false);
      expect(store.settingsErrors).toEqual(errors);
    });
  });
});
