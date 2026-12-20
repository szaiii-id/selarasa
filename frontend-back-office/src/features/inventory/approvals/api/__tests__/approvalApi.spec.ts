import { describe, it, expect, beforeEach, vi } from 'vitest';
import { approvalApi } from '../approvalApi';
import api from '@/shared/api/axios';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
  },
}));

describe('approvalApi (endpoint & payload mapping)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('getRequests() memakai endpoint movement-requests dengan params', () => {
    const params = { status: 'pending' as const, page: 2, per_page: 15 };

    approvalApi.getRequests(params);

    expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/movement-requests', { params });
  });

  it('getRequests() tanpa params memakai object kosong', () => {
    approvalApi.getRequests();

    expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/movement-requests', { params: {} });
  });

  it('approveRequest() POST ke id dengan catatan', () => {
    approvalApi.approveRequest(7, { review_note: 'Harga sesuai nota.' });

    expect(api.post).toHaveBeenCalledWith(
      '/backoffice/inventory/movement-requests/7/approve',
      { review_note: 'Harga sesuai nota.' },
    );
  });

  it('approveRequest() tanpa payload mengirim object kosong', () => {
    approvalApi.approveRequest(7);

    expect(api.post).toHaveBeenCalledWith(
      '/backoffice/inventory/movement-requests/7/approve',
      {},
    );
  });

  it('rejectRequest() POST ke id dengan catatan wajib', () => {
    approvalApi.rejectRequest(9, { review_note: 'Harga tidak wajar.' });

    expect(api.post).toHaveBeenCalledWith(
      '/backoffice/inventory/movement-requests/9/reject',
      { review_note: 'Harga tidak wajar.' },
    );
  });

  it('getSettings() memakai endpoint settings', () => {
    approvalApi.getSettings();

    expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/settings');
  });

  it('updateSettings() PUT ambang deviasi', () => {
    approvalApi.updateSettings({ cost_variance_threshold_percent: 25.5 });

    expect(api.put).toHaveBeenCalledWith('/backoffice/inventory/settings', {
      cost_variance_threshold_percent: 25.5,
    });
  });
});
